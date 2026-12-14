/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/gallery_download_dialog_browser_test.mjs
 * Module Type: Regression Test
 * Purpose: Verify the production gallery download dialog in Chromium.
 * Responsibilities: Exercise rendered dialog visibility, metadata safety, focus, and responsive layout.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

import {stage3Contrast, stage3Expression} from './support/stage3_rendered_contract.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const browser = process.argv[2];
const php = process.argv[3] || process.env.PHP_BINARY || 'php';
if (!browser || browser === 'disabled') {
    console.log('SKIP gallery download dialog browser: Chromium executable unavailable.');
    process.exit(0);
}

/** Deadline for each owned browser viewport journey.
 * Type: integer. Units: milliseconds. Scope: one isolated Chromium viewport.
 * Consumers: runHeadlessBrowserFixture(). Rationale: 20 seconds covers the
 *   two local JSON requests, render assertions, screenshot capture, and cleanup.
 */
const fixtureDeadlineMs = 20000;
/** WCAG 2.2 AA minimum for normal-size download dialog text.
 * Type: number. Units: luminance ratio. Scope: enabled actions and archive metadata.
 * Consumers: public download dialog browser regression. Rationale: keep measured text readable in both Themes.
 */
const minimumDialogContrast = 4.5;
/** Representative CSS viewport set for the public download dialog.
 * Type: Array<{width:number,height:number}>. Units: CSS pixels.
 * Scope: Chromium rendered regression. Consumers: runHeadlessBrowserFixture().
 * Rationale: 1280 desktop and 390 mobile exercise both primary layout modes.
 */
const viewports = [
    {width: 1280, height: 900},
    {width: 390, height: 844},
];
/** Local state polling delay for one asynchronous browser checkpoint.
 * Type: integer. Units: milliseconds. Scope: bounded dialog fixture waits.
 * Consumers: waitFor(). Rationale: let loopback changes settle without a
 *   busy DevTools polling loop.
 */
const browserPollIntervalMs = 25;
/** Slow start-response delay for preparation cancellation coverage.
 * Type: integer. Units: milliseconds. Scope: one `/start?scenario=slow` request.
 * Consumers: loopback server. Rationale: give the UI time to expose Cancel
 *   before the authorized start response returns.
 */
const slowStartDelayMs = 750;
/** Expiration offset for short-lived fixture capabilities.
 * Type: integer. Units: seconds. Scope: one browser preparation journey.
 * Consumers: start endpoint fixture. Rationale: outlast the test while staying
 *   distinct from long-lived production credentials.
 */
const fixtureCapabilityLifetimeSeconds = 60;
/** Non-warning memory limit for the regular tiny manifest.
 * Type: integer. Units: bytes. Scope: Blob fallback admission fixture.
 * Consumers: default manifest. Rationale: its 21-byte payload remains below
 *   this boundary and exercises the normal ready state.
 */
const fixtureMemoryWarningBytes = 1024;
/** Blob fallback hard cap used by the normal and refusal fixtures.
 * Type: integer. Units: bytes. Scope: manifest memory policy.
 * Consumers: default and oversize manifests. Rationale: admit tiny output and
 *   reject the explicit above-cap case before any transfer.
 */
const fixtureMemoryMaximumBytes = 4096;
/** Payload declaration just above the test hard cap.
 * Type: integer. Units: bytes. Scope: unsupported fallback fixture metadata.
 * Consumers: oversized manifest. Rationale: exercise rejection without
 *   allocating or fetching a large payload.
 */
const oversizeFixtureBytes = 5000;
/** Production maximum number of archive paths disclosed in the dialog.
 * Type: integer. Units: rows. Scope: expanded manifest file list.
 * Consumers: bounded-render assertions. Rationale: pin the current lazy list
 *   contract using a metadata-only manifest just beyond its boundary.
 */
const visibleArchivePathCount = 100;
/** Additional rows in the bounded-list fixture, beyond the visible cap.
 * Type: integer. Units: rows. Scope: one large metadata manifest.
 * Consumers: fixture size and excess-row assertion. Rationale: five surplus
 *   entries produce a meaningful disclosure count with no archive transfer.
 */
const hiddenArchivePathCount = 5;
/** Memory-policy multiplier for the intentionally permissive large metadata list.
 * Type: integer. Units: ratio. Scope: non-transfer many-file UI fixture only.
 * Consumers: its warning and hard limit. Rationale: avoid memory refusal for
 *   metadata inspection; no archive data is fetched in this scenario.
 */
const manyManifestMemoryLimitMultiplier = 2000;
/** Count of tiny file entries used to prove that path disclosure is bounded.
 * Type: integer. Units: entries. Scope: one large-manifest presentation case.
 * Consumers: manifest fixture and lazy-list bound assertions.
 * Rationale: five rows beyond the 100-row UI cap proves truncation without
 *   downloading any archive payload or creating a capacity workload.
 */
const boundedListFixtureEntryCount = visibleArchivePathCount + hiddenArchivePathCount;
/** Contiguous filename segment length used to assert narrow-screen wrapping.
 * Type: integer. Units: characters. Scope: first entry in the many-file case.
 * Consumers: metadata fixture. Rationale: exceed line width without adding
 *   archive bytes or a file transfer workload.
 */
