/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/description_overlay_public_browser_test.mjs
 * Module Type: Browser Regression Test
 * Purpose: Capture the production public lightbox description overlay across viewer modes.
 * Responsibilities: Exercise view-generated physical/Smart metadata, current-photo binding and mode gating in owned Chromium.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createServer} from 'node:http';
import {mkdir, readFile, writeFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const executable = process.argv[2];
const php = process.argv[3] || process.env.PHP_BINARY || 'php';
const candidateSha = execFileSync('git', ['rev-parse', 'HEAD'], {
    cwd: root,
    encoding: 'utf8',
    windowsHide: true,
}).trim();
// Purpose: Bound each production image and viewer-mode checkpoint.
// Type: integer. Units: milliseconds. Scope: one browser checkpoint.
// Consumers: waitFor(). Rationale: deterministic local SVG data is decoded without network waits; 12 seconds leaves browser lifecycle headroom.
const checkpointDeadlineMs = 12000;
// Purpose: Pace identity and render polling.
// Type: integer. Units: milliseconds. Scope: one owned viewer checkpoint.
// Consumers: waitFor(). Rationale: 25 ms promptly observes current image commits without excessive DevTools calls.
const pollIntervalMs = 25;
// Purpose: Keep consistent height for matched responsive evidence.
// Type: integer. Units: CSS pixels. Scope: public viewer screenshot set.
// Consumers: setViewport(). Rationale: width varies while height remains stable.
const viewportHeight = 900;
if (!executable || executable.startsWith('--')) {
    console.log('SKIP public description overlay browser test: supply the path to an installed Chrome/Edge executable.');
    process.exit(0);
}
const fixturePath = path.join(root, 'tests/support/description_overlay_public_render_fixture.php');
const html = execFileSync(php, [fixturePath], {
    encoding: 'utf8',
    maxBuffer: 4 * 1024 * 1024,
    windowsHide: true,
});
const server = createServer(async (request, response) => {
    const url = new URL(request.url || '/', 'http://127.0.0.1');
    if (url.pathname === '/') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
        response.end(html);
        return;
    }
    if (url.pathname.startsWith('/public/assets/')) {
        const asset = path.resolve(root, '.' + url.pathname);
        if (!asset.startsWith(path.join(root, 'public', 'assets') + path.sep)) {
            response.writeHead(404).end();
            return;
        }
        try {
            response.writeHead(200, {
                'Content-Type': asset.endsWith('.css') ? 'text/css' : 'text/javascript',
            });
            response.end(await readFile(asset));
        } catch {
            response.writeHead(404).end();
        }
        return;
    }
    response.writeHead(404).end();
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
try {
    const url = 'http://127.0.0.1:' + server.address().port + '/';
    const evidenceDirectory = path.join(root, 'cache', 'test-audit', 'photo-description-overlays');
    await mkdir(evidenceDirectory, {recursive: true});
    const {result, exitCode} = await runHeadlessBrowserFixture(executable, url, 'description-overlay-public-', {
        viewport: {width: 1280, height: viewportHeight}, timeoutMs: 120000,
        timeoutExpression: 'document.querySelector("#results")?.textContent || ""',
        interact: async ({evaluate, captureScreenshot, setViewport}) => {
            const structure = await evaluate(`(() => {
                const root=document.querySelector('[data-lightbox-config]');
                const cards=[...document.querySelectorAll('[data-lightbox-image]')];
                return {defaults:root?.dataset.descriptionOverlayDefaults || '', count:cards.length,
                    overridden:cards.filter(card=>card.hasAttribute('data-description-overlay-override')).map(card=>card.dataset.fixtureIdentity)};
            })()`);
            assert.ok(structure.defaults.length > 0, 'One shared gallery overlay default payload exists');
            assert.equal(structure.count, 7, 'Fixture renders the expected photo cards');
            assert.deepEqual(structure.overridden.sort(), ['disabled-photo','fullscreen-only-photo','physical-dark','smart-photo'],
                'Only cards with differing fields carry a sparse photo override');
            const waitFor = async (expression, diagnosticExpression = 'JSON.stringify({url:location.href,ready:window.__overlayViewerReady===true,errors:window.__overlayErrors||[],result:document.querySelector("#results")?.textContent||""})') => {
                const deadline = Date.now() + checkpointDeadlineMs;
                while (Date.now() < deadline) {
                    const value = await evaluate(expression);
                    if (value) return value;
                    await new Promise(resolve => setTimeout(resolve, pollIntervalMs));
                }
                const diagnostic = await evaluate(diagnosticExpression);
                throw new Error('Public overlay viewer checkpoint expired: ' + expression
                    + '; state=' + String(diagnostic || 'unavailable'));
            };
            const open = async identity => {
                await evaluate(`document.querySelector('[data-fixture-identity="${identity}"]').click()`);
                await waitFor(
                    `(() => { const viewer=document.querySelector('[data-lightbox]'); const image=viewer?.querySelector('[data-lightbox-img]'); return !!viewer && !viewer.hidden && image?.complete && image.naturalWidth > 0 && image.dataset.lightboxImageId === document.querySelector('[data-fixture-identity="${identity}"]').dataset.imageId; })()`,
                    `(() => { const card=document.querySelector('[data-fixture-identity="${identity}"]'); const viewer=document.querySelector('[data-lightbox]'); const image=viewer?.querySelector('[data-lightbox-img]'); const short=value=>String(value||'').slice(0,140); return JSON.stringify({url:location.href,ready:window.__overlayViewerReady===true,card:card?{identity:card.dataset.fixtureIdentity,id:card.dataset.imageId,href:card.href,previewSrc:short(card.dataset.previewSrc),fullSrc:short(card.dataset.fullSrc),descriptionOverlay:short(card.dataset.descriptionOverlay)}:null,viewer:viewer?{hidden:viewer.hidden,className:viewer.className,currentImageId:viewer.dataset.currentImageId}:null,image:image?{src:short(image.getAttribute('src')),currentSrc:short(image.currentSrc),complete:image.complete,naturalWidth:image.naturalWidth,naturalHeight:image.naturalHeight,id:image.dataset.lightboxImageId}:null,errors:(window.__overlayErrors||[]).slice(-5).map(short)})})()`,
                );
            };
            const capture = async (name, identity, mode) => {
                await waitFor(`(() => { const viewer=document.querySelector('[data-lightbox]'); const target=viewer?.querySelector('[data-lightbox-description-overlay]'); const image=viewer?.querySelector('[data-lightbox-img]'); const caption=target?.querySelector('[data-description-overlay-text]'); return ${JSON.stringify(mode)} === 'hidden' ? !!target && target.hidden && !!image : !!caption && !target.hidden && image?.dataset.lightboxImageId === document.querySelector('[data-fixture-identity="${identity}"]').dataset.imageId; })()`);
                const state = await evaluate(`(() => {
                    const viewer=document.querySelector('[data-lightbox]');
                    const target=viewer.querySelector('[data-lightbox-description-overlay]');
                    const image=viewer.querySelector('[data-lightbox-img]');
                    const text=target.querySelector('[data-description-overlay-text]');
                    const frame=target.parentElement.getBoundingClientRect();
                    const stage=viewer.querySelector('[data-lightbox-stage]');
                    const stageRect=stage.getBoundingClientRect();
                    const caption=text?.getBoundingClientRect();
                    const insidePhoto=caption && caption.width > 0 && caption.height > 0
                        && caption.left >= Math.max(frame.left, stageRect.left)
                        && caption.right <= Math.min(frame.right, stageRect.right)
                        && caption.top >= Math.max(frame.top, stageRect.top)
                        && caption.bottom <= Math.min(frame.bottom, stageRect.bottom);
                    return {hidden:target.hidden,text:target.textContent,photo:image.dataset.lightboxImageId,
                        expectedPhoto:document.querySelector('[data-fixture-identity="${identity}"]').dataset.imageId,
                        insidePhoto:!!insidePhoto, hudDescription:!!viewer.querySelector('[data-lightbox-description]'),
                        helpOpen:!viewer.querySelector('[data-lightbox-help-panel]').hidden,
                        accessibleDescription:stage.getAttribute('aria-describedby'),
                        background:getComputedStyle(target).backgroundColor,
                        slideshow:viewer.classList.contains('is-slideshow'),
                        fullscreen:viewer.classList.contains('is-fullscreen') || viewer.classList.contains('is-css-fullscreen') || viewer.classList.contains('is-mobile-fullscreen'),
                        font:target.dataset.font,outline:target.classList.contains('is-outline-enabled'),
                        width:innerWidth,height:innerHeight,pageWidth:document.documentElement.scrollWidth,pageHeight:document.documentElement.scrollHeight,
                        pointerEvents:getComputedStyle(target).pointerEvents};
                })()`);
                assert.equal(state.hidden, mode === 'hidden', name + ' overlay visibility');
                assert.equal(state.photo, state.expectedPhoto, name + ' current photo identity');
                assert.equal(state.hudDescription, false, name + ' no description in the viewer toolbar');
                assert.equal(state.helpOpen, false, name + ' full description remains on demand');
                assert.equal(state.pointerEvents, 'none', name + ' overlay input pass-through');
                if (mode === 'shown') {
                    assert.equal(state.insidePhoto, true, name + ' caption is inside the visible photo');
                    assert.equal(state.background, 'rgba(0, 0, 0, 0)', name + ' transparent overlay');
                    assert.equal(state.accessibleDescription, 'lightbox-photo-description');
                }
                const expectedText = {
                    'physical-bright': 'Frozen lake below snow-covered mountains, photographed from the International Space Station.',
                    'physical-dark': 'The Alps illuminated at night, photographed from orbit.',
                    'smart-photo': 'Alps illuminated at night, viewed from orbit.',
                    'disabled-photo': '',
                    'empty-photo': '',
                    'markup-description': '<img src=x onerror=alert(1)> & description',
                    'fullscreen-only-photo': 'The Alps in manual fullscreen.',
                }[identity];
                assert.equal(state.text, mode === 'hidden' ? '' : expectedText, name + ' exact description follows current image identity');
                if (name === 'public-slideshow-bright') assert.equal(state.slideshow, true, 'Slideshow class is active before capture');
                if (name === 'public-fullscreen-dark') assert.equal(state.fullscreen, true, 'Fullscreen mode is active before capture');
                if (identity === 'physical-bright' && mode === 'shown') {
                    assert.equal(state.font, 'sans', name + ' uses default sans typography');
                    assert.equal(state.outline, false, name + ' keeps the default outline off');
                }
                if (identity === 'physical-dark' && name.startsWith('public-slideshow')) {
                    assert.equal(state.font, 'serif', name + ' uses the alternate serif font');
                    assert.equal(state.outline, true, name + ' enables the alternate outline');
                }
                const bytes = Buffer.from(await captureScreenshot(), 'base64');
                await writeFile(path.join(evidenceDirectory, name + '.png'), bytes);
                return {name,width:state.pageWidth,height:state.pageHeight,viewportWidth:state.width,viewportHeight:state.height,photo:state.photo,mode};
            };
            const captures = [];
            await waitFor('window.__overlayViewerReady === true');
            await open('physical-bright');
            await evaluate("document.querySelector('[data-lightbox-action=slideshow]').click()");
            await waitFor("document.querySelector('[data-lightbox]').classList.contains('is-slideshow') && !document.querySelector('[data-lightbox-description-overlay]').hidden");
            const simultaneous = await evaluate(`(() => ({
                slideshow: document.querySelector('[data-lightbox]').classList.contains('is-slideshow'),
                fullscreen: document.querySelector('[data-lightbox]').classList.contains('is-fullscreen') || document.querySelector('[data-lightbox]').classList.contains('is-css-fullscreen') || document.querySelector('[data-lightbox]').classList.contains('is-mobile-fullscreen'),
                shown: !document.querySelector('[data-lightbox-description-overlay]').hidden
            }))()`);
            assert.deepEqual(simultaneous, {slideshow: true, fullscreen: true, shown: true}, 'Slideshow presentation owns fullscreen and keeps its description active');
            captures.push(await capture('public-slideshow-bright', 'physical-bright', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=slideshow]').click()");
            await waitFor("!document.querySelector('[data-lightbox]').classList.contains('is-slideshow') && (document.querySelector('[data-lightbox]').classList.contains('is-fullscreen') || document.querySelector('[data-lightbox]').classList.contains('is-css-fullscreen') || document.querySelector('[data-lightbox]').classList.contains('is-mobile-fullscreen')) && !document.querySelector('[data-lightbox-description-overlay]').hidden");
            captures.push(await capture('public-fullscreen-after-slideshow', 'physical-bright', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await open('physical-dark');
            await evaluate("document.querySelector('[data-lightbox-action=slideshow]').click()");
            await waitFor("document.querySelector('[data-lightbox]').classList.contains('is-slideshow') && !document.querySelector('[data-lightbox-description-overlay]').hidden");
            captures.push(await capture('public-slideshow-dark-serif-outline', 'physical-dark', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await open('physical-dark');
            await evaluate("document.querySelector('[data-lightbox-action=fullscreen]').click()");
            await waitFor("document.querySelector('[data-lightbox]').classList.contains('is-fullscreen') || document.querySelector('[data-lightbox]').classList.contains('is-css-fullscreen') || document.querySelector('[data-lightbox]').classList.contains('is-mobile-fullscreen')");
            captures.push(await capture('public-fullscreen-dark', 'physical-dark', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await open('physical-bright');
            captures.push(await capture('public-lightbox-bright', 'physical-bright', 'shown'));
            await setViewport({width: 1890, height: viewportHeight});
            captures.push(await capture('public-ultrawide-lightbox', 'physical-bright', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=next]').click()");
            await waitFor("(() => { const viewer=document.querySelector('[data-lightbox]'); const image=viewer.querySelector('[data-lightbox-img]'); const text=viewer.querySelector('[data-lightbox-description-overlay]')?.textContent || ''; return image.dataset.lightboxImageId === '302' && text.includes('The Alps illuminated at night, photographed from orbit.') && !text.includes('Frozen lake below snow-covered mountains'); })()");
            captures.push(await capture('public-navigation-dark', 'physical-dark', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await setViewport({width: 390, height: viewportHeight});
            await open('physical-dark');
            captures.push(await capture('public-mobile-portrait', 'physical-dark', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await open('smart-photo');
            captures.push(await capture('public-smart-photo', 'smart-photo', 'shown'));
            assert.ok(String(captures.at(-1).photo) === '401', 'Smart Gallery photo identity remains bound to its description');
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await open('disabled-photo');
            captures.push(await capture('public-disabled-comparison', 'disabled-photo', 'hidden'));
            const disabledHelp = await evaluate(`(() => {
                document.querySelector('[data-lightbox-action=help]').click();
                const description = document.querySelector('[data-lightbox-help-description]:not([hidden])');
                return description?.querySelector('p')?.textContent;
            })()`);
            assert.equal(disabledHelp, 'This description is intentionally hidden.',
                'Help keeps the complete description available even when overlay modes are disabled');
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await open('empty-photo');
            captures.push(await capture('public-empty-description', 'empty-photo', 'hidden'));
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await open('markup-description');
            captures.push(await capture('public-safe-markup-description', 'markup-description', 'shown'));
            const markupSafety = await evaluate(`(() => {
                const text = document.querySelector('[data-lightbox-description-overlay] [data-description-overlay-text]');
                return {text:text?.textContent || '', children:text?.childElementCount ?? -1,
                    injected:!!text?.querySelector('img,script,svg')};
            })()`);
            assert.deepEqual(markupSafety, {
                text: '<img src=x onerror=alert(1)> & description',
                children: 0,
                injected: false,
            }, 'Existing descriptions render as plain text with no interpreted child markup');
            await evaluate("document.querySelector('[data-lightbox-action=close]').click()");
            await waitFor('document.querySelector("[data-lightbox]").hidden');
            await setViewport({width: 1280, height: viewportHeight});
            await open('fullscreen-only-photo');
            await waitFor("document.querySelector('[data-lightbox-help-description-text]').textContent === 'The Alps in manual fullscreen.'");
            captures.push(await capture('public-photo-override-lightbox-off', 'fullscreen-only-photo', 'hidden'));
            await evaluate(`(() => {
                document.querySelector('.lightbox-toolbar [data-lightbox-action=fullscreen]').click();
                document.querySelector('[data-lightbox]').dispatchEvent(new MouseEvent('mousemove'));
            })()`);
            await waitFor("!document.querySelector('[data-lightbox]').classList.contains('is-ui-visible')");
            captures.push(await capture('public-photo-override-fullscreen-idle', 'fullscreen-only-photo', 'shown'));
            await evaluate("document.querySelector('.lightbox-toolbar [data-lightbox-action=zoom-in]').click()");
            await waitFor("document.querySelector('[data-lightbox]').classList.contains('is-zoomed') && !document.querySelector('[data-lightbox]').classList.contains('is-zoom-animating')");
            captures.push(await capture('public-photo-override-fullscreen-zoom', 'fullscreen-only-photo', 'shown'));
            await evaluate("document.querySelector('[data-lightbox-action=slideshow]').click()");
            await waitFor("document.querySelector('[data-lightbox]').classList.contains('is-slideshow')");
            assert.equal(await evaluate("document.querySelector('[data-lightbox-description-overlay]').hidden"), true,
                'Slideshow uses its own explicit OFF even while fullscreen remains active');
            await evaluate("document.querySelector('[data-lightbox-action=slideshow]').click()");
            assert.equal(await evaluate("document.querySelector('[data-lightbox-description-overlay]').hidden"), false,
                'Stopping slideshow restores the fullscreen override for the same photo');
            await evaluate("document.querySelector('[data-lightbox-action=help]').click()");
            assert.equal(await evaluate("document.querySelector('[data-lightbox-description-overlay]').hidden"), true,
                'Opening the complete description avoids a second visible caption');
            await evaluate("document.querySelector('[data-lightbox-action=help]').click()");
            assert.equal(await evaluate("document.querySelector('[data-lightbox-description-overlay]').hidden"), false,
                'Closing Help restores the on-photo caption');
            await evaluate("document.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape'}))");
            await waitFor("!document.querySelector('[data-lightbox]').classList.contains('is-fullscreen')");
            assert.equal(await evaluate("document.querySelector('[data-lightbox-description-overlay]').hidden"), true,
                'Exiting fullscreen restores the independent lightbox override');
            await writeFile(path.join(evidenceDirectory, 'public-screenshots.json'), JSON.stringify({
                candidateSha,
                captures,
            }, null, 2) + '\n');
            await evaluate("document.querySelector('#results').textContent='BROWSER PASS production public lightbox overlay modes, photo identity, Smart Gallery and empty/disabled cases'");
        },
    });
    assert.equal(exitCode, 0, String(result));
    assert.match(result, /^BROWSER PASS /, 'Public fixture reached its completed state');
    console.log('PASS production public description overlay screenshots: ' + evidenceDirectory);
} finally {
    await new Promise(resolve => server.close(resolve));
}
