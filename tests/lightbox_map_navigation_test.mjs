/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Exercise production lightbox navigation with controlled boundaries.
 * Responsibilities:
 *   - Check DOM, fetch and timer behavior without duplicating the navigation algorithm.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_map_navigation_test.mjs
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 */
/**
 * Execute production closure functions with controlled DOM, fetch, and timer boundaries.
 * No navigation algorithm is duplicated here. The small DOM adapter cannot verify
 * Leaflet hit testing or visual fullscreen layout; those remain browser checks.
 */
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import vm from 'node:vm';
import {createLightboxNavigationLifecycle} from '../public/assets/gallery-modules/lightbox-navigation-lifecycle.js';

/**
 * Controlled metadata request and the exact response shape delivered below.
 * @typedef {Object} MapFixtureRequest
 * @property {string} url Production metadata endpoint URL.
 * @property {RequestInit} options Fetch options, including its cancellation signal.
 * @property {function({ok:boolean,json:function():Promise<{target_index:number,items:Array<{id:number,index:number,gallery_id:number}>}>}):void} resolve Deliver a successful target response.
 * @property {function(Error):void} reject Deliver a failed or cancelled request.
 */

const source = process.argv.includes('--baseline')
    ? execFileSync('git', ['show', 'HEAD:public/assets/gallery-modules/lightbox.js'], {encoding: 'utf8'})
    : readFileSync(new URL('../public/assets/gallery-modules/lightbox.js', import.meta.url), 'utf8');

/** Extract an unchanged production declaration using its closure-level indentation.
 *
 * @param {string} name Production function name to locate.
 * @param {boolean} [optional=false] Whether absence should yield an empty source string.
 * @returns {string} Extracted function source, or empty for an absent optional function.
 */
function productionFunction(name, optional = false) {
    const match = source.match(new RegExp(`^(?:    )?(?:async )?function ${name}\\([^]*?^(?:    )?}`, 'm'));
    if (!match && !optional) throw new Error(`Missing production function: ${name}`);
    return match?.[0] || '';
}

/** Minimal DOM card supporting metadata attributes touched by production code. */
class Element {
    /**
     * Create a lightweight DOM substitute for navigation-owned attributes.
     *
     * @param {Record<string, string>} [dataset={}] DOM data attributes used by navigation.
     * @returns {void} Initialize the synthetic card state.
     */
    constructor(dataset = {}) {
        this.dataset = dataset;
        this.hidden = false;
        this.classList = {
            /**
             * Ignore class removals outside the real DOM.
             * @returns {void} No class state is retained by this adapter.
             */
            remove() {},
            /**
             * Report that no fixture class is present.
             * @returns {boolean} Always false for the navigation-only adapter.
             */
            contains() { return false; },
        };
    }
    /**
     * Ignore DOM attribute writes outside the metadata read boundary.
     * @param {string} name Attribute name requested by production code.
     * @param {string} value Value supplied by production code.
     * @returns {void} Attribute writes are outside navigation coverage.
     */
    setAttribute(name, value) {}
    /**
     * Ignore DOM attribute removals outside the metadata read boundary.
     * @param {string} name Attribute name requested by production code.
     * @returns {void} Attribute removal is outside navigation coverage.
     */
    removeAttribute(name) {}
    /**
     * Return the mapped link when production requests its href.
     * @param {string} name Attribute name requested by production code.
     * @returns {string|null} Mapped href value, or null for other attributes.
     */
    getAttribute(name) { return name === 'href' ? this.dataset.mapPhotoPageUrl ?? null : null; }
}

/** Let fetch/JSON continuations settle without wall-clock sleeps.
 * @returns {Promise<void>} Resolves after the queued microtasks have run.
 */
async function settle() {
    for (let i = 0; i < 12; i++) await Promise.resolve();
}

/**
 * Build an isolated live-viewer fixture around the production navigation owner and functions.
 *
 * @return {{context:vm.Context,
 * pending:MapFixtureRequest[],
 * opened:Array<{index:number,options:{revealHud?:boolean,
 * forceImmediateSwap?:boolean,preserveMapSplit?:boolean,
 * mapPhotoNavigation?:AbortController,telemetryTrigger?:string}}>,
 * navigated:string[],overlay:Element,split:Element,mapOverlay:Element,
 * select:function(number,number=):void,flush:function():Promise<void>,
 * load:function(number,number):void,
 * respond:function(MapFixtureRequest,number,number):Promise<void>,
 * close:function():void}} Controls and observations for the production closure;
 * select/load receive photo identity and gallery identity/index respectively,
 * respond receives a pending request plus its returned identity and index.
 */
