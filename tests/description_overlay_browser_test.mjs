/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/description_overlay_browser_test.mjs
 * Module Type: Browser Regression Test
 * Purpose: Render the real Admin overlay editor in Chromium and retain candidate PNG evidence.
 * Responsibilities: Capture gallery preview, photo inheritance and narrow layout using the production PHP view and shared renderer.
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
// Purpose: Bound one Admin render and responsive evidence pass.
// Type: integer. Units: milliseconds. Scope: one browser checkpoint.
// Consumers: page readiness and screenshot synchronization.
// Rationale: local view rendering is deterministic; 12 seconds leaves startup and teardown within the central browser-map child budget.
const checkpointDeadlineMs = 12000;
// Purpose: Pace readiness polling while preview fonts and images settle.
// Type: integer. Units: milliseconds. Scope: one checkpoint.
// Consumers: waitFor(). Rationale: 25 ms avoids noisy protocol polling.
const pollIntervalMs = 25;
// Purpose: Use a consistent height for matched desktop and portrait captures.
// Type: integer. Units: CSS pixels. Scope: Admin screenshot comparison.
// Consumers: setViewport(). Rationale: widths alone vary between captures.
const viewportHeight = 900;
if (!executable || executable.startsWith('--')) {
    console.log('SKIP description overlay browser test: supply the path to an installed Chrome/Edge executable.');
    process.exit(0);
}
const fixturePath = path.join(root, 'tests/support/description_overlay_admin_render_fixture.php');
const html = execFileSync(php, [fixturePath], {encoding: 'utf8', windowsHide: true});
const photoNames = new Map([
    ['/fixtures/nasa-frozen-lake.jpg', 'nasa-frozen-lake.jpg'],
    ['/fixtures/nasa-alps-night.jpg', 'nasa-alps-night.jpg'],
]);
const server = createServer(async (request, response) => {
    const url = new URL(request.url || '/', 'http://127.0.0.1');
    if (url.pathname === '/') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
        response.end(html);
        return;
    }
    if (photoNames.has(url.pathname)) {
        const photo = path.join(root, 'tests', 'fixtures', 'description-overlay-photos', photoNames.get(url.pathname));
        response.writeHead(200, {'Content-Type': 'image/jpeg', 'Cache-Control': 'no-store'});
        response.end(await readFile(photo));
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
    const {result, exitCode} = await runHeadlessBrowserFixture(executable, url, 'description-overlay-', {
        viewport: {width: 1280, height: viewportHeight}, timeoutMs: 120000,
        timeoutExpression: 'document.querySelector("[data-description-overlay-editor]")?.outerHTML || ""',
        interact: async ({evaluate, captureScreenshot, setViewport}) => {
            const waitFor = async expression => {
                const deadline = Date.now() + checkpointDeadlineMs;
                while (Date.now() < deadline) {
                    const value = await evaluate(expression);
                    if (value) return value;
                    await new Promise(resolve => setTimeout(resolve, pollIntervalMs));
                }
                throw new Error('Production overlay editor checkpoint expired: ' + expression);
            };
            await evaluate("document.querySelector('[data-description-overlay-editor=photo] [data-description-overlay-preview]').scrollIntoView({block:'center'})");
            await waitFor('Array.from(document.querySelectorAll("[data-description-overlay-preview] img"), image => image.complete && image.naturalWidth > 0).every(Boolean)');
            await evaluate('window.scrollTo(0,0)');
            await waitFor('document.querySelector("[data-description-overlay-editor=gallery] [data-description-overlay-target]")?.hidden === false');
            const captures = [];
            const capture = async (name, width = 1280) => {
                await setViewport({width, height: viewportHeight});
                const state = await evaluate(`(() => ({
                    editors: Array.from(document.querySelectorAll('[data-description-overlay-editor]'), root => {
                        const controls = root.querySelector('.description-overlay-controls').getBoundingClientRect();
                        const preview = root.querySelector('.description-overlay-preview-wrap').getBoundingClientRect();
                        return {
                            owner: root.dataset.descriptionOverlayEditor,
                            sideBySide: controls.top === preview.top && controls.right < preview.left,
                            oneStyleRow: new Set(Array.from(root.querySelectorAll(
                                '.description-overlay-basic :is(input, select)',
                            ), field => field.getBoundingClientRect().bottom)).size === 1,
                            stacked: controls.left === preview.left && controls.bottom < preview.top,
                            fits: root.scrollWidth <= root.clientWidth,
                        };
                    }),
                    previews: Array.from(document.querySelectorAll('[data-description-overlay-preview]'), preview => ({width: preview.clientWidth, height: preview.clientHeight, imageLoaded: preview.querySelector('img')?.naturalWidth > 0, imageSrc: preview.querySelector('img')?.getAttribute('src'), description: preview.dataset.descriptionOverlayDescription})),
                    targets: Array.from(document.querySelectorAll('[data-description-overlay-target]'), target => ({hidden: target.hidden, text: target.textContent, pointerEvents: getComputedStyle(target).pointerEvents})),
                    inherited: document.querySelector('[data-description-overlay-editor="photo"] [data-description-overlay-effective]')?.textContent || document.querySelector('[data-description-overlay-editor="photo"] .description-overlay-effective')?.textContent || '',
                    pageWidth: document.documentElement.scrollWidth, pageHeight: document.documentElement.scrollHeight
                }))()`);
                assert.deepEqual(state.editors.map(editor => editor.owner), ['gallery', 'photo'], 'Both production Admin editors must render');
                assert.ok(state.editors.every(editor => editor.fits), 'Editors keep their controls inside the panel');
                if (width === 390) {
                    assert.ok(state.editors.every(editor => editor.stacked), 'Mobile settings and previews stack at full width');
                } else if (name === 'narrow-side-panel') {
                    assert.ok(state.editors[0].stacked, 'A narrow panel stacks inside a wide browser');
                } else {
                    assert.ok(state.editors.every(editor => editor.sideBySide && editor.oneStyleRow),
                        'Wide editors keep the basic fields in one row beside the preview');
                }
                assert.ok(state.previews.every(preview => preview.width > 0 && preview.height > 0), 'Both live preview stages must have real geometry');
                assert.ok(state.previews.every(preview => preview.imageLoaded), 'Both synthetic photographs must be decoded before capture');
                assert.equal(state.previews[0].description, 'Frozen lake below snow-covered mountains, photographed from the International Space Station.');
                assert.equal(state.previews[1].description, 'The Alps illuminated at night, photographed from orbit.');
                assert.ok(state.targets.every(target => target.pointerEvents === 'none'), 'Preview text must not intercept Admin input');
                if (name === 'gallery-editor-preview') assert.ok(!state.targets[0].hidden, 'Gallery slideshow preview uses enabled gallery value');
                if (name === 'photo-editor-inherited-preview') assert.ok(!state.targets[1].hidden, 'Photo preview uses the effective inherited setting');
                if (name === 'photo-editor-inherited-preview') {
                    assert.ok(state.inherited.includes('Photo') && state.inherited.includes('Gallery'),
                        'Photo editor shows explicit and gallery-inherited effective values');
                }
                if (name === 'empty-description' || name === 'disabled-comparison') {
                    assert.equal(state.targets[1].hidden, true, name + ' photo preview layer must stay absent');
                }
                const bytes = Buffer.from(await captureScreenshot(), 'base64');
                await writeFile(path.join(evidenceDirectory, name + '.png'), bytes);
                captures.push({name, width: state.pageWidth, height: state.pageHeight, viewportWidth: width, viewportHeight});
                return state;
            };
            await capture('gallery-editor-preview');
            await evaluate("document.querySelector('[data-description-overlay-editor=gallery]').style.maxWidth = '540px'");
            await capture('narrow-side-panel');
            await evaluate("document.querySelector('[data-description-overlay-editor=gallery]').style.removeProperty('max-width')");
            const galleryModes = await evaluate(`(() => {
                const root = document.querySelector('[data-description-overlay-editor=gallery]');
                const previewMode = root.querySelector('[data-description-overlay-preview-mode]');
                const target = root.querySelector('[data-description-overlay-target]');
                return Array.from(root.querySelectorAll('.description-overlay-modes [role=switch]'), control => {
                    const mode = control.dataset.descriptionOverlayField;
                    previewMode.value = mode;
                    control.click();
                    const off = target.hidden && new FormData(root.closest('form')).getAll(control.name).at(-1) === '0';
                    const offStatus = root.querySelector('[data-description-overlay-status]').textContent;
                    control.click();
                    const on = !target.hidden && new FormData(root.closest('form')).getAll(control.name).at(-1) === '1';
                    return {mode, off, on, offStatus, switchWidth: control.offsetWidth,
                        otherModesOn: Array.from(root.querySelectorAll('.description-overlay-modes [role=switch]')).every(input => input.checked)};
                });
            })()`);
            assert.deepEqual(galleryModes.map(mode => mode.mode), ['slideshow', 'fullscreen', 'lightbox']);
            assert.ok(galleryModes.every(mode => mode.off && mode.on && mode.otherModesOn
                && mode.offStatus === 'Overlay is off in this mode' && mode.switchWidth === 26),
            'Gallery switches submit independent values and immediately update the selected preview');
            const photoMode = await evaluate(`(() => {
                const root = document.querySelector('[data-description-overlay-editor="photo"]');
                root.querySelector('[data-description-overlay-preview-mode]').value='lightbox';
                root.querySelector('[data-description-overlay-preview-mode]').dispatchEvent(new Event('change',{bubbles:true}));
                return root.querySelector('[data-description-overlay-target]')?.hidden === false;
            })()`);
            assert.equal(photoMode, true, 'Photo editor preview uses currently effective mode config');
            await capture('photo-editor-inherited-preview');
            await capture('narrow-mobile-portrait', 390);
            await evaluate(`(() => {
                const root = document.querySelector('[data-description-overlay-editor="photo"]');
                const field = root.querySelector('[data-description-overlay-field="lightbox"]');
                field.value = '0';
                field.dispatchEvent(new Event('change', {bubbles: true}));
            })()`);
            await capture('disabled-comparison');
            const reset = await evaluate(`(() => {
                const root = document.querySelector('[data-description-overlay-editor=photo]');
                root.querySelector('[data-description-overlay-reset]').click();
                const modeValues = Array.from(root.querySelectorAll('.description-overlay-modes select'), select => select.value);
                return {modeValues, showing: !root.querySelector('[data-description-overlay-target]').hidden};
            })()`);
            assert.deepEqual(reset, {modeValues: ['', '', ''], showing: true},
                'Reset restores independent gallery inheritance and the inherited preview immediately');
            await evaluate(`(() => {
                const form = document.querySelector('[data-description-overlay-editor="photo"]').closest('form');
                const field = form.querySelector('[name="description"]');
                field.value = '';
                field.dispatchEvent(new Event('input', {bubbles: true}));
            })()`);
            await capture('empty-description');
            await writeFile(path.join(evidenceDirectory, 'screenshots.json'), JSON.stringify({
                candidateSha,
                captures,
            }, null, 2) + '\n');
            await evaluate("document.querySelector('#results').textContent = 'BROWSER PASS Admin overlay layout, switches and inheritance'");
        },
    });
    assert.equal(exitCode, 0, String(result));
    assert.match(result, /^BROWSER PASS /, 'Admin fixture reached its completed state');
    console.log('PASS production Admin description overlay screenshots: ' + evidenceDirectory);
} finally {
    await new Promise(resolve => server.close(resolve));
}