const longPathSegmentLength = 140;
/** Maximum centerline offset allowed for collapsed footer controls sharing a row.
 * Type: integer. Units: CSS pixels. Scope: collapsed download footer alignment.
 * Consumers: footer geometry assertion at desktop and mobile widths.
 * Rationale: two pixels absorbs fractional layout rounding while detecting wrap.
 */
const collapsedFooterRowTolerancePx = 2;
/** Required native disclosure touch target under narrow/coarse input.
 * Type: integer. Units: CSS pixels. Scope: public dialog contents summary.
 * Consumers: mobile footer geometry assertion. Rationale: match the 44px shared
 *   compact action target policy for reliable touch activation.
 */
const minimumDisclosureTouchHeightPx = 44;
/** Tab events traversing the small ready-state focus set.
 * Type: integer. Units: key presses. Scope: one ready dialog focus journey.
 * Consumers: keyboard focus loop. Rationale: cross both action buttons and the
 *   content disclosure, including one wrap, while checking hidden exclusion.
 */
const keyboardTraversalSteps = 8;
/** Tiny source payloads for three real client ZIP transfers.
 * Type: Record<string,number>. Units: bytes. Scope: normal manifest output.
 * Consumers: manifest totals and source response bodies. Rationale: exercise
 *   the actual ZIP writer with negligible loopback traffic.
 */
const fixtureFileBytes = {first: 7, second: 5, third: 9};
const regularFixtureTotalBytes = Object.values(fixtureFileBytes).reduce((sum, size) => sum + size, 0);
/** Portion of the held transfer source returned before its response is paused.
 * Type: integer. Units: bytes. Scope: active-transfer cancellation fixture.
 * Consumers: `/file/hold` response. Rationale: expose a real partial body to
 *   the production reader before cancellation removes the incomplete output.
 */
const heldSourcePrefixBytes = 3;

const {dialog: renderedDialog, stylesheets} = JSON.parse(execFileSync(php, [
    path.join(root, 'tests/support/gallery_download_dialog_render_fixture.php'),
], {encoding: 'utf8', windowsHide: true}));
const defaultManifest = {
    ok: true,
    filename: 'gallery.zip',
    files: [
        {name: 'Albums/2026/first.jpg', size: fixtureFileBytes.first,
            width: 480, height: 640, url: '/file/first'},
        {name: 'Albums/2026/second.pdf', size: fixtureFileBytes.second, url: '/file/second'},
        {name: '<em data-proof>sample</em>.jpg', size: fixtureFileBytes.third, url: '/file/third'},
    ],
    total_files: 3,
    total_bytes: regularFixtureTotalBytes,
    memory_fallback_warning_bytes: fixtureMemoryWarningBytes,
    memory_fallback_max_bytes: fixtureMemoryMaximumBytes,
};
const startRequestCounts = new Map();
let activeHeldSourceResponses = 0;
const startPayload = {
    ok: true,
    capability: 'gallery-dialog-test-capability-0000000000000000000000000000',
    issued_at: Math.floor(Date.now() / 1000),
    expires_at: Math.floor(Date.now() / 1000) + fixtureCapabilityLifetimeSeconds,
    capability_transport: {type: 'header', header: 'X-PHP-Gallery-Download-Capability'},
};
const routes = new Map([
    ...stylesheets.map(file => ['/' + file, 'public/' + file]),
    ['/download.js', 'public/assets/gallery-modules/gallery-download.js'],
    ['/zip-stream-writer.js', 'public/assets/gallery-modules/zip-stream-writer.js'],
]);
const page = `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
${stylesheets.map(file => '<link rel="stylesheet" href="/' + file + '">').join('\n')}</head><body>
<main><form><button class="button" type="submit" data-gallery-download
data-gallery-download-start-url="/start" data-gallery-download-title="Test gallery">Download</button></form></main>
${renderedDialog}
<p id="results"></p>
<script>window.PHP_GALLERY_I18N={strings:{}};</script>
<script>
window.__directMode='cancel'; window.__savedChunks=[]; window.__committed=false;
window.__finalizeStarted=false; window.__releaseFinalize=null; window.__aborted=false;
window.setFixtureTheme=mode=>{
 const values=mode==='dark'?{panel:'#18212b',ink:'#f0f4f8',line:'#526274'}
  :{panel:'#f9f3e8',ink:'#14202d',line:'#d8cbb8'};
 for(const [name,value] of Object.entries(values)) document.documentElement.style.setProperty('--'+name,value);
};
window.setFixtureTheme('light');
window.__fixtureShowSaveFilePicker=async()=>{
 if(window.__directMode==='cancel') throw new DOMException('User cancelled chooser','AbortError');
 return {name:'gallery.zip',createWritable:async()=>({
  write:async bytes=>{
   const chunk=Array.from(bytes); window.__savedChunks.push(chunk);
   if(window.__directMode==='pending-finalize' && !window.__finalizeStarted && chunk[0]===80 && chunk[1]===75 && chunk[2]===1 && chunk[3]===2){
    window.__finalizeStarted=true;
    await new Promise(resolve=>{window.__releaseFinalize=resolve;});
   }
  },
  close:async()=>{window.__committed=true;},abort:async()=>{window.__aborted=true;}
 })};
};
window.showSaveFilePicker=window.__fixtureShowSaveFilePicker;
</script>
<script type="module">import {setupGalleryDownload} from '/download.js'; setupGalleryDownload(); window.__downloadReady=true;</script>
</body></html>`;