function fixture() {
    const visible = new Element({imageId: '1', galleryId: '7', lightboxIndex: '0'});
    const pending = [];
    const opened = [];
    const navigated = [];
    const timers = [];
    const overlay = new Element({currentImageId: '1'});
    const split = new Element();
    split.hidden = true;
    const mapOverlay = new Element();
    const lightboxConfig = new Element({
        lightboxEndpoint: '/index.php?page=gallery_lightbox_data&id=7',
        lightboxTotal: '200',
    });
    lightboxConfig.closest = () => null;
    const context = vm.createContext({
        AbortController, DOMException, URL, HTMLElement: Element, Element,
        controller: new AbortController(), mapPhotoNavigationController: null,
        lightboxMetadataAbortController: new AbortController(), lightboxMetadataGeneration: 0,
        lightboxPendingWindows: new Map(), lightboxBenchmarkDiagnosticsEnabled: false,
        lightboxGalleryMapPayloadPromises: new Map(),
        lightboxConfig,
        // Keep the extracted production metadata helpers in the same closure state
        // as the real viewer when an accepted caption mutation has not occurred.
        acceptedDescriptions: new Map(), descriptionMutationEpoch: 0,
        retainedDescriptionPhoto: null,
        lightboxCatalogKey: '',
        cards: Array.from({length: 200}, (_, i) => i === 0 ? visible : null),
        // The metadata owner may select a new target while the old photo remains presented.
        displayedLightboxPhoto: {index: 0, card: visible},
        lightboxNavigation: createLightboxNavigationLifecycle(),
        lightboxEndpoint: '/index.php?page=gallery_lightbox_data&id=7', lightboxTotal: 200, lightboxWindowSize: 60,
        lightboxOrderRefreshGeneration: 0, lightboxMapSplitGeneration: 0, lightboxMapSplitOpening: false,
        overlay, lightboxMapSplit: split, lightboxMapSplitCanvas: null, fullscreen: false,
        // Modal focus has real-browser coverage; this adapter owns navigation only.
        closePublicModal: () => {},
        /**
         * Retire map resources at the fixture boundary.
         * @returns {void} No browser map resources are retained here.
         */
        clearLightboxSplitMapRuntime() {},
        /**
         * Clear fullscreen image-fit state at the fixture boundary.
         * @returns {void} No fullscreen image-fit state is retained here.
         */
        clearFullscreenMapImageFit() {},
        /**
         * Ignore scheduled reclamping outside a browser.
         * @returns {void} Layout scheduling is covered by browser tests.
         */
        scheduleLightboxZoomReclamp() {},
        /**
         * Accept active-photo counter updates without rendering presentation markup.
         * @return {void} Keeps this navigation fixture limited to order ownership.
         */
        updateLightboxCounters() {},
        // Caption rendering is covered by the browser fixture.
        updateLightboxDescriptionOverlay: () => {},
        document: {
            querySelectorAll: selector => selector === '[data-lightbox-image]' ? [visible] : [],
            querySelector: selector => selector === '[data-lightbox-config]'
                ? lightboxConfig : mapOverlay,
            createElement: () => new Element(),
            body: {classList: {
                /**
                 * Ignore body class changes outside the real DOM.
                 * @returns {void} The navigation fixture does not retain body classes.
                 */
                remove() {},
            }},
        },
        window: {
            location: {href: 'http://localhost/gallery', assign: url => navigated.push(url)},
            setTimeout: callback => timers.push(callback),
        },
        fetch: (url, options) => new Promise((resolve, reject) => pending.push({url, options, resolve, reject})),
        /**
         * Record a committed target while the production owner advances its generation.
         * @param {number} index Resolved position in the sparse gallery card list.
         * @param {Record<string, unknown>} options Presentation options passed by production navigation.
         * @return {void} Records the presentation request and begins the selected navigation.
         */
        openAt(index, options) {
            opened.push({index, options});
            context.lightboxNavigation.begin(index, String(context.cards[index]?.dataset.imageId || ''));
        },
        isLightboxFullscreen: () => context.fullscreen,
    });
    const names = ['refreshLightboxOrderFromDom', 'lightboxIndexForCard', 'createLightboxCardFromItem',
        'mergeLightboxItems', 'currentLightboxMetadataSignal', 'cancelLightboxMetadataRequests',
        'fetchLightboxTargetIndex', 'closeMapOverlay', 'closeLightboxMapSplit',
        'closeMapSurfaceForPhotoNavigation', 'mapPhotoNavigationTarget', 'openMapPhotoTarget',
        'scheduleMapPhotoLinkNavigation'];
    // Reuse the production timer declaration when the selected source defines it.
    const mapPopupDelay = source.match(/^const MAP_POPUP_NAVIGATION_DISPATCH_DELAY_MILLISECONDS = \d+;$/m)?.[0] ?? '';
    vm.runInContext(mapPopupDelay + '\n' + productionFunction('lightboxPreviewSource', process.argv.includes('--baseline'))
        + '\n' + productionFunction('lightboxCardPageUrl', process.argv.includes('--baseline'))
        + '\n' + names.map(name => productionFunction(name)).join('\n') + '\n'
        + productionFunction('disposeLightboxMapSplit', true) + '\n'
        + productionFunction('cancelMapPhotoNavigation', true) + '\n'
        + productionFunction('mapPhotoNavigationIsCurrent', true), context);
    return {
        context, pending, opened, navigated, overlay, split, mapOverlay,
        /**
         * Request navigation to a selected map photo through production code.
         * @param {number} id Target photo identifier.
         * @param {number} [galleryId=7] Gallery owning the target photo.
         * @returns {void} Queue the map-photo selection.
         */
        select(id, galleryId = 7) {
            context.scheduleMapPhotoLinkNavigation(new Element({mapOpenPhoto: String(id), mapPhotoGalleryId: String(galleryId), mapPhotoPageUrl: `/photo/${id}`}));
        },
        /**
         * Run queued timers and settle their promise continuations.
         * @returns {Promise<void>} Resolves after fixture navigation work settles.
         */
        async flush() { while (timers.length) timers.shift()(); await settle(); },
        /**
         * Add one returned photo to the production lightbox order.
         * @param {number} id Photo identifier.
         * @param {number} index Resolved gallery index.
         * @returns {void} Merge the synthetic item into the navigation owner.
         */
        load(id, index) { context.mergeLightboxItems([{id, index, gallery_id: 7}]); },
        /**
         * Resolve a pending metadata request with one target item.
         * @param {MapFixtureRequest} request Pending fixture request.
         * @param {number} id Returned photo identifier.
         * @param {number} index Returned gallery index.
         * @returns {Promise<void>} Resolves after the response continuation settles.
         */
        async respond(request, id, index) {
            request.resolve({ok: true, json: async () => ({target_index: index, items: [{id, index, gallery_id: 7}]})});
            await settle();
        },
        /**
         * Close the fixture viewer and retire its navigation and metadata work.
         * @return {void} Invalidates the current owner before refreshing the closed card list.
         */
        close() {
            overlay.hidden = true;
            context.lightboxNavigation.invalidate();
            context.cancelLightboxMetadataRequests();
            context.refreshLightboxOrderFromDom();
        },
    };
}

