/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/photo_description_editing_browser_test.mjs
 * Module Type: Browser Regression Test
 * Purpose: Exercise production full-photo and viewer description editors in Chromium.
 * Responsibilities: Verify scoped saves, current-photo identity, edit recovery, responsive states and screenshot evidence.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {createServer} from 'node:http';
import {mkdir, readFile, writeFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

import {stage3Expression} from './support/stage3_rendered_contract.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const executable = process.argv[2];
const php = process.argv[3] || process.env.PHP_BINARY || 'php';
const candidateSha = execFileSync('git', ['rev-parse', 'HEAD'], {
    cwd: root,
    encoding: 'utf8',
    windowsHide: true,
}).trim();
// Purpose: Bound each asynchronous product-state checkpoint.
// Type: integer. Units: milliseconds. Scope: one browser checkpoint.
// Consumers: waitFor(). Rationale: production modules and local loopback requests should settle promptly; the wider owner deadline handles real fullscreen transitions.
const checkpointDeadlineMs = 12000;
// Purpose: Pace browser state observations.
// Type: integer. Units: milliseconds. Scope: one readiness checkpoint.
// Consumers: waitFor(). Rationale: a 25ms cadence observes DOM and response commits without noisy CDP polling.
const pollIntervalMs = 25;
// Purpose: Keep desktop captures at a matched height.
// Type: integer. Units: CSS pixels. Scope: standard, viewer and fullscreen screenshot set.
// Consumers: setViewport(). Rationale: captures compare editor states while the requested width matrix varies.
const desktopHeight = 900;
// Purpose: Distinguish the retained Smart Gallery photo's ordinary preview from its fullscreen original.
// Type: string. Units: Same-origin URL path plus query.
// Scope: Photo 401's stable decoded preview and exact authorized FULL source.
// Consumers: The fullscreen editor identity regression below.
// Rationale: A URL change must be observable without introducing a different crop or photo.
const smartPhotoFullPath = '/fixtures/description-overlay-photos/nasa-frozen-lake.jpg?photo=401-full';
const smartPhotoPreviewPath = '/fixtures/description-overlay-photos/nasa-frozen-lake.jpg?photo=401-preview';
// Purpose: Bound one submitted multipart request body.
// Type: integer. Units: bytes. Scope: isolated image-editor endpoint fixture.
// Consumers: request parser. Rationale: editor controls are small and a bounded body prevents unbounded fixture buffering.
const maximumRequestBytes = 262144;

if (!executable || executable.startsWith('--')) {
    console.log('SKIP photo description editing browser test: supply the path to an installed Chrome/Edge executable.');
    process.exit(0);
}

const fixturePath = path.join(root, 'tests/support/photo_description_editing_render_fixture.php');
const html = execFileSync(php, [fixturePath], {
    encoding: 'utf8',
    maxBuffer: 4 * 1024 * 1024,
    windowsHide: true,
});
const fixture = {
    holdNext: false,
    failNext: false,
    omitNextReceipt: false,
    requests: [],
    contextGets: [],
    gets: [],
    pending: new Map(),
    descriptions: new Map([
        [301, 'A frozen lake. <b>literal</b>'],
        [302, 'The Alps at night.'],
        [401, 'Smart Gallery source description.'],
            [402, ''],
    ]),
};
const server = createServer(async (request, response) => {
    const url = new URL(request.url || '/', 'http://127.0.0.1');
    if (request.method === 'GET' && url.pathname !== '/' && !url.pathname.startsWith('/public/assets/') && !url.pathname.startsWith('/fixtures/')) fixture.gets.push(url.pathname + url.search);
    if ((url.pathname === '/' || url.pathname === '/smart-gallery/result') && request.method === 'GET') {
        if (url.pathname === '/smart-gallery/result' && url.searchParams.has('_panel_refresh')) {
            fixture.contextGets.push(url.pathname + '?filter=' + String(url.searchParams.get('filter') || ''));
            response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
            response.end(html.replace(/<a class="image-card" data-image-id="401"[\s\S]*?<\/a>/, ''));
        } else {
            response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
            response.end(html);
        }
        return;
    }
    if (url.pathname === '/__test/control' && request.method === 'POST') {
        const action = url.searchParams.get('action');
        if (action === 'hold-next') fixture.holdNext = true;
        else if (action === 'fail-next') fixture.failNext = true;
        else if (action === 'omit-next-receipt') fixture.omitNextReceipt = true;
        else if (action === 'release') {
            const sequence = Number(url.searchParams.get('sequence'));
            const release = fixture.pending.get(sequence);
            if (release) release();
        }
        response.writeHead(200, {'Content-Type': 'application/json'});
        response.end(JSON.stringify({ok: true, requests: fixture.requests.length, pending: [...fixture.pending.keys()]}));
        return;
    }
    if (url.pathname === '/__test/state' && request.method === 'GET') {
        response.writeHead(200, {'Content-Type': 'application/json'});
        response.end(JSON.stringify({requests: fixture.requests, contextGets: fixture.contextGets, gets: fixture.gets, pending: [...fixture.pending.keys()]}));
        return;
    }
    if ((url.pathname === '/' || url.pathname === '/smart-gallery/result' || url.pathname === '/photo-description') && request.method === 'POST') {
        const chunks = [];
        let receivedBytes = 0;
        for await (const chunk of request) {
            receivedBytes += chunk.length;
            if (receivedBytes > maximumRequestBytes) {
                response.writeHead(413, {'Content-Type': 'application/json'});
                response.end(JSON.stringify({ok: false, error: 'Fixture body exceeded its declared bound.'}));
                return;
            }
            chunks.push(chunk);
        }
        const rawBody = Buffer.concat(chunks);
        const formData = await new Request('http://127.0.0.1' + url.pathname, {
            method: 'POST',
            headers: request.headers,
            body: rawBody,
        }).formData();
        const fields = Object.fromEntries(formData.entries());
        const imageId = Number(fields.id || fields.image_id || 0);
        const description = String(fields.description || '');
        const sequence = fixture.requests.length + 1;
        fixture.requests.push({sequence, path: url.pathname, fields});
        const fail = fixture.failNext;
        fixture.failNext = false;
        if (fixture.omitNextReceipt) {
            fixture.omitNextReceipt = false;
            response.writeHead(200, {'Content-Type': 'application/json'}).end('{}');
            return;
        }
        const currentDescription = fixture.descriptions.get(imageId) || '';
        const staleRevision = String(fields.description_revision || '')
            !== descriptionRevision(imageId, currentDescription);
        const payload = fail
            ? {ok: false, error: 'Fixture refused the save.'}
            : staleRevision
                ? {ok: false, error: 'The image description changed.', error_code: 'description_conflict'}
                : successfulMutation(imageId, description, fields);
        const send = () => {
            fixture.pending.delete(sequence);
            if (!fail && imageId > 0) fixture.descriptions.set(imageId, description);
            response.writeHead(fail ? 409 : 200, {'Content-Type': 'application/json; charset=utf-8'});
            response.end(JSON.stringify(payload));
        };
        if (fixture.holdNext) {
            fixture.holdNext = false;
            fixture.pending.set(sequence, send);
        } else {
            send();
        }
        return;
    }
    if (url.pathname.startsWith('/public/assets/')) {
        const publicRoot = path.join(root, 'public', 'assets');
        const asset = path.resolve(root, '.' + url.pathname);
        if (!asset.startsWith(publicRoot + path.sep)) {
            response.writeHead(404).end();
            return;
        }
        try {
            const contentType = asset.endsWith('.css') ? 'text/css; charset=utf-8'
                : asset.endsWith('.js') ? 'text/javascript; charset=utf-8' : 'application/octet-stream';
            const contents = await readFile(asset);
            response.writeHead(200, {'Content-Type': contentType});
            response.end(contents);
        } catch {
            response.writeHead(404).end();
        }
        return;
    }
    if (url.pathname.startsWith('/fixtures/')) {
        const asset = path.resolve(root, 'tests', 'fixtures', url.pathname.slice('/fixtures/'.length));
        if (!asset.startsWith(path.join(root, 'tests') + path.sep)) {
            response.writeHead(404).end();
            return;
        }
        try {
            const image = await readFile(asset);
            response.writeHead(200, {'Content-Type': 'image/jpeg'});
            response.end(image);
        } catch {
            response.writeHead(404).end();
        }
        return;
    }
    response.writeHead(404).end();
});

/** Build the canonical success response returned by the isolated editor fixture.
 * @param {number} imageId Physical photo identifier submitted by the browser.
 * @param {string} description Submitted source description to acknowledge.
 * @param {Record<string, string>} [fields={}] Parsed form fields used to model matching Smart Gallery context.
 * @return {{ok:boolean,message:string,mutation:{type:string,entity:string,action:string,entity_ids:number[]},panel:null,contexts:Array<Record<string,unknown>>,fallback:Record<string,never>,description_only:boolean,image:{id:number,gallery_id:number,source_description:string,updated_at:string,description_revision:string},reconcile:{description_only:boolean,changed_fields:string[],membership_may_change:boolean,ordering_may_change:boolean,card_refresh_required:boolean}}} Successful mutation envelope with the canonical photo and reconciliation flags.
 */
function successfulMutation(imageId, description, fields = {}) {
    const nextDescription = description;
    const image = {
        id: imageId,
        gallery_id: 77,
        source_description: nextDescription,
        updated_at: '2026-12-12 00:00:00',
        description_revision: descriptionRevision(imageId, nextDescription),
    };
    return {
        ok: true,
        message: 'Photo saved.',
        mutation: {type: 'image.update', entity: 'image', action: 'update', entity_ids: [imageId]},
        panel: null,
        contexts: Number(fields.smart_gallery_id || 0) === 909 ? [{
            type: 'smart_gallery', smart_gallery_id: 909, render_url: '/smart/909', render_mode: 'preserve_view',
            postcondition: {type: 'smart_gallery_presence', smart_gallery_id: 909, present: true, count: 1},
        }] : [],
        fallback: {},
        description_only: true,
        image,
        reconcile: {
            description_only: true,
            changed_fields: ['description'],
            membership_may_change: Number(fields.smart_gallery_id || 0) === 909,
            ordering_may_change: false,
            card_refresh_required: Number(fields.smart_gallery_id || 0) === 909,
        },
    };
}

/** Compute the revision token used by the production source-description contract.
 * @param {number} imageId Stable physical photo identifier.
 * @param {string} description Exact canonical source description.
 * @return {string} SHA-256 revision token bound to the photo identity and description.
 */
function descriptionRevision(imageId, description) {
    return createHash('sha256')
        .update('image-description-v1\0' + imageId + '\0S' + description)
        .digest('hex');
}

await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
try {
    const url = 'http://127.0.0.1:' + server.address().port + '/smart-gallery/result?filter=starred';
    const evidenceDirectory = path.join(root, 'cache', 'test-audit', 'photo-description-editing');
    await mkdir(evidenceDirectory, {recursive: true});
    const captures = [];
    const {result, exitCode} = await runHeadlessBrowserFixture(executable, url, 'photo-description-editing-', {
        viewport: {width: 1280, height: desktopHeight},
        touchEmulation: true,
        timeoutMs: 180000,
        timeoutExpression: 'JSON.stringify({ready:window.__photoDescriptionReady===true,url:location.href,errors:window.__photoDescriptionErrors||[]})',
        interact: async ({evaluate, captureScreenshot, mouse, key, setViewport, touch}) => {
            const waitFor = async (expression, label) => {
                const deadline = Date.now() + checkpointDeadlineMs;
                while (Date.now() < deadline) {
                    const value = await evaluate(expression);
                    if (value) return value;
                    await new Promise(resolve => setTimeout(resolve, pollIntervalMs));
                }
                const observed = await evaluate(`(() => {
                    const viewer=document.querySelector('[data-lightbox]');
                    const dialog=document.querySelector('[data-lightbox-description-dialog]');
                    const point=window.__photoDescriptionTouchPoint;
                    const hit=point ? document.elementFromPoint(point.x,point.y) : null;
                    return JSON.stringify({url:location.href,ready:window.__photoDescriptionReady===true,
                        errors:window.__photoDescriptionErrors||[],result:document.querySelector('#results')?.textContent||'',
                        viewer:viewer?.dataset.currentImageId,displayed:document.querySelector('[data-lightbox-img]')?.dataset.lightboxImageId,
                        phase:viewer?.dataset.phase,viewerHidden:viewer?.hidden,
                        card:document.querySelector('[data-fixture-photo-id="301"]')?.outerHTML.slice(0,500),
                        editButtons:[...document.querySelectorAll('[data-lightbox-description-edit]')].map(button=>({
                            hidden:button.hidden,disabled:button.disabled,rect:button.getBoundingClientRect().toJSON(),
                            parent:button.parentElement?.className,dialog:button.closest('dialog')?.className})),
                        point,hit:hit?.outerHTML.slice(0,240),hitDialog:hit?.closest('dialog')?.className,
                        dialog:{open:dialog?.open,hidden:dialog?.hidden,className:dialog?.className,
                            rect:dialog?.getBoundingClientRect().toJSON(),pointerEvents:dialog?getComputedStyle(dialog).pointerEvents:null,
                            zIndex:dialog?getComputedStyle(dialog).zIndex:null},
                        helpDialogs:[...document.querySelectorAll('dialog.lightbox-help-panel')].map(item=>({open:item.open,hidden:item.hidden,rect:item.getBoundingClientRect().toJSON()}))});
                })()`);
                throw new Error('Photo description browser state expired: ' + label + '; observed=' + String(observed || 'unavailable'));
            };
            const nativeClick = async selector => {
                const bounds = await waitFor(`(() => {
                    const element = document.querySelector(${JSON.stringify(selector)});
                    if (!(element instanceof HTMLElement) || element.hidden || element.matches(':disabled')) return null;
                    element.scrollIntoView({block:'center', inline:'center'});
                    const rect = element.getBoundingClientRect();
                    return rect.width > 0 && rect.height > 0
                        ? {x:rect.left + rect.width / 2, y:rect.top + rect.height / 2, width:rect.width, height:rect.height}
                        : null;
                })()`, 'visible control ' + selector);
                assert.ok(bounds && bounds.width > 0 && bounds.height > 0, 'Visible control exists: ' + selector);
                await mouse('mouseMoved', bounds.x, bounds.y, 0);
                await mouse('mousePressed', bounds.x, bounds.y, 1, 1);
                await mouse('mouseReleased', bounds.x, bounds.y, 0, 1);
            };
            const testControl = async action => evaluate(`fetch('/__test/control?action=${action}', {method:'POST'}).then(response => response.json())`);
            const readServer = async () => evaluate("fetch('/__test/state').then(response => response.json())");
            const capture = async (name, fullPage = false) => {
                const bytes = Buffer.from(await captureScreenshot({fullPage}), 'base64');
                await writeFile(path.join(evidenceDirectory, name + '.png'), bytes);
                captures.push(name + '.png');
            };
            await waitFor('window.__photoDescriptionReady === true', 'production modules loaded');
            await waitFor('document.querySelectorAll("[data-lightbox-image]").length === 4', 'production photo cards rendered');
            await waitFor('document.querySelector("[data-admin-image-editor-form]")?.elements.namedItem("id")?.value === "301"', 'production full editor rendered');
            const fullEditorAction = await evaluate(`(() => {
                const form = document.querySelector('[data-admin-image-editor-form]');
                const actions = form.querySelectorAll('button[type="submit"], input[type="submit"]');
                const nearDescription = form.querySelector('[data-admin-image-editor-save-near-description]');
                const atEnd = form.querySelector('[data-admin-image-editor-save-at-end]');
                const gallerySaveReference = document.querySelector(
                    '[data-shared-gallery-save-reference] .admin-gallery-top-save');
                const computed = button => {
                    const style = getComputedStyle(button);
                    return [style.backgroundColor, style.borderTopColor, style.borderRadius,
                        style.color, style.fontSize, style.fontWeight, style.padding,
                        style.minHeight, style.boxShadow];
                };
                return {count: actions.length,
                    nearIsSubmit: actions[0] === nearDescription,
                    endIsSubmit: actions[1] === atEnd,
                    icon: nearDescription?.querySelector('svg path')?.getAttribute('d'),
                    endIcon: atEnd?.querySelector('svg path')?.getAttribute('d'),
                    referenceIcon: gallerySaveReference?.querySelector('svg path')?.getAttribute('d'),
                    title: nearDescription?.title, endTitle: atEnd?.title,
                    labels: [nearDescription, atEnd].map(button =>
                        button?.querySelector('span')?.textContent.trim()),
                    ariaLabel: nearDescription?.getAttribute('aria-label'),
                    endAriaLabel: atEnd?.getAttribute('aria-label'),
                    sharedButtons: [nearDescription, atEnd].map(button =>
                        button?.matches('.ui-button')),
                    styles: [nearDescription, atEnd].map(computed),
                    referenceStyle: computed(gallerySaveReference)};
            })()`);
            assert.equal(fullEditorAction.count, 2, 'The photo editor retains both original Save placements');
            assert.equal(fullEditorAction.nearIsSubmit, true, 'Save beside Description submits the whole form');
            assert.equal(fullEditorAction.endIsSubmit, true, 'Save at the form end submits the same whole form');
            assert.equal(fullEditorAction.title, 'Save image');
            assert.equal(fullEditorAction.endTitle, fullEditorAction.title);
            assert.equal(fullEditorAction.endAriaLabel, fullEditorAction.ariaLabel);
            assert.ok(fullEditorAction.icon, 'The photo editor save action contains an SVG path');
            assert.equal(fullEditorAction.endIcon, fullEditorAction.icon,
                'Both Admin Save actions use the same diskette icon');
            assert.equal(fullEditorAction.referenceIcon, fullEditorAction.icon,
                'Admin photo Save reuses the established gallery Save icon');
            assert.deepEqual(fullEditorAction.labels, ['Save', 'Save']);
            assert.deepEqual(fullEditorAction.sharedButtons, [true, true],
                'Both Admin Save actions reuse the shared button component');
            assert.deepEqual(fullEditorAction.styles[1], fullEditorAction.styles[0],
                'Both Admin Save placements have the same computed component styling');
            assert.deepEqual(
                fullEditorAction.styles[0].filter((_, index) => index !== 7),
                fullEditorAction.referenceStyle.filter((_, index) => index !== 7),
                'Photo Save visual styling matches the existing gallery Save component');
            assert.deepEqual(fullEditorAction.styles.map(style => style[7]), ['44px', '44px'],
                'Both photo Save actions retain the shared touch-target size');
            await capture('standalone-photo-editor', false);

            const currentUrl = await evaluate('location.href');
            const formBefore = await evaluate(`(() => {
                const form = document.querySelector('[data-admin-image-editor-form]');
                return {title:form.elements.namedItem('title').value,description:form.elements.namedItem('description').value,
                    tags:form.elements.namedItem('tags').value,sortOrder:form.elements.namedItem('sort_order').value,
                    form:form.outerHTML.length};
            })()`);
            assert.equal(formBefore.title, 'Frozen lake');
            const firstFullDescription = 'Ice over the lake — 東京\nsecond line <b>literal</b>';
            await evaluate(`(() => {
                const form = document.querySelector('[data-admin-image-editor-form]');
                form.elements.namedItem('description').value = ${JSON.stringify(firstFullDescription)};
                form.elements.namedItem('description').dispatchEvent(new Event('input',{bubbles:true}));
            })()`);
            const pendingControl = await testControl('hold-next');
            assert.equal(pendingControl.ok, true);
            await nativeClick('[data-admin-image-editor-save-at-end]');
            const initialScroll = await evaluate('window.scrollY');
            await waitFor('document.querySelector("[data-admin-image-editor-save-near-description]")?.disabled === true', 'full-editor save enters pending state');
            const heldState = await waitFor("fetch('/__test/state').then(response => response.json()).then(state => state.pending.length === 1)", 'full-editor request held by local transport');
            assert.equal(heldState, true);
            const fullFormRequest = await readServer();
            const fullFormEntry = fullFormRequest.requests[0];
            assert.equal(fullFormEntry.path, '/smart-gallery/result');
            assert.equal(fullFormEntry.fields.id, '301');
            const submittedFirstDescription = firstFullDescription.replace(/\n/g, '\r\n');
            assert.equal(fullFormEntry.fields.description, submittedFirstDescription);
            assert.equal(fullFormEntry.fields.title, formBefore.title, 'Description Save submits the complete form title');
            assert.equal(fullFormEntry.fields.tags, formBefore.tags, 'Description Save submits the complete form tags');
            assert.equal(fullFormEntry.fields.sort_order, formBefore.sortOrder, 'Description Save submits the complete form sort order');
            assert.equal(fullFormEntry.fields.ajax, '1');
            assert.equal(fullFormEntry.fields.panel, undefined, 'Standalone editor keeps the direct route contract');
            assert.equal(await evaluate('document.querySelector("[data-admin-image-editor-form]").elements.namedItem("title").value'), formBefore.title);
            assert.equal(await evaluate('document.querySelector("[data-admin-image-editor-form]").elements.namedItem("description").value'), firstFullDescription);
            await testControl('release&sequence=1');
            await waitFor('document.querySelector("[data-admin-image-editor-save-near-description]")?.disabled === false', 'full-editor save completed');
            await waitFor('document.querySelector("[data-admin-image-editor-save-status]")?.textContent.includes("Photo saved")', 'full-editor confirmation shown');
            assert.equal(await evaluate('location.href'), currentUrl, 'Full-editor save keeps the direct editor URL');
            assert.equal(await evaluate('document.querySelector("[data-admin-image-editor-form]")?.isConnected'), true, 'Full editor remains mounted after save');
            assert.equal(await evaluate('window.scrollY'), initialScroll, 'Full-editor save keeps scroll position');
            const savedFormRequest = await readServer();
            assert.equal(savedFormRequest.requests.length, 1, 'Rapid clicks cannot duplicate an in-flight full-editor save');
            assert.equal(savedFormRequest.contextGets.length, 0, 'Ordinary full-editor save makes no gallery refresh request');

            const secondFullDescription = 'A frozen lake — edited twice.';
            await evaluate(`(() => {
                const field=document.querySelector('[data-admin-image-editor-form] textarea[name="description"]');
                field.value=${JSON.stringify(secondFullDescription)};
                field.dispatchEvent(new Event('input',{bubbles:true}));
            })()`);
            await nativeClick('[data-admin-image-editor-save-near-description]');
            await waitFor('document.querySelector("[data-admin-image-editor-save-status]")?.textContent.includes("Photo saved")', 'second full-editor save completed');
            const secondFullState = await readServer();
            assert.equal(secondFullState.requests.length, 2, 'The same full-form save action handles the next edit');
            assert.equal(secondFullState.requests[1].fields.id, '301');
            assert.equal(secondFullState.requests[1].fields.description, secondFullDescription);
            assert.equal(secondFullState.requests[1].fields.title, formBefore.title);
            assert.equal(secondFullState.requests[1].fields.tags, formBefore.tags);
            assert.equal(secondFullState.requests[1].fields.sort_order, formBefore.sortOrder);
            assert.equal(secondFullState.requests[1].fields.description_revision,
                descriptionRevision(301, submittedFirstDescription),
                'The same open editor advances its revision after a confirmed save');

            await evaluate(`document.querySelector('[data-fixture-photo-id="301"]').scrollIntoView({block:"center"})`);
            await nativeClick('[data-fixture-photo-id="301"]');
            await waitFor('(() => { const viewer=document.querySelector("[data-lightbox]"); const image=viewer?.querySelector("[data-lightbox-img]"); return viewer && !viewer.hidden && image?.dataset.lightboxImageId === "301" && image.complete && image.naturalWidth > 0; })()', 'physical photo viewer opened');
            await waitFor('(() => { const button=document.querySelector(".lightbox-toolbar [data-lightbox-description-edit]"); return button && !button.hidden && !button.disabled && button.getBoundingClientRect().width > 0; })()', 'physical photo description action committed');
            await nativeClick('.lightbox-toolbar [data-lightbox-description-edit]');
            if (!(await evaluate('document.querySelector("[data-lightbox-description-dialog]")?.open === true'))) {
                await evaluate('document.querySelector("[data-lightbox-description-edit]:not([hidden])")?.click()');
            }
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === true', 'viewer description dialog opened');
            assert.ok(await evaluate(`(() => {
                const dialog = document.querySelector('[data-lightbox-description-dialog]');
                const roles = node => {
                    const css = getComputedStyle(node);
                    return [css.color, css.backgroundColor, css.borderColor, css.borderRadius,
                        css.fontFamily, css.getPropertyValue('--ui-control-height')];
                };
                const nodes = [dialog, dialog.querySelector('textarea'), dialog.querySelector('button')];
                const before = JSON.stringify(nodes.map(roles));
                const appearance = document.createElement('style');
                appearance.textContent = ':root{--ink:#084827;--panel:#09d34a;--field:#b7ffd1;--radius:29px;'
                    + '--font-family:monospace;--theme-component-radius:0px;--ui-control-height:32px}'
                    + 'body{font-family:var(--font-family)}';
                document.head.append(appearance);
                const publicPalette = getComputedStyle(document.body).getPropertyValue('--panel').trim();
                const after = JSON.stringify(nodes.map(roles));
                appearance.remove();
                return publicPalette === '#09d34a' && before === after;
            })()`), 'the anchored Admin dialog ignores public palette and component presets');
            assert.deepEqual(await evaluate(stage3Expression('[data-lightbox-description-dialog]', {
                family: 'dialog', modal: true, anchored: true, adminScope: true,
            })), [], 'viewer description dialog');
            assert.equal(await evaluate(`getComputedStyle(
                document.querySelector('[data-lightbox-description-dialog]'), '::backdrop'
            ).backgroundColor`), 'rgba(0, 0, 0, 0)', 'anchored editor preserves the visible photo');
            await waitFor('document.querySelector("[data-lightbox-description-field]")?.value === "A frozen lake — edited twice."', 'viewer uses authoritative full-editor value');
            const dialogShape = await evaluate(`(() => {
                const dialog=document.querySelector('[data-lightbox-description-dialog]');
                const panelRect=dialog.getBoundingClientRect();
                const triggerRect=document.querySelector('.lightbox-toolbar [data-lightbox-description-edit]').getBoundingClientRect();
                const verticalGap=Math.max(panelRect.top-triggerRect.bottom, triggerRect.top-panelRect.bottom);
                const controlStyle=button => {
                    const style=getComputedStyle(button);
                    return [style.backgroundColor, style.borderTopColor, style.borderRadius, style.color, style.fontSize];
                };
                const viewControls=Array.from(dialog.querySelectorAll('button'));
                const actions = viewControls.map(button => {
                    const reference = document.createElement('button');
                    reference.type = button.type;
                    reference.className = button.hasAttribute('data-lightbox-description-cancel')
                        ? 'ui-button ui-button--secondary' : 'ui-button';
                    button.after(reference);
                    const match = JSON.stringify(controlStyle(button)) === JSON.stringify(controlStyle(reference));
                    reference.remove();
                    return {
                        canonical: [...button.classList].filter(token => token.startsWith('ui-button')).sort().join(' ')
                            === reference.className,
                        match,
                    };
                });
                return {controls:Array.from(dialog.querySelectorAll('input,textarea,select,button'), element => element.getAttribute('data-lightbox-description-save') !== null ? 'save' : element.getAttribute('data-lightbox-description-cancel') !== null ? 'cancel' : element.matches('textarea') ? 'description' : element.tagName.toLowerCase()),
                    iconActions:viewControls.map(button => ({icon: !!button.querySelector('svg'), title: button.title})),
                    sharedPanel:dialog.matches('.lightbox-help-panel'),
                    actions,
                    field:dialog.querySelector('textarea').matches('.ui-field__control'),
                    saveIcon:dialog.querySelector('[data-lightbox-description-save] svg path')?.getAttribute('d'),
                    anchored:panelRect.left < triggerRect.right && panelRect.right > triggerRect.left
                        && verticalGap >= 0 && verticalGap <= triggerRect.height,
                    insideViewer:document.querySelector('[data-lightbox]').contains(dialog),
                    photo:document.querySelector('[data-lightbox-img]').dataset.lightboxImageId};
            })()`);
            assert.deepEqual(dialogShape.controls.sort(), ['cancel', 'description', 'save']);
            assert.ok(dialogShape.iconActions.every(({icon, title}) => icon && title),
                'Both editor actions keep the shared icon treatment and a localized tooltip');
            assert.equal(dialogShape.sharedPanel, true, 'The editor uses the shared viewer panel');
            assert.equal(dialogShape.field, true, 'Editor uses the canonical textarea control');
            assert.ok(dialogShape.actions.every(action => action.canonical && action.match),
                'Editor action appearance matches canonical buttons in the viewer Theme');
            assert.equal(dialogShape.saveIcon, fullEditorAction.icon, 'Viewer and Admin use the same Save symbol');
            assert.equal(dialogShape.anchored, true, 'The editor sits beside its toolbar control');
            assert.equal(dialogShape.insideViewer, true, 'The editor belongs to the viewer DOM');
            assert.equal(dialogShape.photo, '301');
            await capture('lightbox-description-editor', false);

            await key('keyDown', 'ArrowRight');
            await key('keyUp', 'ArrowRight');
            assert.equal(await evaluate('document.querySelector("[data-lightbox-img]")?.dataset.lightboxImageId'), '301',
                'Viewer navigation shortcuts do not move away while editing text');

            await key('keyDown', 'Escape');
            await key('keyUp', 'Escape');
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === false', 'Escape closes only the description dialog');
            assert.equal(await evaluate('document.querySelector("[data-lightbox]")?.hidden'), false, 'Escape leaves the lightbox open');
            await nativeClick('.lightbox-toolbar [data-lightbox-description-edit]');
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === true', 'description editor reopened');
            await evaluate(`(() => {
                const field=document.querySelector('[data-lightbox-description-field]');
                field.value='One-line draft from the viewer';
                field.dispatchEvent(new Event('input',{bubbles:true}));
            })()`);
            await testControl('fail-next');
            await nativeClick('[data-lightbox-description-save]');
            await waitFor('document.querySelector("[data-lightbox-description-status]")?.dataset.uiState === "error"', 'viewer reports a definite save rejection');
            assert.deepEqual(await evaluate(stage3Expression('[data-lightbox-description-status]', {
                family: 'feedback', state: 'error', hidden: false,
            })), [], 'viewer failed-save feedback');
            assert.equal(await evaluate('document.querySelector("[data-lightbox-description-dialog]")?.open'), true, 'Failed save preserves the open editor');
            assert.equal(await evaluate('document.querySelector("[data-lightbox-description-field]")?.value'), 'One-line draft from the viewer', 'Failed save preserves the typed description');
            assert.equal(await evaluate('!!document.querySelector("[data-lightbox-description-save] svg")'), true,
                'Save retains its icon after an unsuccessful request');
            await testControl('omit-next-receipt');
            await nativeClick('[data-lightbox-description-save]');
            await waitFor('document.querySelector("[data-lightbox-description-status]")?.dataset.uiState === "uncertain"',
                'viewer reports missing save confirmation');
            assert.deepEqual(await evaluate(stage3Expression('[data-lightbox-description-status]', {
                family: 'feedback', state: 'uncertain', hidden: false,
            })), [], 'viewer uncertain-save feedback');
            assert.equal(await evaluate('document.querySelector("[data-lightbox-description-field]")?.value'),
                'One-line draft from the viewer', 'Missing confirmation preserves the draft');
            await nativeClick('[data-lightbox-description-save]');
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === false', 'viewer save succeeded and closed its editor');
            assert.deepEqual(await evaluate(stage3Expression('[data-lightbox-description-receipt]', {
                family: 'feedback', state: 'saved',
            })), [], 'viewer announces confirmed save');
            const quickEditRequests = await readServer();
            const failedQuickRequest = quickEditRequests.requests[2];
            const successfulQuickRequest = quickEditRequests.requests[3];
            assert.equal(failedQuickRequest.path, '/photo-description');
            assert.equal(successfulQuickRequest.path, '/photo-description');
            for (const savedRequest of [failedQuickRequest, successfulQuickRequest]) {
                assert.equal(savedRequest.fields.image_id, '301', 'Viewer mutation uses its captured physical photo identity');
                assert.equal(savedRequest.fields.source_gallery_id, '77', 'Viewer mutation includes the physical source identity');
                assert.equal(savedRequest.fields.description, 'One-line draft from the viewer');
                assert.equal(savedRequest.fields.csrf_token, 'fixture-csrf-token');
                assert.equal(savedRequest.fields.title, undefined, 'Quick editor does not submit a stale full-form title');
                assert.equal(savedRequest.fields.visibility, undefined, 'Quick editor changes only Description');
            }
            const afterSave = await evaluate(`(() => {
                const viewer=document.querySelector('[data-lightbox]');
                const image=viewer.querySelector('[data-lightbox-img]');
                const overlay=viewer.querySelector('[data-lightbox-description-overlay]');
                const card=document.querySelector('[data-fixture-photo-id="301"]');
                return {photo:image.dataset.lightboxImageId,source:image.currentSrc,cardDescription:card.dataset.description,
                    overlayText:overlay.querySelector('[data-description-overlay-text]')?.textContent || overlay.textContent,
                    injected:!!overlay.querySelector('img,script,svg'),url:location.href,viewerHidden:viewer.hidden,
                    formTitle:document.querySelector('[data-admin-image-editor-form]').elements.namedItem('title').value};
            })()`);
            assert.equal(afterSave.photo, '301');
            assert.equal(afterSave.cardDescription, 'One-line draft from the viewer');
            assert.equal(afterSave.overlayText, 'One-line draft from the viewer');
            assert.equal(afterSave.injected, false, 'Viewer descriptions remain plain text');
            assert.equal(new URL(afterSave.url).pathname, '/photo/301', 'Description Save keeps the current physical photo route');
            assert.equal(afterSave.viewerHidden, false);
            assert.equal(afterSave.formTitle, formBefore.title);
            await nativeClick('.lightbox-toolbar [data-lightbox-action="zoom-in"]');
            await waitFor('document.querySelector("[data-lightbox]")?.classList.contains("is-zoomed") === true', 'viewer zoom state set before post-save screenshot');
            await capture('description-overlay-after-save', false);

            await nativeClick('.lightbox-nav[data-lightbox-action="next"]');
            await waitFor('document.querySelector("[data-lightbox-img]")?.dataset.lightboxImageId === "302"', 'next physical photo identity committed');
            await nativeClick('.lightbox-toolbar [data-lightbox-description-edit]');
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === true', 'second photo editor opened');
            await evaluate(`(() => {
                const field=document.querySelector('[data-lightbox-description-field]');
                field.value='Updated by the captured photo editor';
                field.dispatchEvent(new Event('input',{bubbles:true}));
            })()`);
            await testControl('hold-next');
            await nativeClick('[data-lightbox-description-save]');
            const delayedState = await waitFor("fetch('/__test/state').then(response => response.json()).then(state => state.pending.length === 1)", 'second photo mutation intentionally delayed');
            assert.equal(delayedState, true);
            assert.deepEqual(await evaluate(stage3Expression('[data-lightbox-description-status]', {
                family: 'feedback', state: 'saving', hidden: false,
            })), [], 'viewer save remains pending during acknowledgement');
            const delayedSnapshot = await readServer();
            const delayedRequest = delayedSnapshot.requests.at(-1);
            assert.equal(delayedRequest.fields.image_id, '302');
            await key('keyDown', 'Escape');
            await key('keyUp', 'Escape');
            const dialogClosed = await evaluate('document.querySelector("[data-lightbox-description-dialog]")?.open === false');
            assert.equal(dialogClosed, false, 'Pending write keeps the owned editor open until acknowledgement');
            assert.equal(await evaluate('document.querySelector("[data-lightbox-img]")?.dataset.lightboxImageId'), '302',
                'Escape cannot move to another photo during the pending write');
            await testControl('release&sequence=' + delayedRequest.sequence);
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === false', 'delayed save settles before navigation');
            await nativeClick('.lightbox-nav[data-lightbox-action="next"]');
            await waitFor('document.querySelector("[data-lightbox-img]")?.dataset.lightboxImageId === "401"', 'Smart Gallery photo identity committed');
            const smartPreviewUrl = await evaluate(`(() => {
                const image=document.querySelector('[data-lightbox-img]');
                const source=new URL(image.currentSrc || image.src, location.href);
                return source.pathname + source.search;
            })()`);
            assert.equal(smartPreviewUrl, smartPhotoPreviewPath,
                'Ordinary browsing presents photo 401 from its distinct preview URL.');
            await waitFor('document.querySelector("[data-lightbox-description-overlay]")?.textContent.includes("Smart Gallery source description.") === true', 'Smart description overlay rendered for the selected photo');
            const delayedStateAfter = await evaluate(`(() => ({
                photo:document.querySelector('[data-lightbox-img]').dataset.lightboxImageId,
                overlay:document.querySelector('[data-lightbox-description-overlay]').textContent,
                smartCard:document.querySelector('[data-fixture-photo-id="401"]').dataset.description,
                physicalCard:document.querySelector('[data-fixture-photo-id="302"]').dataset.description
            }))()`);
            assert.equal(delayedStateAfter.photo, '401');
            assert.equal(delayedStateAfter.overlay, 'Smart Gallery source description.');
            assert.equal(delayedStateAfter.smartCard, 'Smart Gallery source description.');
            assert.equal(delayedStateAfter.physicalCard, 'Updated by the captured photo editor');

            await nativeClick('.lightbox-toolbar [data-lightbox-description-edit]');
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === true', 'Smart Gallery source photo editor opened');
            await evaluate(`(() => { const field=document.querySelector('[data-lightbox-description-field]'); field.value='Smart caption — Αθήνα'; field.dispatchEvent(new Event('input',{bubbles:true})); })()`);
            await nativeClick('[data-lightbox-description-save]');
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === false', 'Smart Gallery photo description saved');
            const smartRequest = (await readServer()).requests.at(-1);
            assert.equal(smartRequest.fields.image_id, '401', 'Smart Gallery save targets the physical image ID');
            assert.equal(smartRequest.fields.source_gallery_id, '77', 'Smart Gallery save retains the physical source gallery ID');
            assert.equal(smartRequest.fields.description, 'Smart caption — Αθήνα');
            assert.equal(smartRequest.fields.smart_gallery_id, '909', 'Smart context uses the virtual ID, distinct from physical source gallery 77');
            const smartReconciliation = await waitFor(`fetch('/__test/state').then(response => response.json()).then(state => state.contextGets.length === 1)`, 'Smart Gallery refresh request observed');
            assert.equal(smartReconciliation, true);
            const smartRefreshState = await readServer();
            assert.deepEqual(smartRefreshState.contextGets, ['/smart-gallery/result?filter=starred'], 'Smart refresh uses the captured listing URL, including its active filter');
            assert.equal(await evaluate('document.querySelector("[data-lightbox-img]")?.dataset.lightboxImageId'), '401', 'Membership ejection keeps the currently displayed Smart photo');
            assert.equal(await evaluate('document.querySelector("[data-lightbox]")?.hidden'), false, 'Membership ejection does not close the active viewer');
            assert.equal(await evaluate(`document.querySelector('[data-smart-gallery-results][data-smart-gallery-id="909"] [data-image-id="401"]')`), null, 'The changed Smart result is ejected from only its virtual result grid');
            assert.equal(await evaluate('document.querySelector("[data-lightbox-description-overlay]")?.textContent'), 'Smart caption — Αθήνα');

            await setViewport({width: 2560, height: desktopHeight});
            const ultrawide = await evaluate(`(() => {
                const dialog=document.querySelector('[data-lightbox-description-dialog]');
                const viewer=document.querySelector('[data-lightbox]');
                return {viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,
                    viewerWidth:viewer.getBoundingClientRect().width,dialogWidth:dialog.getBoundingClientRect().width};
            })()`);
            assert.equal(ultrawide.viewport, 2560);
            assert.ok(ultrawide.documentWidth <= ultrawide.viewport, 'Ultrawide view has no horizontal page overflow');

            await setViewport({width: 390, height: 844});
            const mobile = await evaluate(`(() => ({viewport:innerWidth,documentWidth:document.documentElement.scrollWidth,
                viewer:document.querySelector('[data-lightbox]').getBoundingClientRect().width,
                action:document.querySelector('.lightbox-toolbar [data-lightbox-description-edit]')?.getBoundingClientRect().width || 0}))()`);
            assert.equal(mobile.viewport, 390);
            assert.ok(mobile.documentWidth <= mobile.viewport, 'Mobile viewer has no horizontal page overflow');
            assert.ok(mobile.action > 0, 'Description edit control remains visible at mobile width');
            const mobileAction = await evaluate(`(() => { const element=document.querySelector('.lightbox-toolbar [data-lightbox-description-edit]'); const rect=element.getBoundingClientRect(); return {x:rect.left+rect.width/2,y:rect.top+rect.height/2}; })()`);
            await evaluate(`window.__photoDescriptionTouchPoint=${JSON.stringify(mobileAction)}`);
            await evaluate('window.__nativeTouchObserved=0; document.addEventListener("touchstart", () => window.__nativeTouchObserved++, {once:true, capture:true});');
            await touch('touchStart', mobileAction.x, mobileAction.y);
            await touch('touchEnd', mobileAction.x, mobileAction.y);
            const nativeTouchObserved = await evaluate('window.__nativeTouchObserved');
            assert.equal(nativeTouchObserved, 1, 'CDP touch input reaches the mobile page');
            if (!(await evaluate('document.querySelector("[data-lightbox-description-dialog]")?.open === true'))) {
                await nativeClick('.lightbox-toolbar [data-lightbox-description-edit]');
            }
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === true', 'mobile description editor opened');
            const mobileDialog = await evaluate(`(() => { const rect=document.querySelector('[data-lightbox-description-dialog]').getBoundingClientRect(); return {width:rect.width,viewport:innerWidth,documentWidth:document.documentElement.scrollWidth}; })()`);
            assert.ok(mobileDialog.width <= mobileDialog.viewport, 'Mobile editor fits the available width');
            assert.ok(mobileDialog.documentWidth <= mobileDialog.viewport, 'Mobile editor does not overflow the page');
            await setViewport({width: 844, height: 390, orientation:{type:'landscapePrimary',angle:90}});
            await waitFor(`(() => {
                const dialog=document.querySelector('[data-lightbox-description-dialog]');
                const rect=dialog?.getBoundingClientRect();
                return dialog?.open && rect.top >= 0 && rect.left >= 0
                    && rect.bottom <= innerHeight && rect.right <= innerWidth;
            })()`, 'Landscape preserves the active mobile editor and keeps it in the viewport');
            await capture('mobile-description-editor', false);
            await key('keyDown', 'Escape');
            await key('keyUp', 'Escape');
            await waitFor('document.querySelector("[data-lightbox-description-dialog]")?.open === false', 'mobile Escape closes only its editor');

            await setViewport({width: 1280, height: desktopHeight});
            const retainedPhotoBeforeFullscreen = await evaluate(`(() => {
                const viewer=document.querySelector('[data-lightbox]');
                const image=viewer.querySelector('[data-lightbox-img]');
                return {viewer:viewer.dataset.currentImageId,displayed:image?.dataset.lightboxImageId};
            })()`);
            assert.equal(retainedPhotoBeforeFullscreen.viewer, '401',
                'The viewer still owns the Smart Gallery photo after its result card is ejected.');
            assert.equal(retainedPhotoBeforeFullscreen.displayed, '401',
                'The displayed identity stays with the retained Smart Gallery photo.');
            await evaluate(`(() => {
                const viewer=document.querySelector('[data-lightbox]');
                const image=viewer.querySelector('[data-lightbox-img]');
                window.__fullscreenObservedImageIds=[image?.dataset.lightboxImageId || ''];
                window.__fullscreenImageObserver=new MutationObserver(() => {
                    const current=viewer.querySelector('[data-lightbox-img]')?.dataset.lightboxImageId || '';
                    const ids=window.__fullscreenObservedImageIds;
                    if (current && ids.at(-1) !== current) ids.push(current);
                });
                window.__fullscreenImageObserver.observe(viewer, {childList:true,subtree:true,
                    attributes:true,attributeFilter:['data-lightbox-image-id']});
            })()`);
            if (await evaluate('document.querySelector("[data-lightbox]")?.classList.contains("is-fullscreen") === false')) {
                await nativeClick('.lightbox-toolbar [data-lightbox-action="fullscreen"]');
            }
            await waitFor('document.fullscreenElement instanceof Element', 'native fullscreen acquired');
            await evaluate('document.querySelector(".lightbox-hud[data-lightbox-description-edit]")?.click()');
            await waitFor(`(() => {
                const dialog=document.querySelector('[data-lightbox-description-dialog]');
                const image=document.querySelector('[data-lightbox-img]');
                if (!dialog?.open || !image?.complete || !image.naturalWidth) return false;
                const source=new URL(window.__photoDescriptionImageSource(image), location.href);
                return source.pathname + source.search === ${JSON.stringify(smartPhotoFullPath)};
            })()`, 'fullscreen editor remains on photo 401 and installs its exact FULL source');
            const fullscreenState = await evaluate(`(() => ({native:!!document.fullscreenElement,
                inside:document.fullscreenElement?.contains(document.querySelector('[data-lightbox-description-dialog]')),
                photo:document.querySelector('[data-lightbox-img]').dataset.lightboxImageId,
                viewerPhoto:document.querySelector('[data-lightbox]').dataset.currentImageId,
                editDescription:document.querySelector('[data-lightbox-description-field]').value,
                imageSource:new URL(window.__photoDescriptionImageSource(document.querySelector('[data-lightbox-img]')), location.href).href,
                dialogWidth:document.querySelector('[data-lightbox-description-dialog]').getBoundingClientRect().width,
                viewport:innerWidth}))()`);
            assert.equal(fullscreenState.native, true, 'Capture uses native browser fullscreen');
            assert.equal(fullscreenState.inside, true, 'Editor is inside the fullscreen DOM owner');
            assert.equal(fullscreenState.photo, '401', 'The fullscreen image remains the retained Smart Gallery photo.');
            assert.equal(fullscreenState.viewerPhoto, '401', 'Viewer metadata remains bound to physical photo 401.');
            assert.equal(fullscreenState.editDescription, 'Smart caption — Αθήνα',
                'The fullscreen editor keeps the retained photo 401 description.');
            assert.equal(new URL(fullscreenState.imageSource).pathname + new URL(fullscreenState.imageSource).search,
                smartPhotoFullPath, 'Fullscreen uses photo 401’s exact FULL source URL.');
            assert.notEqual(smartPhotoPreviewPath, smartPhotoFullPath,
                'The fixture keeps the ordinary preview and authorized FULL URLs distinguishable.');
            assert.ok(fullscreenState.dialogWidth > 0 && fullscreenState.dialogWidth <= fullscreenState.viewport);
            const fullscreenHudGeometry = await evaluate(`(() => {
                const pencil=document.querySelector('.lightbox-hud[data-lightbox-description-edit]');
                const zoom=document.querySelector('.lightbox-zoom-controls-hud');
                const a=pencil.getBoundingClientRect(), b=zoom.getBoundingClientRect();
                return {pencil:{left:a.left,right:a.right,top:a.top,bottom:a.bottom},
                    zoom:{left:b.left,right:b.right,top:b.top,bottom:b.bottom}};
            })()`);
            assert.ok(fullscreenHudGeometry.pencil.right <= fullscreenHudGeometry.zoom.left
                || fullscreenHudGeometry.zoom.right <= fullscreenHudGeometry.pencil.left
                || fullscreenHudGeometry.pencil.bottom <= fullscreenHudGeometry.zoom.top
                || fullscreenHudGeometry.zoom.bottom <= fullscreenHudGeometry.pencil.top,
            'Fullscreen edit pencil and zoom HUD do not overlap');
            await capture('fullscreen-description-editor', false);

            const fullscreenPhotoBeforeDismissal = fullscreenState.photo;
            await evaluate(`(() => {
                const field=document.querySelector('[data-lightbox-description-field]');
                field.value += ' unsaved';
                field.dispatchEvent(new Event('input',{bubbles:true}));
            })()`);
            await key('keyDown', 'Escape');
            await key('keyUp', 'Escape');
            await waitFor(`(() => {
                const dialog=document.querySelector('[data-lightbox-description-dialog]');
                const status=document.querySelector('[data-lightbox-description-status]');
                const rect=dialog.getBoundingClientRect();
                return dialog.open && !status.hidden && rect.left >= 0 && rect.top >= 0
                    && rect.right <= innerWidth && rect.bottom <= innerHeight;
            })()`, 'Dirty Escape keeps the fullscreen editor open and in view');
            await evaluate('document.exitFullscreen()');
            await waitFor(`(() => {
                const dialog=document.querySelector('[data-lightbox-description-dialog]');
                const button=document.querySelector('.lightbox-toolbar [data-lightbox-description-edit]');
                const image=document.querySelector('[data-lightbox-img]');
                const d=dialog.getBoundingClientRect(), b=button.getBoundingClientRect();
                const horizontalOverlap=Math.min(d.right,b.right)-Math.max(d.left,b.left);
                const verticalGap=d.bottom <= b.top ? b.top-d.bottom
                    : b.bottom <= d.top ? d.top-b.bottom : 0;
                return !document.fullscreenElement && dialog.open && button.getClientRects().length > 0
                    && horizontalOverlap > 0 && verticalGap <= 16
                    && d.left >= 0 && d.top >= 0 && d.right <= innerWidth && d.bottom <= innerHeight
                    && image.dataset.lightboxImageId === '${fullscreenPhotoBeforeDismissal}'
                    && document.activeElement === document.querySelector('[data-lightbox-description-field]');
            })()`, 'Fullscreen exit retains the same photo and reanchors the focused editor');
            const fullscreenExitIdentity = await evaluate(`(() => ({
                viewer:document.querySelector('[data-lightbox]').dataset.currentImageId,
                displayed:document.querySelector('[data-lightbox-img]').dataset.lightboxImageId,
                editDescription:document.querySelector('[data-lightbox-description-field]').value
            }))()`);
            assert.equal(fullscreenExitIdentity.viewer, '401',
                'Windowed viewer metadata remains bound to physical photo 401.');
            assert.equal(fullscreenExitIdentity.displayed, '401',
                'Fullscreen exit keeps the committed image on photo 401.');
            assert.equal(fullscreenExitIdentity.editDescription, 'Smart caption — Αθήνα unsaved',
                'The retained photo editor keeps its own unsaved edit.');
            const fullscreenImageIds = await evaluate(`(() => {
                window.__fullscreenImageObserver?.disconnect();
                return window.__fullscreenObservedImageIds;
            })()`);
            assert.deepEqual(fullscreenImageIds, ['401'],
                'Fullscreen entry and exit do not make a second commit to adjacent photo 402.');
            await capture('windowed-description-editor-after-fullscreen-exit', false);
            await nativeClick('[data-lightbox-description-cancel]');
            await waitFor(`(() => {
                const dialog=document.querySelector('[data-lightbox-description-dialog]');
                const button=document.querySelector('.lightbox-toolbar [data-lightbox-description-edit]');
                return !dialog.open && document.activeElement === button;
            })()`, 'Cancel closes the editor and restores focus to its visible control');
            await writeFile(path.join(evidenceDirectory, 'screenshots.json'), JSON.stringify({
                candidateSha,
                captures,
                viewports: {desktop: [1280, desktopHeight], mobilePortrait: [390, 844], mobileLandscape: [844, 390], ultrawide: [2560, desktopHeight]},
            }, null, 2) + '\n');
            await evaluate('document.querySelector("#results").textContent = "BROWSER PASS photo description editing, scoped transport, identity, responsive layout and native fullscreen"');
        },
    });
    assert.equal(exitCode, 0, String(result));
    assert.match(result, /^BROWSER PASS /, 'Browser owner reached its terminal PASS marker');
    console.log('PASS photo description editing browser evidence: ' + evidenceDirectory);
} finally {
    await new Promise(resolve => server.close(resolve));
}