const server = createServer(async (request, response) => {
    const url = new URL(request.url || '/', 'http://127.0.0.1');
    if (url.pathname === '/') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'}).end(page);
        return;
    }
    if (url.pathname === '/start') {
        const scenario = new URL(request.url || '/', 'http://127.0.0.1').searchParams.get('scenario') || 'ready';
        const requestCount = (startRequestCounts.get(scenario) || 0) + 1;
        startRequestCounts.set(scenario, requestCount);
        if (scenario === 'fail-once' && requestCount === 1) {
            response.writeHead(503, {'Content-Type': 'application/json'}).end(JSON.stringify({
                ok: false,
                error: 'Fixture preparation failed.',
            }));
            return;
        }
        if (scenario === 'slow') {
            setTimeout(() => {
                if (response.destroyed) return;
                response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify({
                    ...startPayload,
                    manifest_url: '/manifest?scenario=ready',
                }));
                }, slowStartDelayMs);
            return;
        }
        if (scenario === 'fail') {
            response.writeHead(503, {'Content-Type': 'application/json'}).end(JSON.stringify({
                ok: false,
                error: 'Fixture preparation failed.',
            }));
            return;
        }
        const manifestUrl = '/manifest?scenario=' + encodeURIComponent(
            scenario === 'fail-once' ? 'ready' : scenario,
        );
        response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify({
            ...startPayload,
            manifest_url: manifestUrl,
        }));
        return;
    }
    if (url.pathname === '/manifest') {
        const scenario = url.searchParams.get('scenario') || 'ready';
        let payload = defaultManifest;
        if (scenario === 'empty') {
            payload = {...defaultManifest, files: [], total_files: 0, total_bytes: 0};
        } else if (scenario === 'oversize') {
            payload = {...defaultManifest, files: [{name: 'large.jpg', size: oversizeFixtureBytes, url: '/file/large'}],
                total_files: 1, total_bytes: oversizeFixtureBytes,
                memory_fallback_max_bytes: fixtureMemoryMaximumBytes};
        } else if (scenario === 'many') {
            const files = Array.from({length: boundedListFixtureEntryCount}, (_, index) => ({
                name: `Folder/${String(index).padStart(3, '0')}-<em data-proof>sample</em>${index === 0 ? 'x'.repeat(longPathSegmentLength) : ''}.jpg`,
                size: 0,
                url: `/file/${index}`,
            }));
            payload = {...defaultManifest, files, total_files: files.length, total_bytes: 0,
                memory_fallback_warning_bytes: fixtureMemoryMaximumBytes * manyManifestMemoryLimitMultiplier,
                memory_fallback_max_bytes: fixtureMemoryMaximumBytes * manyManifestMemoryLimitMultiplier};
        } else if (scenario === 'cancel-transfer') {
            payload = {...defaultManifest, files: defaultManifest.files.map((file, index) => ({
                ...file,
                url: index === 0 ? '/file/hold' : file.url,
            }))};
        }
        response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify(payload));
        return;
    }
    if (url.pathname === '/transfer-status') {
        response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify({
            active: activeHeldSourceResponses,
        }));
        return;
    }
    if (url.pathname === '/file/hold') {
        activeHeldSourceResponses += 1;
        response.writeHead(200, {'Content-Type': 'application/octet-stream',
            'Content-Length': String(fixtureFileBytes.first)});
        response.write(Buffer.alloc(heldSourcePrefixBytes, 1));
        response.on('close', () => { activeHeldSourceResponses = Math.max(0, activeHeldSourceResponses - 1); });
        return;
    }
    if (url.pathname.startsWith('/file/')) {
        const fileBytes = url.pathname.endsWith('/first') ? fixtureFileBytes.first
            : url.pathname.endsWith('/second') ? fixtureFileBytes.second : fixtureFileBytes.third;
        response.writeHead(200, {'Content-Type': 'application/octet-stream',
            'Content-Length': String(fileBytes)}).end(Buffer.alloc(fileBytes, 1));
        return;
    }
    const relative = routes.get(url.pathname);
    if (!relative) {
        response.writeHead(404).end();
        return;
    }
    try {
        const content = await readFile(path.join(root, relative));
        response.writeHead(200, {
            'Content-Type': relative.endsWith('.css') ? 'text/css' : 'text/javascript',
        }).end(content);
    } catch {
        response.writeHead(404).end();
    }
});