const cases = [
    ['cached detached target survives marker selection', async () => {
        const f = fixture(); f.load(101, 100); f.select(101); await f.flush();
        assert.equal(f.opened[0]?.index, 100); assert.equal(f.pending.length, 0); assert.deepEqual(f.navigated, []);
        assert.equal(f.context.lightboxNavigation.index, 100,
            'The navigation owner records the requested target.');
        assert.equal(f.context.displayedLightboxPhoto.card.dataset.imageId, '1',
            'The fixture keeps displayed identity on the previously committed photo until a render commit.');
    }],
    ['detached current photo retains gallery identity for cross-page lookup', async () => {
        const f = fixture(); f.load(101, 100); f.context.lightboxNavigation.begin(100, '101');
        f.select(151); await f.flush(); assert.equal(f.pending.length, 1);
        const request = f.pending[0]; const url = new URL(request.url);
        assert.equal(url.searchParams.get('target_image_id'), '151'); assert.equal(url.searchParams.get('limit'), '60');
        assert.equal(request.options.credentials, 'same-origin');
        await f.respond(request, 151, 150); assert.equal(f.opened[0]?.index, 150);
        assert.equal(f.context.cards[100].dataset.imageId, '101');
    }],
    ['fullscreen split remains mounted on success', async () => {
        const f = fixture(); f.context.fullscreen = true; f.split.hidden = false;
        f.select(101); await f.flush(); await f.respond(f.pending[0], 101, 100);
        assert.equal(f.split.hidden, false); assert.equal(f.opened[0].options.preserveMapSplit, true);
        assert.equal(f.opened[0].options.forceImmediateSwap, true);
    }],
    ['ordinary overlay dismissal does not cancel its own selection', async () => {
        const f = fixture(); f.select(101); await f.flush();
        assert.equal(f.mapOverlay.hidden, true); assert.equal(f.pending[0].options.signal.aborted, false);
        await f.respond(f.pending[0], 101, 100); assert.equal(f.opened.length, 1);
    }],
    ['latest selection owns out-of-order responses and leaves range work running', async () => {
        const f = fixture(); f.select(101); await f.flush(); const first = f.pending[0];
        f.select(151); await f.flush(); const second = f.pending[1];
        assert.equal(first.options.signal.aborted, true);
        assert.equal(f.context.lightboxMetadataAbortController.signal.aborted, false);
        await f.respond(second, 151, 150); await f.respond(first, 101, 100);
        assert.deepEqual(f.opened.map(x => x.index), [150]); assert.equal(f.context.cards[100], null);
        assert.deepEqual(f.navigated, []);
    }],
    ['same-target reselection never reuses a cancelled request', async () => {
        const f = fixture(); f.select(101); await f.flush(); const first = f.pending[0];
        f.select(101); await f.flush(); assert.equal(f.pending.length, 2);
        first.reject(new DOMException('cancelled', 'AbortError')); await settle();
        await f.respond(f.pending[1], 101, 100); assert.equal(f.opened.length, 1); assert.deepEqual(f.navigated, []);
    }],
    ['new cached selection supersedes an outstanding network selection', async () => {
        const f = fixture(); f.load(151, 150); f.select(101); await f.flush();
        f.select(151); await f.flush(); await f.respond(f.pending[0], 101, 100);
        assert.deepEqual(f.opened.map(x => x.index), [150]); assert.deepEqual(f.navigated, []);
    }],
    ['viewer close with AbortError does not navigate', async () => {
        const f = fixture(); f.select(101); await f.flush(); const request = f.pending[0];
        f.close(); request.reject(new DOMException('cancelled', 'AbortError')); await settle();
        assert.deepEqual(f.navigated, []); assert.deepEqual(f.opened, []);
    }],
    ['close/reopen rejects a successful late response even when transport ignores abort', async () => {
        const f = fixture(); f.select(101); await f.flush(); const request = f.pending[0];
        f.close(); f.overlay.hidden = false; await f.respond(request, 101, 100);
        assert.deepEqual(f.navigated, []); assert.deepEqual(f.opened, []); assert.equal(f.context.cards[100], null);
    }],
    ['closing split map aborts its pending selection', async () => {
        const f = fixture(); f.context.fullscreen = true; f.split.hidden = false;
        f.select(101); await f.flush(); f.context.closeLightboxMapSplit();
        assert.equal(f.pending[0].options.signal.aborted, true);
        await f.respond(f.pending[0], 101, 100); assert.deepEqual(f.navigated, []); assert.deepEqual(f.opened, []);
    }],
    ['fullscreen exit blocks pending fallback', async () => {
        const f = fixture(); f.context.fullscreen = true; f.split.hidden = false;
        f.select(101); await f.flush(); f.context.fullscreen = false;
        f.pending[0].reject(new Error('network failed')); await settle(); assert.deepEqual(f.navigated, []);
    }],
    ['component destruction prevents late fallback', async () => {
        const f = fixture(); f.select(101); await f.flush(); f.context.cancelLightboxMetadataRequests(); f.context.controller.abort();
        f.pending[0].reject(new Error('network failed')); await settle(); assert.deepEqual(f.navigated, []);
    }],
    ['closure before deferred click dispatch prevents request and fallback', async () => {
        const f = fixture(); f.select(101); f.close(); await f.flush();
        assert.equal(f.pending.length, 0); assert.deepEqual(f.navigated, []);
    }],
    ['new selection before deferred dispatch wins', async () => {
        const f = fixture(); f.select(101); f.select(151); await f.flush();
        assert.equal(f.pending.length, 1); await f.respond(f.pending[0], 151, 150);
        assert.deepEqual(f.opened.map(x => x.index), [150]);
    }],
    ['HTTP failure retains canonical page fallback', async () => {
        const f = fixture(); f.select(101); await f.flush(); f.pending[0].resolve({ok: false, status: 503});
        await settle(); assert.deepEqual(f.navigated, ['/photo/101']);
    }],
    ['invalid JSON retains canonical page fallback', async () => {
        const f = fixture(); f.select(101); await f.flush();
        f.pending[0].resolve({ok: true, json: async () => { throw new SyntaxError('bad JSON'); }});
        await settle(); assert.deepEqual(f.navigated, ['/photo/101']);
    }],
    ['missing or mismatched target cannot open the wrong photo', async () => {
        const f = fixture(); f.select(101); await f.flush(); await f.respond(f.pending[0], 151, 150);
        assert.deepEqual(f.navigated, ['/photo/101']); assert.deepEqual(f.opened, []);
    }],
    ['cross-gallery marker keeps canonical fallback', async () => {
        const f = fixture(); f.select(101, 99); await f.flush();
        assert.equal(f.pending.length, 0); assert.deepEqual(f.navigated, ['/photo/101']);
    }],
    ['map without active viewer keeps page navigation', async () => {
        const f = fixture(); f.overlay.hidden = true; f.select(101); await f.flush();
        assert.equal(f.pending.length, 0); assert.deepEqual(f.navigated, ['/photo/101']);
    }],
    ['current-photo selection is a no-op', async () => {
        const f = fixture(); f.select(1); await f.flush();
        assert.equal(f.pending.length, 0); assert.deepEqual(f.opened, []); assert.deepEqual(f.navigated, []);
    }],
    ['cancellation while decoding JSON prevents merge and fallback', async () => {
        const f = fixture(); f.select(101); await f.flush(); let finishJson;
        f.pending[0].resolve({ok: true, json: () => new Promise(resolve => { finishJson = resolve; })});
        await settle(); f.close(); finishJson({target_index: 100, items: [{id: 101, index: 100, gallery_id: 7}]});
        await settle(); assert.equal(f.context.cards[100], null); assert.deepEqual(f.navigated, []); assert.deepEqual(f.opened, []);
    }],
    ['late failure from superseded selection cannot steal fallback ownership', async () => {
        const f = fixture(); f.select(101); await f.flush(); const first = f.pending[0];
        f.select(151); await f.flush(); first.reject(new Error('old failure')); await settle();
        f.pending[1].reject(new Error('current failure')); await settle(); assert.deepEqual(f.navigated, ['/photo/151']);
    }],
    ['genuine viewer commit failure retains page fallback', async () => {
        const f = fixture(); f.load(101, 100); f.context.openAt = () => { throw new Error('render failed'); };
        f.select(101); await f.flush(); assert.deepEqual(f.navigated, ['/photo/101']);
    }],
    ['authoritative order reset invalidates pending target work', async () => {
        const f = fixture(); f.select(101); await f.flush(); f.context.refreshLightboxOrderFromDom();
        assert.equal(f.pending[0].options.signal.aborted, true); await f.respond(f.pending[0], 101, 100);
        assert.deepEqual(f.opened, []); assert.deepEqual(f.navigated, []); assert.equal(f.context.cards[100], null);
    }],
    ['dismissal before timer cancels a map-only selection', async () => {
        const f = fixture(); f.overlay.hidden = true; f.select(101); f.context.closeMapOverlay(); await f.flush();
        assert.deepEqual(f.navigated, []); assert.equal(f.pending.length, 0);
    }],
];
let failures = 0;
for (const [name, run] of cases) {
    try { await run(); console.log(`PASS ${name}`); }
    catch (error) { failures++; console.error(`FAIL ${name}: ${error.message}`); }
}
console.log(`Map navigation: ${cases.length - failures}/${cases.length} passed.`);
process.exitCode = failures ? 1 : 0;