await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
try {
    for (const viewport of viewports) {
        startRequestCounts.clear();
        activeHeldSourceResponses = 0;
        const url = `http://127.0.0.1:${server.address().port}/`;
        const {result, exitCode} = await runHeadlessBrowserFixture(browser, url,
            'gallery-download-dialog-', {
                viewport,
                touchEmulation: viewport.width < 500,
                timeoutMs: fixtureDeadlineMs,
                timeoutExpression: 'document.querySelector("[data-gallery-download-dialog]")?.outerHTML || ""',
                interact: async ({evaluate, key, touch, captureScreenshot}) => {
                    const waitFor = async expression => {
                        const deadline = Date.now() + fixtureDeadlineMs;
                        while (Date.now() < deadline) {
                            const value = await evaluate(expression);
                            if (value) return value;
                            await new Promise(resolve => setTimeout(resolve, browserPollIntervalMs));
                        }
                        throw new Error('Gallery download dialog browser checkpoint expired.');
                    };
                    await waitFor('window.__downloadReady === true');
                    const initial = await evaluate(`(() => {
                        const dialog=document.querySelector('[data-gallery-download-dialog]');
                        const hidden=[...dialog.querySelectorAll('[data-download-start], [data-download-retry], [data-download-cancel], [data-download-close]')];
                        return {native:dialog instanceof HTMLDialogElement,
                            hidden: hidden.map(button=>({hidden:button.hidden,display:getComputedStyle(button).display,
                                tabbable:button.tabIndex>=0 && !button.hidden})),
                            summaryHidden:dialog.querySelector('[data-download-summary]').hidden,
                            summaryDisplay:getComputedStyle(dialog.querySelector('[data-download-summary]')).display,
                            contentsHidden:dialog.querySelector('[data-download-contents]').hidden};
                    })()`);
                    assert.equal(initial.native, true);
                    assert.equal(initial.summaryHidden, true);
                    assert.equal(initial.summaryDisplay, 'none');
                    assert.equal(initial.contentsHidden, true);
                    assert.ok(initial.hidden.every(action => action.hidden && action.display === 'none' && !action.tabbable));
                    if (touch) {
                        const point = await evaluate(`(() => {const r=document.querySelector('[data-gallery-download]').getBoundingClientRect();return {x:r.left+r.width/2,y:r.top+r.height/2};})()`);
                        await touch('touchStart', point.x, point.y, 1);
                        await touch('touchEnd', point.x, point.y, 1);
                    } else {
                        await evaluate("document.querySelector('[data-gallery-download]').click()");
                    }
                    await waitFor("!document.querySelector('[data-download-summary]').hidden");
                    assert.deepEqual(await evaluate(stage3Expression('[data-gallery-download-dialog]', {
                        family: 'dialog', modal: true, hidden: false,
                    })), [], 'download ready dialog');
                    assert.deepEqual(await evaluate(stage3Expression('[data-download-status]', {
                        family: 'feedback', state: 'decision',
                    })), [], 'download decision feedback');
                    const ready = await evaluate(`(() => {
                        const dialog=document.querySelector('[data-gallery-download-dialog]');
                        const button=name=>dialog.querySelector('[data-download-'+name+']');
                        const hidden=[...dialog.querySelectorAll('[data-download-start], [data-download-retry], [data-download-cancel], [data-download-close]')];
                        const filename=dialog.querySelector('[data-download-filename]');
                        return {open:dialog.open, title:dialog.querySelector('#gallery-download-title').textContent,
                            filename:filename.textContent, filenameHtml:filename.innerHTML,
                            fileCount:dialog.querySelector('[data-download-file-count]').textContent.trim(),
                            sourceSize:dialog.querySelector('[data-download-source-size]').textContent.trim(),
                            format:[...dialog.querySelectorAll('[data-download-facts] dt')].map(term=>({
                                term:term.textContent.trim(),
                                value:term.nextElementSibling?.textContent.trim() || '',
                            })),
                            details:dialog.querySelector('[data-download-contents]').hidden,
                            summaryHidden:dialog.querySelector('[data-download-summary]').hidden,
                            summaryDisplay:getComputedStyle(dialog.querySelector('[data-download-summary]')).display,
                            actions:{start:!button('start').hidden,cancel:!button('cancel').hidden,
                                retry:!button('retry').hidden,close:!button('close').hidden},
                            accessibleActions:[...dialog.querySelectorAll('[data-download-start], [data-download-retry], [data-download-cancel], [data-download-close]')]
                                .map(action=>({text:action.textContent.trim(),label:action.getAttribute('aria-label'),
                                    title:action.getAttribute('title')})),
                            computed: hidden.map(action=>({hidden:action.hidden,display:getComputedStyle(action).display,
                                tabbable:action.tabIndex>=0 && !action.hidden})),
                            focused:document.activeElement?.matches('[data-download-start]')===true,
                            dialogWidth:dialog.getBoundingClientRect().width,
                            viewportWidth:innerWidth,
                            footerLayout:(()=>{
                                const footer=dialog.querySelector('.gallery-download-footer');
                                const contents=dialog.querySelector('[data-download-contents]');
                                const actions=dialog.querySelector('.gallery-download-actions');
                                const summary=contents.querySelector('summary');
                                const footerRect=footer.getBoundingClientRect();
                                const contentsRect=contents.getBoundingClientRect();
                                const actionsRect=actions.getBoundingClientRect();
                                const summaryRect=summary.getBoundingClientRect();
                                return {sameRow:Math.abs((contentsRect.top+contentsRect.height/2)
                                    -(actionsRect.top+actionsRect.height/2))<=${collapsedFooterRowTolerancePx},
                                    summaryHeight:summaryRect.height,
                                    footerWidth:footerRect.width,contentsWidth:contentsRect.width};
                            })(),
                            panelBg:getComputedStyle(dialog).backgroundColor,
                            foreground:getComputedStyle(dialog).color};
                    })()`);
                    assert.equal(ready.open, true);
                    assert.equal(ready.title, 'Test gallery');
                    assert.equal(ready.filename, 'gallery.zip');
                    assert.equal(ready.filenameHtml, 'gallery.zip');
                    assert.equal(ready.fileCount, '3');
                    assert.ok(ready.sourceSize.includes('21'));
                    assert.ok(ready.format.some(entry => entry.term.toLowerCase() === 'format'
                        && entry.value.toUpperCase() === 'ZIP'));
                    assert.equal(ready.details, false);
                    assert.equal(ready.summaryHidden, false);
                    assert.notEqual(ready.summaryDisplay, 'none');
                    assert.deepEqual(ready.actions, {start:true,cancel:true,retry:false,close:false});
                    assert.ok(ready.accessibleActions.every(action => action.text !== ''
                        && action.label !== '' && action.title === action.label));
                    assert.deepEqual(ready.computed.map(action => action.display === 'none'),
                        [false,true,false,true]);
                    assert.ok(ready.computed.filter(action => action.hidden)
                        .every(action => action.display === 'none' && !action.tabbable));
                    assert.equal(ready.focused, true);
                    assert.ok(ready.dialogWidth <= ready.viewportWidth);
                    assert.equal(ready.footerLayout.sameRow, true);
                    if (viewport.width < 500) {
                        assert.ok(ready.footerLayout.summaryHeight >= minimumDisclosureTouchHeightPx);
                    }
                    assert.equal(ready.foreground, 'rgb(20, 32, 45)');
                    await captureScreenshot({fullPage:false});
                    await evaluate("window.setFixtureTheme('dark')");
                    assert.deepEqual(await evaluate(stage3Expression('[data-gallery-download-dialog]', {
                        family: 'dialog', modal: true,
                    })), [], 'download dialog in dark Theme');
                    const darkTheme = await evaluate(`(() => ({
                        foreground:getComputedStyle(document.querySelector('[data-gallery-download-dialog]')).color,
                        background:getComputedStyle(document.querySelector('[data-gallery-download-dialog]')).backgroundColor
                    }))()`);
                    assert.equal(darkTheme.foreground, 'rgb(240, 244, 248)');
                    assert.notEqual(darkTheme.background, ready.panelBg);
                    const darkAction = await evaluate(`(() => {
                        const button = getComputedStyle(document.querySelector('[data-download-start]'));
                        return (${stage3Contrast})(button.color, button.backgroundColor);
                    })()`);
                    assert.ok(darkAction.opaque && darkAction.contrast >= minimumDialogContrast,
                        'Save ZIP remains readable in the dark Theme');
                    for (const palette of ['dark', 'light']) {
                        await evaluate(`window.setFixtureTheme(${JSON.stringify(palette)})`);
                        const descriptions = await evaluate(`(() => {
                            const measure = ${stage3Contrast};
                            const dialog = document.querySelector('[data-gallery-download-dialog]');
                            const background = getComputedStyle(dialog).backgroundColor;
                            return [...dialog.querySelectorAll('[data-download-filename-caption], [data-download-facts] dt')]
                                .map(node => measure(getComputedStyle(node).color, background));
                        })()`);
                        assert.ok(descriptions.length > 0 && descriptions.every(({opaque, contrast}) =>
                            opaque && contrast >= minimumDialogContrast),
                        `Download filename and metadata labels remain readable in the ${palette} Theme`);
                    }
                    await evaluate("window.setFixtureTheme('light')");
                    await evaluate("document.querySelector('[data-download-contents] summary').focus()");
                    let keyboardBodyIntermission = false;
                    let keyboardReturnedFromBody = false;
                    for (let tab = 0; tab < keyboardTraversalSteps; tab += 1) {
                        await key('keyDown', 'Tab');
                        await key('keyUp', 'Tab');
                        const focus = await evaluate(`(() => {
                            const dialog=document.querySelector('[data-gallery-download-dialog]');
                            const active=document.activeElement;
                            return {inside:dialog.contains(active),hidden:!!active.closest('[hidden]'),
                                body:active===document.body,
                                modal:dialog.matches(':modal'), dialogOpen:dialog.open,
                                tag:active.tagName,marker:active.getAttribute('data-download-start')!==null?'start'
                                    :active.getAttribute('data-download-cancel')!==null?'cancel'
                                        :active.getAttribute('data-download-retry')!==null?'retry'
                                            :active.getAttribute('data-download-close')!==null?'close'
                                                :active.matches('summary')?'summary':'other',
                                hiddenButton:active.matches('[data-download-start], [data-download-retry], [data-download-cancel], [data-download-close]')
                                    && active.hidden};
                        })()`);
                        assert.ok(focus.modal && focus.dialogOpen && !focus.hidden && !focus.hiddenButton
                            && (focus.inside || focus.body), JSON.stringify({tab,focus}));
                        if (focus.body) keyboardBodyIntermission = true;
                        if (keyboardBodyIntermission && focus.inside) keyboardReturnedFromBody = true;
                    }
                    assert.equal(keyboardBodyIntermission, true,
                        'Chromium native modal Tab sequence should expose its browser-chrome BODY intermission.');
                    assert.equal(keyboardReturnedFromBody, true,
                        'Keyboard traversal should return from the browser-chrome BODY step to a dialog control.');
                    await evaluate("document.querySelector('[data-download-contents]').open=true");
                    await waitFor("document.querySelector('[data-download-files]').children.length === 3");
                    const expandedFileListVisible = await evaluate(
                        "document.querySelector('[data-download-files]').getClientRects().length > 0",
                    );
                    assert.equal(expandedFileListVisible, true);
                    const expandedFooterLayout = await evaluate(`(() => {
                        const footer=document.querySelector('.gallery-download-footer');
                        const contents=footer.querySelector('[data-download-contents]');
                        const actions=footer.querySelector('.gallery-download-actions');
                        const footerRect=footer.getBoundingClientRect();
                        const contentsRect=contents.getBoundingClientRect();
                        const actionsRect=actions.getBoundingClientRect();
                        return {fullWidth:contentsRect.width>=footerRect.width-${collapsedFooterRowTolerancePx},
                            actionsBelow:actionsRect.top>=contentsRect.bottom-${collapsedFooterRowTolerancePx}};
                    })()`);
                    assert.deepEqual(expandedFooterLayout, {fullWidth:true,actionsBelow:true});
                    const paths = await evaluate(`(() => ({
                        rows:[...document.querySelectorAll('[data-download-files] li')].map(row=>({
                            name:row.querySelector('.gallery-download-file-name')?.textContent || '',
                            meta:row.querySelector('.gallery-download-file-meta')?.textContent || '',
                            html:row.innerHTML,
                        })),
                        injected:document.querySelector('[data-download-files]').querySelector('img, em')!==null,
                        listStyle:getComputedStyle(document.querySelector('[data-download-files]')).listStyleType
                    }))()`);
                    assert.deepEqual(paths.rows.map(row=>row.name), defaultManifest.files.map(file=>file.name));
                    assert.equal(paths.injected, false);
                    assert.ok(paths.rows[0].meta.startsWith('7 B'));
                    assert.match(paths.rows[0].meta, /480\s*×\s*640\s*px/);
                    assert.ok(paths.rows[1].meta.startsWith('5 B'));
                    assert.equal(paths.rows[1].meta.includes('×'), false);
                    assert.equal(paths.rows[2].name, '<em data-proof>sample</em>.jpg');
                    assert.ok(paths.rows[2].meta.startsWith('9 B'));
                    assert.equal(paths.rows[2].meta.includes('×'), false);
                    assert.equal(paths.rows[2].html.includes('&lt;em data-proof&gt;'), true);
                    assert.equal(paths.listStyle, 'none');
                    await captureScreenshot({fullPage:false});
                    await evaluate("document.querySelector('[data-download-close]').click()");
                    await waitFor("document.querySelector('[data-gallery-download-dialog]').hidden === true");
                    const cleared = await evaluate(`(() => ({filename:document.querySelector('[data-download-filename]').textContent,
                        summaryHidden:document.querySelector('[data-download-summary]').hidden,
                        focused:document.activeElement?.matches('[data-gallery-download]')}))()`);
                    assert.deepEqual(cleared, {filename:'',summaryHidden:true,focused:true});

                    const trigger = "document.querySelector('[data-gallery-download]')";
                    await evaluate(`${trigger}.dataset.galleryDownloadStartUrl='/start?scenario=slow'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-cancel]').hidden");
                    await evaluate("document.querySelector('[data-download-cancel]').click()");
                    await waitFor("!document.querySelector('[data-download-retry]').hidden");
                    const cancelled = await evaluate(`(() => {
                        const dialog=document.querySelector('[data-gallery-download-dialog]');
                        const hidden=selector=>dialog.querySelector(selector).hidden;
                        return {start:hidden('[data-download-start]'),cancel:hidden('[data-download-cancel]'),
                            retry:!hidden('[data-download-retry]'),close:!hidden('[data-download-close]'),
                            summaryHidden:dialog.querySelector('[data-download-summary]').hidden,
                            retryDisplay:getComputedStyle(dialog.querySelector('[data-download-retry]')).display};
                    })()`);
                    assert.deepEqual({start:cancelled.start,cancel:cancelled.cancel,retry:cancelled.retry,
                        close:cancelled.close,summaryHidden:cancelled.summaryHidden},
                        {start:true,cancel:true,retry:true,close:true,summaryHidden:true});
                    assert.notEqual(cancelled.retryDisplay, 'none');
                    await evaluate("document.querySelector('[data-download-retry]').click()");
                    await waitFor("!document.querySelector('[data-download-start]').hidden");
                    await evaluate("document.querySelector('[data-download-close]').click()");
                    await waitFor("document.querySelector('[data-gallery-download-dialog]').open === false");

                    await evaluate(`${trigger}.dataset.galleryDownloadStartUrl='/start?scenario=fail-once'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-retry]').hidden");
                    const failed = await evaluate(`(() => {
                        const dialog=document.querySelector('[data-gallery-download-dialog]');
                        return {retry:!dialog.querySelector('[data-download-retry]').hidden,
                            close:!dialog.querySelector('[data-download-close]').hidden,
                            summaryHidden:dialog.querySelector('[data-download-summary]').hidden,
                            startDisplay:getComputedStyle(dialog.querySelector('[data-download-start]')).display};
                    })()`);
                    assert.deepEqual(failed, {retry:true,close:true,summaryHidden:true,startDisplay:'none'});
                    await evaluate("document.querySelector('[data-download-retry]').click()");
                    await waitFor("!document.querySelector('[data-download-start]').hidden");
                    await evaluate("document.querySelector('[data-download-close]').click()");

                    await evaluate(`${trigger}.dataset.galleryDownloadStartUrl='/start?scenario=empty'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-close]').hidden");
                    const empty = await evaluate(`(() => {
                        const dialog=document.querySelector('[data-gallery-download-dialog]');
                        return {start:!dialog.querySelector('[data-download-start]').hidden,
                            cancel:!dialog.querySelector('[data-download-cancel]').hidden,
                            retry:!dialog.querySelector('[data-download-retry]').hidden,
                            close:!dialog.querySelector('[data-download-close]').hidden,
                        fileCount:dialog.querySelector('[data-download-file-count]').textContent.trim(),
                        sourceSize:dialog.querySelector('[data-download-source-size]').textContent.trim(),
                            contentsHidden:dialog.querySelector('[data-download-contents]').hidden};
                    })()`);
                    assert.deepEqual({start:empty.start,cancel:empty.cancel,retry:empty.retry,
                        close:empty.close,fileCount:empty.fileCount,contentsHidden:empty.contentsHidden},
                        {start:false,cancel:false,retry:false,close:true,fileCount:'0',contentsHidden:true});
                    assert.ok(empty.sourceSize.includes('0'));
                    await evaluate("document.querySelector('[data-download-close]').click()");

                    await evaluate(`delete window.showSaveFilePicker;
                        ${trigger}.dataset.galleryDownloadStartUrl='/start?scenario=oversize'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-close]').hidden");
                    const oversize = await evaluate(`(() => {
                        const dialog=document.querySelector('[data-gallery-download-dialog]');
                        return {start:dialog.querySelector('[data-download-start]').hidden,
                            cancel:dialog.querySelector('[data-download-cancel]').hidden,
                            retry:dialog.querySelector('[data-download-retry]').hidden,
                            close:!dialog.querySelector('[data-download-close]').hidden,
                            warning:!dialog.querySelector('[data-download-warning]').hidden};
                    })()`);
                    assert.deepEqual(oversize, {start:true,cancel:true,retry:true,close:true,warning:true});
                    await evaluate("document.querySelector('[data-download-close]').click()");
                    await evaluate('window.showSaveFilePicker=window.__fixtureShowSaveFilePicker');

                    await evaluate(`${trigger}.dataset.galleryDownloadStartUrl='/start?scenario=many'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-contents]').hidden");
                    await evaluate("document.querySelector('[data-download-contents]').open=true");
                    await waitFor(`document.querySelector('[data-download-files]').children.length === ${visibleArchivePathCount}`);
                    const bounded = await evaluate(`(() => {
                        const list=document.querySelector('[data-download-files]');
                        const first=list.firstElementChild;
                        const box=list.getBoundingClientRect(); const row=first.getBoundingClientRect();
                        return {count:list.children.length,moreHidden:document.querySelector('[data-download-files-more]').hidden,
                            more:document.querySelector('[data-download-files-more]').textContent,
                            firstName:first.querySelector('.gallery-download-file-name')?.textContent || '',
                            firstMeta:first.querySelector('.gallery-download-file-meta')?.textContent || '',
                            firstHasMarkup:first.querySelector('em')!==null,
                            role:list.getAttribute('role'),
                            listStyle:getComputedStyle(list).listStyleType,
                            rowInside:row.right<=box.right+1,listFits:list.scrollWidth<=list.clientWidth};
                    })()`);
                    assert.equal(bounded.count, visibleArchivePathCount);
                    assert.equal(bounded.moreHidden, false);
                    assert.match(bounded.more, /5/);
                    assert.match(bounded.firstName, /<em data-proof>sample<\/em>/);
                    assert.equal(bounded.firstMeta.includes('×'), false);
                    assert.equal(bounded.firstHasMarkup, false);
                    assert.equal(bounded.role, 'list');
                    assert.equal(bounded.listStyle, 'none');
                    assert.equal(bounded.rowInside, true);
                    assert.equal(bounded.listFits, true);
                    await evaluate("document.querySelector('[data-download-close]').click()");

                    await evaluate(`${trigger}.dataset.galleryDownloadStartUrl='/start'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-start]').hidden");
                    await evaluate("document.querySelector('[data-download-start]').click()");
                    await waitFor("!document.querySelector('[data-download-retry]').hidden");
                    const pickerCancelled = await evaluate(`(() => ({
                        retry:!document.querySelector('[data-download-retry]').hidden,
                        close:!document.querySelector('[data-download-close]').hidden,
                        start:document.querySelector('[data-download-start]').hidden,
                        committed:window.__committed
                    }))()`);
                    assert.deepEqual(pickerCancelled, {retry:true,close:true,start:true,committed:false});
                    await evaluate("window.__directMode='pending-finalize'; document.querySelector('[data-download-retry]').click()");
                    await waitFor("!document.querySelector('[data-download-start]').hidden");
                    await evaluate("document.querySelector('[data-download-start]').click()");
                    await waitFor('window.__finalizeStarted === true');
                    assert.deepEqual(await evaluate(stage3Expression('[data-download-progress-wrap]', {
                        family: 'progress', state: 'confirming', mode: 'indeterminate', hidden: false,
                    })), [], 'download finalization stays indeterminate');
                    const finalizing = await evaluate(`(() => ({
                        start:document.querySelector('[data-download-start]').hidden,
                        retry:document.querySelector('[data-download-retry]').hidden,
                        cancel:document.querySelector('[data-download-cancel]').hidden,
                        close:document.querySelector('[data-download-close]').hidden,
                        committed:window.__committed
                    }))()`);
                    assert.deepEqual(finalizing, {start:true,retry:true,cancel:true,close:true,committed:false});
                    await evaluate('window.__releaseFinalize()');
                    await waitFor("window.__committed === true && !document.querySelector('[data-download-close]').hidden");
                    const direct = await evaluate(`(() => {
                        const bytes=window.__savedChunks.flat();
                        return {committed:window.__committed,byteLength:bytes.length,
                            signature:bytes.slice(0,4),start:document.querySelector('[data-download-start]').hidden,
                            cancel:document.querySelector('[data-download-cancel]').hidden,
                            close:!document.querySelector('[data-download-close]').hidden};
                    })()`);
                    assert.equal(direct.committed, true);
                    assert.ok(direct.byteLength > regularFixtureTotalBytes);
                    assert.deepEqual(direct.signature, [80,75,3,4]);
                    assert.deepEqual({start:direct.start,cancel:direct.cancel,close:direct.close},
                        {start:true,cancel:true,close:true});
                    await evaluate("document.querySelector('[data-download-close]').click()");

                    await evaluate(`${trigger}.dataset.galleryDownloadTitle='Reopened gallery'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-start]').hidden");
                    const reopened = await evaluate(`(() => ({
                        title:document.querySelector('#gallery-download-title').textContent,
                        rows:document.querySelector('[data-download-files]').children.length,
                        detailsOpen:document.querySelector('[data-download-contents]').open,
                        closedHidden:document.querySelector('[data-download-close]').hidden
                    }))()`);
                    assert.deepEqual(reopened, {title:'Reopened gallery',rows:0,detailsOpen:false,closedHidden:true});
                    await evaluate(`delete window.showSaveFilePicker;
                        URL.createObjectURL=blob=>{window.__blob=blob;return 'blob:gallery-download-test';};
                        URL.revokeObjectURL=()=>{};
                        HTMLAnchorElement.prototype.click=function(){window.__blobDownload=this.download;};
                        document.querySelector('[data-download-start]').click()`);
                    await waitFor("document.querySelector('[data-download-close]').hidden === false && window.__blob instanceof Blob");
                    const blobHandoff = await evaluate(`(() => ({
                        name:window.__blobDownload,type:window.__blob.type,size:window.__blob.size,
                        close:!document.querySelector('[data-download-close]').hidden,
                        retry:!document.querySelector('[data-download-retry]').hidden
                    }))()`);
                    assert.equal(blobHandoff.name, 'gallery.zip');
                    assert.equal(blobHandoff.type, 'application/zip');
                    assert.ok(blobHandoff.size > regularFixtureTotalBytes);
                    assert.equal(blobHandoff.close, true);
                    assert.equal(blobHandoff.retry, false);
                    await evaluate("document.querySelector('[data-download-close]').click()");

                    await evaluate('window.showSaveFilePicker=window.__fixtureShowSaveFilePicker');
                    await evaluate(`${trigger}.dataset.galleryDownloadStartUrl='/start?scenario=cancel-transfer'; ${trigger}.click()`);
                    await waitFor("!document.querySelector('[data-download-start]').hidden");
                    await evaluate("window.__directMode='transfer-cancel'; window.__aborted=false; window.__committed=false; window.__savedChunks=[]; document.querySelector('[data-download-start]').click()");
                    await waitFor("!document.querySelector('[data-download-progress-wrap]').hidden");
                    await waitFor("fetch('/transfer-status').then(response=>response.json()).then(state=>state.active>0)");
                    const transferring = await evaluate(`(() => ({
                        current:document.querySelector('[data-download-current]').textContent,
                        start:document.querySelector('[data-download-start]').hidden,
                        cancel:!document.querySelector('[data-download-cancel]').hidden,
                        retry:document.querySelector('[data-download-retry]').hidden,
                        close:document.querySelector('[data-download-close]').hidden,
                        writes:window.__savedChunks.length,
                        committed:window.__committed
                    }))()`);
                    assert.ok(transferring.current.length > 0);
                    assert.deepEqual({start:transferring.start,cancel:transferring.cancel,
                        retry:transferring.retry,close:transferring.close},
                        {start:true,cancel:true,retry:true,close:true});
                    assert.ok(transferring.writes > 0);
                    assert.equal(transferring.committed, false);
                    await evaluate("document.querySelector('[data-download-cancel]').click()");
                    await waitFor("!document.querySelector('[data-download-retry]').hidden");
                    await waitFor("fetch('/transfer-status').then(response=>response.json()).then(state=>state.active===0)");
                    const abortedTransfer = await evaluate(`(() => ({
                        aborted:window.__aborted,committed:window.__committed,
                        start:document.querySelector('[data-download-start]').hidden,
                        cancel:document.querySelector('[data-download-cancel]').hidden,
                        retry:!document.querySelector('[data-download-retry]').hidden,
                        close:!document.querySelector('[data-download-close]').hidden
                    }))()`);
                    assert.deepEqual(abortedTransfer, {aborted:true,committed:false,
                        start:true,cancel:true,retry:true,close:true});
                    await evaluate("document.querySelector('[data-download-close]').click()");
                    await evaluate("document.querySelector('#results').textContent='BROWSER PASS download dialog rendered, state and transfer assertions'");
                },
            });
        assert.equal(exitCode, 0, result);
        assert.match(result, /BROWSER PASS/);
    }
} finally {
    server.close();
}
console.log('PASS production gallery download dialog markup, state visibility, metadata safety and responsive Chromium rendering');
