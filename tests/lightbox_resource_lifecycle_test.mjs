/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_resource_lifecycle_test.mjs
 * Module Type: Regression Test
 *
 * Purpose:
 *   Exercise decoded-cache and detached-resource ownership deterministically.
 *
 * Responsibilities:
 *   - Protect cache reuse, count/byte bounds, idle release, and retry behavior
 *   - Protect detached Image decode failure, retry, and tracked Fetch cancellation cleanup
 *   - Verify optional diagnostics cannot interrupt resource settlement
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Last Updated:
 *   2026-12-12
 */

import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';
import vm from 'node:vm';
import {
    createLightboxResourceLifecycle,
    LIGHTBOX_SHARED_LOAD_DEADLINE_MILLISECONDS,
} from '../public/assets/gallery-modules/lightbox-resource-lifecycle.js';

const lightboxSource = readFileSync(new URL(
    '../public/assets/gallery-modules/lightbox.js', import.meta.url,
), 'utf8');

// Purpose: Exercise a representative 8K decoded image beyond the speculation budget.
// Type: integer dimensions. Units: pixels. Scope: oversized foreground/cache cases.
// Consumers: memory-pressure and mandatory-foreground regressions below.
// Rationale: 8192×4320 at 8 B/pixel exceeds the 256 MiB default decoded budget.
const oversizedFixtureDimensions = Object.freeze({width: 8192, height: 4320});
// Purpose: Use known small preview dimensions when isolating the entry-count cap.
// Type: integer dimensions. Units: pixels. Scope: LRU/count-bound scenarios.
// Consumers: bounded desktop/mobile cache regressions.
// Rationale: prevent the unknown-dimensions reserve from dominating these cases.
const boundedPreviewDimensions = Object.freeze({width: 120, height: 80});
// Purpose: Reserve 4 MiB per ready preview in a constrained decoded window.
// Type: integer dimensions. Units: pixels. Scope: preload ranking fixture.
// Consumers: two immediate preview requests in the ranked preload scenario.
// Rationale: two reservations exceed the 4 MiB left by the test original.
const nearestPreviewDimensions = Object.freeze({width: 1024, height: 1024});
// Purpose: Exercise a large original that fits only without the useful previews.
// Type: integer dimensions. Units: pixels. Scope: preload ranking fixture.
// Consumers: speculative original request in the ranked preload scenario.
// Rationale: 124 MiB of decoded pixels leave 4 MiB in the constrained budget.
const nearBudgetOriginalDimensions = Object.freeze({width: 4096, height: 3968});

/**
 * One manually scheduled callback and its fake-clock deadline.
 * @typedef {Object} FakeTimer
 * @property {function():void} callback Timer callback to dispatch.
 * @property {number} delay Requested delay in milliseconds.
 * @property {number} due Fake-clock deadline in milliseconds.
 */

/**
 * Deterministic timer and monotonic-time interface for resource tests.
 * @typedef {Object} FakeScheduler
 * @property {Map<number,FakeTimer>} timers Pending one-shot timers.
 * @property {function():number} now Current fake monotonic time.
 * @property {function(function():void,number):number} setTimeout Schedule one timer.
 * @property {function(number):void} clearTimeout Cancel one timer.
 * @property {function(number):void} advance Advance time and dispatch due timers.
 */

/**
 * Controllable detached image used by the resource owner fixture.
 * @typedef {Object} FakeImage
 * @property {function():void|null} onload Load-completion callback owned by production code.
 * @property {function():void|null} onerror Load-failure callback owned by production code.
 * @property {number} naturalWidth Decoded fixture width.
 * @property {number} naturalHeight Decoded fixture height.
 * @property {string} fetchPriority Browser request priority hint.
 * @property {boolean} removed Whether cancellation detached its source.
 * @property {FakeDocumentFragment|null} parentNode Current fixture parent node.
 * @property {FakeDocument} ownerDocument Document that creates disconnected fragments.
 * @property {number} fragmentAppends Number of fragment append operations.
 * @property {number} fragmentRemovals Number of fragment removal operations.
 * @property {string} source Exact assigned source URL.
 * @property {function(string):void} removeAttribute Record removal of the source attribute.
 * @property {string} src The exact URL currently assigned to the image.
 * @property {function():void} finish Dispatch image load completion.
 * @property {function():void} fail Dispatch image load failure.
 */

/**
 * Disconnected fragment used to exercise native IMG retirement.
 * @typedef {Object} FakeDocumentFragment
 * @property {FakeImage|null} child One temporarily appended retired image.
 * @property {function(FakeImage):void} appendChild Attach the image to the disconnected fragment.
 * @property {function(FakeImage):void} removeChild Detach the image from the fragment.
 */

/**
 * Minimal fake document that creates disconnected fragments.
 * @typedef {Object} FakeDocument
 * @property {function():FakeDocumentFragment} createDocumentFragment Create one disconnected fragment.
 */

/**
 * Fake image collection and production factory callback.
 * @typedef {Object} FakeImages
 * @property {Array<FakeImage>} images Created controllable image nodes.
 * @property {Array<string>} urls Exact source URLs assigned by production code.
 * @property {function():FakeImage} createImage Create one fake detached image.
 */

/**
 * Mutable stream cleanup observations used by one fake response.
 * @typedef {Object} ReaderState
 * @property {boolean} [cancelled] Whether cancellation reached the response reader.
 * @property {boolean} [released] Whether the reader lock was released.
 */

/**
 * One diagnostic event recorded by a test resource owner.
 * @typedef {Object} ResourceDiagnosticEvent
 * @property {string} [type] Fixture event category.
 * @property {string} [name] Resource lifecycle event name.
 * @property {string} [src] Exact test source URL.
 * @property {string} [reason] Cache lifecycle reason.
 */

/**
 * Controllable response body reader for tracked-fetch tests.
 * @typedef {Object} FakeReader
 * @property {function():Promise<FakeReadResult>} read Return the next byte chunk.
 * @property {function():Promise<void>} cancel Cancel a pending read.
 * @property {function():void} releaseLock Release the stream reader lock.
 */

/**
 * One response-body read result.
 * @typedef {Object} FakeReadResult
 * @property {boolean} done Whether the stream has completed.
 * @property {Uint8Array} [value] Bytes returned for one stream chunk.
 */

/**
 * Header lookup surface consumed by the resource owner.
 * @typedef {Object} FakeHeaders
 * @property {function(string):string|null} get Read one response header.
 */

/**
 * Reader-backed body surface consumed by the resource owner.
 * @typedef {Object} FakeResponseBody
 * @property {function():FakeReader} getReader Create the response body reader.
 */

/**
 * Minimal Fetch response surface consumed by the resource owner.
 * @typedef {Object} FakeResponse
 * @property {boolean} ok Whether the response succeeded.
 * @property {FakeHeaders} headers Case-insensitive response headers.
 * @property {FakeResponseBody} body Reader-backed response stream.
 * @property {FakeReader} reader Direct test access to the controllable reader.
 */

/**
 * Optional resource dependencies supplied to the fixture builder.
 * @typedef {Object} ResourceFixtureOptions
 * @property {boolean} [mobile] Whether to use the mobile cache bound.
 * @property {number|null} [deviceMemory] Optional deterministic browser memory hint in GiB.
 * @property {number} [idleMs] Cache idle delay used by the fake clock.
 * @property {function(FakeImage):Promise<void>} [decodeImage] Optional controlled decode operation.
 * @property {function(string,RequestInit):Promise<FakeResponse>} [fetchImpl] Controlled tracked-fetch response provider.
 * @property {function(ResourceDiagnosticEvent):void} [onCacheEvent] Optional cache callback override.
 * @property {function(ResourceDiagnosticEvent):void} [onLoadEvent] Optional image callback override.
 * @property {AbortController} [ownerController] Optional setup-signal controller.
 * @property {AbortSignal} [ownerSignal] Optional setup signal compatible with AbortSignal.
 */

/**
 * Isolated owner and deterministic browser dependencies returned by fixture().
 * @typedef {Object} ResourceFixture
 * @property {ReturnType<typeof createLightboxResourceLifecycle>} owner Production resource owner under test.
 * @property {AbortController} ownerController Terminal owner-signal controller.
 * @property {FakeScheduler} scheduler Fake monotonic clock and timers.
 * @property {FakeImages} images Created fake image nodes and URLs.
 * @property {Array<ResourceDiagnosticEvent>} events Captured fetch and diagnostic events.
 */

/**
 * Create deterministic timeout and monotonic-time controls.
 * @return {FakeScheduler} Fake clock and controllable one-shot timeout API.
 */
function createScheduler() {
    let clock = 0;
    let nextTimer = 0;
    const timers = new Map();
    return {
        timers,
        now: () => clock,
        /**
         * Schedule a one-shot callback against the fake monotonic clock.
         * @param {function():void} callback Timer callback to retain.
         * @param {number} delay Delay in milliseconds.
         * @return {number} Fake timeout identifier.
         */
        setTimeout(callback, delay) {
            const id = nextTimer++;
            timers.set(id, {callback, delay, due: clock + delay});
            return id;
        },
        /**
         * Cancel a pending fake timer.
         * @param {number} id Fake timeout identifier.
         * @return {void} Removes the timer from the pending map.
         */
        clearTimeout(id) { timers.delete(id); },
        /**
         * Advance fake time and synchronously dispatch all timers now due.
         * @param {number} ms Time increment in milliseconds.
         * @return {void} Updates the clock and dispatches due callbacks.
         */
        advance(ms) {
            clock += ms;
            for (const [id, timer] of [...timers]) {
                if (timer.due <= clock) {
                    timers.delete(id);
                    timer.callback();
                }
            }
        },
    };
}

/**
 * Extract the production waiter with deterministic timers.
 * @param {Scheduler} scheduler The fake scheduler used for timeout ownership.
 * @return {function(Promise<*>,AbortController,AbortSignal):Promise<boolean>} Waiter that adopts or cancels one tracked request.
 */
function trackedPreparationWaiter(scheduler) {
    const start = lightboxSource.indexOf('    function waitForLightboxTrackedPreparation(');
    const end = lightboxSource.indexOf(
        '    function ensureCurrentLightboxFullSource(', start,
    );
    assert.ok(start >= 0 && end > start,
        'Production tracked-preparation waiter must remain available for focused timer tests.');
    const context = vm.createContext({
        LIGHTBOX_SHARED_LOAD_DEADLINE_MILLISECONDS,
        window: {
            setTimeout: (callback, delay) => scheduler.setTimeout(callback, delay),
            clearTimeout: id => scheduler.clearTimeout(id),
        },
    });
    vm.runInContext(`${lightboxSource.slice(start, end)}\n`
        + 'globalThis.waitForLightboxTrackedPreparation = waitForLightboxTrackedPreparation;', context);
    return context.waitForLightboxTrackedPreparation;
}

/**
 * Make a controllable fake Image factory and record every supplied URL.
 * @return {FakeImages} Fake image nodes, exact source URLs, and factory callback.
 */
function createImages() {
    const images = [];
    const urls = [];
    return {
        images,
        urls,
        /**
         * Create one fake detached image for the production resource owner.
         * @return {FakeImage} New controllable image node.
         */
        createImage() {
            const image = {
                onload: null,
                onerror: null,
                naturalWidth: 120,
                naturalHeight: 80,
                fetchPriority: 'auto',
                removed: false,
                parentNode: null,
                fragmentAppends: 0,
                fragmentRemovals: 0,
                ownerDocument: {
                    /**
                     * Create a disconnected parent for the retired image.
                     * @return {FakeDocumentFragment} Fragment that records append and removal.
                     */
                    createDocumentFragment() {
                        return {
                            child: null,
                            /**
                             * Attach the fixture image without connecting it to the document.
                             * @param {FakeImage} node Retired image being detached from its native listener.
                             * @return {void} Records the temporary parent and append count.
                             */
                            appendChild(node) {
                                this.child = node;
                                node.parentNode = this;
                                node.fragmentAppends += 1;
                            },
                            /**
                             * Complete removal from the disconnected fragment.
                             * @param {FakeImage} node Image temporarily attached to the fragment.
                             * @return {void} Clears the temporary parent and records one removal.
                             */
                            removeChild(node) {
                                assert.equal(this.child, node);
                                this.child = null;
                                node.parentNode = null;
                                node.fragmentRemovals += 1;
                            },
                        };
                    },
                },
                /**
                 * Record detached-source cleanup requested by the production owner.
                 * @param {string} name Attribute name requested for removal.
                 * @return {void} Records source detachment for the test.
                 */
                removeAttribute(name) {
                    if (name === 'src') this.removed = true;
                },
                /**
                 * Record the exact URL assigned to the fake image.
                 * @param {string} value Caller-supplied source URL.
                 * @return {void} Stores the URL and appends it to the fixture log.
                 */
                set src(value) {
                    this.source = value;
                    urls.push(value);
                },
                /**
                 * Read the exact URL currently assigned to the fake image.
                 * @return {string} Assigned URL or an empty string.
                 */
                get src() { return this.source || ''; },
                /**
                 * Dispatch the currently installed load-completion handler.
                 * @return {void} Completes the fake image request.
                 */
                finish() { this.onload?.(); },
                /**
                 * Dispatch the currently installed load-failure handler.
                 * @return {void} Fails the fake image request.
                 */
                fail() { this.onerror?.(); },
            };
            images.push(image);
            return image;
        },
    };
}

/**
 * Flush chained promise callbacks without using wall-clock time.
 * @return {Promise<void>} Resolves after queued microtasks have run.
 */
async function settlePromises() {
    for (let index = 0; index < 12; index += 1) await Promise.resolve();
}

/**
 * Track caller-visible abort listener registrations while preserving AbortSignal behavior.
 * @param {AbortController} controller Controller whose signal drives the tracked listener surface.
 * @return {{signal:AbortSignal,added:number,removed:number,active:number}} Signal wrapper and listener counts.
 */
function createTrackedSignal(controller = new AbortController()) {
    const listeners = new Map();
    let added = 0;
    let removed = 0;
    const signal = {
        /**
         * Observe cancellation on the real controller behind this listener spy.
         * @return {boolean} Whether the backing controller has been aborted.
         */
        get aborted() { return controller.signal.aborted; },
        /**
         * Register and count one abort listener on the backing signal.
         * @param {string} type Event type requested by the owner.
         * @param {EventListener} listener Listener registered for that event.
         * @param {AddEventListenerOptions|boolean} [options] Native listener options.
         * @return {void} Forwards a supported abort listener to the controller.
         */
        addEventListener(type, listener, options) {
            if (type !== 'abort' || typeof listener !== 'function' || listeners.has(listener)) return;
            added += 1;
            listeners.set(listener, type);
            controller.signal.addEventListener(type, listener, options);
        },
        /**
         * Remove and count one previously tracked abort listener.
         * @param {string} type Event type requested by the owner.
         * @param {EventListener} listener Listener previously registered for that event.
         * @return {void} Removes the listener from tracking and the backing signal.
         */
        removeEventListener(type, listener) {
            if (listeners.get(listener) !== type) return;
            listeners.delete(listener);
            removed += 1;
            controller.signal.removeEventListener(type, listener);
        },
    };
    return {
        signal,
        /** Count listener registrations observed by the spy.
         * @return {number} Number of listener registrations observed.
         */
        get added() { return added; },
        /** Count listener removals observed by the spy.
         * @return {number} Number of listener removals observed.
         */
        get removed() { return removed; },
        /** Count listeners still held by the backing signal.
         * @return {number} Number of listeners still registered.
         */
        get active() { return listeners.size; },
    };
}

/**
 * Build an isolated resource owner with fake images, timers, and fetch.
 * @param {ResourceFixtureOptions} options Optional device policy and injectable test callbacks.
 * @return {ResourceFixture} Owner plus deterministic dependencies and recorded events.
 */
function createFixture(options = {}) {
    const scheduler = createScheduler();
    const images = createImages();
    const events = [];
    const ownerController = options.ownerController || new AbortController();
    const owner = createLightboxResourceLifecycle({
        signal: options.ownerSignal || ownerController.signal,
        scheduler,
        mobile: options.mobile || false,
        deviceMemory: options.deviceMemory ?? null,
        idleMs: options.idleMs ?? 60000,
        createImage: images.createImage,
        decodeImage: options.decodeImage || (() => Promise.resolve()),
        fetchImpl: options.fetchImpl || (async (src, request) => {
            events.push({type: 'fetch', src, request});
            return responseFor([new Uint8Array([1, 2, 3])], 3);
        }),
        /**
         * Capture cache lifecycle events for assertions.
         * @param {Object<string,unknown>} event Bounded event emitted by the owner.
         * @return {void} Appends the event to fixture-local storage.
         */
        onCacheEvent: options.onCacheEvent || function (event) { events.push({type: 'cache', ...event}); },
        /**
         * Capture detached-image events for assertions.
         * @param {Object<string,unknown>} event Bounded event emitted by the owner.
         * @return {void} Appends the event to fixture-local storage.
         */
        onLoadEvent: options.onLoadEvent || function (event) { events.push({type: 'load', ...event}); },
    });
    return {owner, ownerController, scheduler, images, events};
}

/**
 * Create a small response stream with deterministic chunks and reader cleanup.
 * @param {Uint8Array[]} chunks Response byte chunks to return in order.
 * @param {number} total Declared response length.
 * @param {ReaderState} state Mutable reader observations written by the fake.
 * @return {FakeResponse} Fetch response with its controllable reader.
 */
function responseFor(chunks, total, state = {}) {
    let index = 0;
    const reader = {
        /**
         * Return one byte chunk or the stream completion marker.
         * @return {Promise<{done:boolean,value?:Uint8Array}>} Next controlled stream result.
         */
        async read() {
            if (index >= chunks.length) return {done: true};
            return {done: false, value: chunks[index++]};
        },
        /**
         * Record cancellation of the fake response reader.
         * @return {Promise<void>} Resolves after marking the reader cancelled.
         */
        async cancel() { state.cancelled = true; },
        /**
         * Record release of the fake response reader lock.
         * @return {void} Marks the lock as released.
         */
        releaseLock() { state.released = true; },
    };
    return {
        ok: true,
        headers: {get: (name) => name.toLowerCase() === 'content-length' ? String(total) : null},
        body: {getReader: () => reader},
        reader,
    };
}

/**
 * Capture one promise rejection name for concise cancellation assertions.
 * @param {Promise<unknown>} promise Promise expected to reject.
 * @return {Promise<string>} Rejection name or an empty string after fulfillment.
 */
async function rejectionName(promise) {
    try {
        await promise;
    } catch (error) {
        return error.name;
    }
    return '';
}

test('owner and caller abort listeners are balanced on setup abort, settlement, cancellation, and disposal', async () => {
    const alreadyAbortedController = new AbortController();
    alreadyAbortedController.abort();
    const alreadyAbortedSignal = createTrackedSignal(alreadyAbortedController);
    const stopped = createFixture({ownerController: alreadyAbortedController, ownerSignal: alreadyAbortedSignal.signal});
    assert.equal(stopped.owner.snapshot().disposed, true);
    assert.equal(stopped.images.images.length, 0);
    assert.deepEqual([alreadyAbortedSignal.added, alreadyAbortedSignal.removed, alreadyAbortedSignal.active], [1, 1, 0]);

    const ownerController = new AbortController();
    const ownerSignal = createTrackedSignal(ownerController);
    const f = createFixture({ownerController, ownerSignal: ownerSignal.signal});
    assert.deepEqual([ownerSignal.added, ownerSignal.removed, ownerSignal.active], [1, 0, 1]);

    const settledController = new AbortController();
    const settledSignal = createTrackedSignal(settledController);
    const settled = f.owner.preload('/approved/listener-settled.jpg', {signal: settledSignal.signal});
    f.images.images[0].finish();
    assert.equal((await settled).src, '/approved/listener-settled.jpg');
    assert.deepEqual([settledSignal.added, settledSignal.removed, settledSignal.active], [1, 1, 0]);

    const cancelledController = new AbortController();
    const cancelledSignal = createTrackedSignal(cancelledController);
    const cancelled = f.owner.preload('/approved/listener-cancelled.jpg', {signal: cancelledSignal.signal});
    cancelledController.abort();
    assert.equal(await cancelled, null);
    assert.deepEqual([cancelledSignal.added, cancelledSignal.removed, cancelledSignal.active], [1, 1, 0]);
    assert.equal(f.owner.snapshot().activeOperations, 0);

    f.owner.dispose();
    assert.deepEqual([ownerSignal.added, ownerSignal.removed, ownerSignal.active], [1, 1, 0]);
});

test('a cleared hidden timer callback cannot trim reopened cache or orphan the replacement timer', async () => {
    const f = createFixture();
    f.owner.setHidden(true, true);
    const staleTimer = [...f.scheduler.timers.values()][0];
    assert.equal(typeof staleTimer.callback, 'function');

    f.owner.clear();
    f.owner.setHidden(false, true);
    const reopened = f.owner.preload('/approved/reopened-cache.jpg');
    f.images.images[0].finish();
    assert.equal((await reopened).src, '/approved/reopened-cache.jpg');
    const pending = f.owner.preload('/approved/reopened-pending.jpg');

    f.owner.setHidden(true, true);
    assert.equal(f.owner.snapshot().hiddenCleanupScheduled, true);
    const replacementTimerIds = [...f.scheduler.timers.keys()];
    staleTimer.callback();

    assert.equal(f.owner.cacheStatus('/approved/reopened-cache.jpg'), 'cached', 'an obsolete timer cannot release reopened settled entries');
    assert.equal(f.owner.cacheStatus('/approved/reopened-pending.jpg'), 'pending', 'a stale timer cannot cancel newly owned work');
    assert.equal(f.owner.snapshot().hiddenCleanupScheduled, true, 'the replacement hidden timer remains owned');
    assert.deepEqual([...f.scheduler.timers.keys()], replacementTimerIds,
        'The stale callback cannot clear the new hidden or idle deadline timer.');
    f.owner.dispose();
    assert.equal(f.scheduler.timers.size, 0, 'terminal disposal still cancels the live replacement timer');
    assert.equal(await pending, null);
});

test('reentrant started observers cannot insert work after clear or terminal disposal', async () => {
    for (const action of ['clear', 'dispose']) {
        let owner;
        let lateOnload;
        const f = createFixture({
            /**
             * Retire the owner synchronously when detached work announces its start.
             * @param {ResourceDiagnosticEvent} event Started or settled load event.
             * @return {void} Clears or disposes the owning resource scope.
             */
            onLoadEvent(event) {
                if (event.name === 'started') {
                    lateOnload = f.images.images[0].onload;
                    owner[action]();
                }
            },
        });
        owner = f.owner;
        const preload = owner.preload(`/approved/reentrant-${action}.jpg`);
        assert.equal(await preload, null, `${action} cancels the preload which triggered the observer`);
        assert.equal(owner.cacheStatus(`/approved/reentrant-${action}.jpg`), null);
        assert.equal(owner.snapshot().activeOperations, 0);
        assert.deepEqual(f.events.filter((event) => event.name === 'inserted'), [], 'stale owner epochs do not publish cache insertion');
        lateOnload?.();
        await settlePromises();
        assert.equal(owner.cacheStatus(`/approved/reentrant-${action}.jpg`), null, 'late image completion cannot restore retired cache state');
    }
});

test('a foreground miss observer that disposes the owner prevents detached image creation', async () => {
    let owner;
    const f = createFixture();
    owner = f.owner;
    const load = owner.loadDecoded('/approved/reentrant-miss.jpg', {
        /**
         * Dispose the owner before the reported foreground miss starts work.
         * @param {string} result Bounded cache lookup result.
         * @param {string} src Exact source URL supplied to the lookup.
         * @return {void} Retires the owner on the cache-miss callback.
         */
        onCacheResult(result, src) {
            if (result === 'miss' && src === '/approved/reentrant-miss.jpg') owner.dispose();
        },
    });
    assert.equal(await rejectionName(load), 'AbortError');
    assert.equal(f.images.images.length, 0);
    assert.equal(owner.snapshot().disposed, true);
    assert.equal(owner.snapshot().activeOperations, 0);
    assert.equal(owner.cacheStatus('/approved/reentrant-miss.jpg'), null);
    assert.deepEqual(f.events.filter((event) => event.name === 'inserted'), [], 'disposing from miss observation prevents insertion diagnostics');
});

test('cache insertion diagnostics describe admitted entries and late completion cannot repopulate disposal', async () => {
    let owner;
    let lateOnload;
    const cacheEvents = [];
    const f = createFixture({
        /**
         * Retain the actual completion callback before insertion observers retire the owner.
         * @param {ResourceDiagnosticEvent} event Detached-load lifecycle event emitted by the owner.
         * @return {void} Saves the callback while the image operation is live.
         */
        onLoadEvent(event) {
            if (event.name === 'started') lateOnload = f.images.images[0].onload;
        },
        /**
         * Record an admitted entry and synchronously dispose its owner from the observer.
         * @param {ResourceDiagnosticEvent} event Cache lifecycle event emitted by the owner.
         * @return {void} Records the event and retires the owner after insertion.
         */
        onCacheEvent(event) {
            cacheEvents.push(event);
            if (event.name === 'inserted') owner.dispose();
        },
    });
    owner = f.owner;
    const preload = owner.preload('/approved/inserted-then-disposed.jpg');
    assert.equal(await preload, null);
    assert.deepEqual(cacheEvents.filter((event) => event.name === 'inserted'), [
        {name: 'inserted', src: '/approved/inserted-then-disposed.jpg', reason: 'preload'},
    ]);
    assert.equal(owner.snapshot().disposed, true);
    assert.equal(owner.snapshot().entries, 0);
    assert.equal(owner.snapshot().activeOperations, 0);
    lateOnload?.();
    await settlePromises();
    assert.equal(owner.cacheStatus('/approved/inserted-then-disposed.jpg'), null);
    assert.equal(cacheEvents.filter((event) => event.name === 'inserted').length, 1, 'retired work emits no second insertion event');
});

test('pending URL cache work reuses one promise and failed preview resolves null for foreground retry', async () => {
    const f = createFixture();
    const first = f.owner.preload('/authorized/preview-a.jpg');
    const reused = f.owner.preload('/authorized/preview-a.jpg');
    assert.equal(first, reused);
    assert.equal(f.images.images.length, 1);
    assert.equal(f.owner.cacheStatus('/authorized/preview-a.jpg'), 'pending');
    f.images.images[0].finish();
    const decoded = await first;
    assert.equal(f.owner.cacheStatus('/authorized/preview-a.jpg'), 'cached');
    assert.equal(f.owner.cacheResultFor(decoded), 'unknown');

    const failed = f.owner.preload('/authorized/broken-preview.jpg');
    f.images.images[1].fail();
    assert.equal(await failed, null);
    assert.equal(f.owner.cacheStatus('/authorized/broken-preview.jpg'), null,
        'A failed speculative source is removed so foreground retry can start cleanly.');
    const retry = f.owner.loadDecoded('/authorized/broken-preview.jpg');
    await settlePromises();
    assert.equal(f.images.images.length, 3, 'foreground use must retry the null cache sentinel');
    f.images.images[2].finish();
    const retried = await retry;
    assert.equal(f.owner.cacheResultFor(retried), 'miss');
    assert.deepEqual(f.images.urls, [
        '/authorized/preview-a.jpg',
        '/authorized/broken-preview.jpg',
        '/authorized/broken-preview.jpg',
    ]);
    f.owner.dispose();
});

test('decode rejection and zero-dimension images fail the cache entry and permit foreground retry', async () => {
    let rejectedDecodes = 0;
    const f = createFixture({
        decodeImage: image => {
            // Only the first preview attempt fails; the fresh foreground image is valid.
            if (image.src === '/authorized/decode-rejected.jpg' && rejectedDecodes++ === 0) {
                return Promise.reject(new Error('Image decoder rejected the response.'));
            }
            return Promise.resolve();
        },
    });

    const rejectedDecode = f.owner.preload('/authorized/decode-rejected.jpg');
    f.images.images[0].finish();
    assert.equal(await rejectedDecode, null, 'a rejected decoder must not become a reusable preview image');
    assert.equal(f.owner.cacheStatus('/authorized/decode-rejected.jpg'), null,
        'A failed decode does not retain an exhausted negative cache entry.');
    assert.equal(f.events.filter((event) => event.type === 'load' && event.src === '/authorized/decode-rejected.jpg' && event.name === 'completed').length, 0);
    assert.equal(f.events.filter((event) => event.type === 'load' && event.src === '/authorized/decode-rejected.jpg' && event.name === 'failed').length, 1);

    const rejectedRetry = f.owner.loadDecoded('/authorized/decode-rejected.jpg');
    await settlePromises();
    assert.equal(f.images.images.length, 2, 'foreground use must retry a decoder-rejected preview');
    f.images.images[1].finish();
    const retriedDecode = await rejectedRetry;
    assert.equal(retriedDecode.naturalWidth, 120);
    assert.equal(retriedDecode.naturalHeight, 80);
    assert.equal(f.owner.cacheResultFor(retriedDecode), 'miss');

    const zeroGeometry = f.owner.preload('/authorized/zero-dimensions.jpg');
    f.images.images[2].naturalWidth = 0;
    f.images.images[2].naturalHeight = 0;
    f.images.images[2].finish();
    assert.equal(await zeroGeometry, null, 'an image without decoded geometry must not be cached as successful');
    assert.equal(f.owner.cacheStatus('/authorized/zero-dimensions.jpg'), null,
        'A zero-dimension failure does not retain an exhausted negative cache entry.');
    assert.equal(f.events.filter((event) => event.type === 'load' && event.src === '/authorized/zero-dimensions.jpg' && event.name === 'completed').length, 0);
    assert.equal(f.events.filter((event) => event.type === 'load' && event.src === '/authorized/zero-dimensions.jpg' && event.name === 'failed').length, 1);

    const zeroRetry = f.owner.loadDecoded('/authorized/zero-dimensions.jpg');
    await settlePromises();
    assert.equal(f.images.images.length, 4, 'foreground use must retry a zero-dimension preview');
    f.images.images[3].finish();
    const retriedGeometry = await zeroRetry;
    assert.equal(retriedGeometry.naturalWidth, 120);
    assert.equal(retriedGeometry.naturalHeight, 80);
    assert.equal(f.owner.cacheResultFor(retriedGeometry), 'miss');
    f.owner.dispose();
});

test('desktop and mobile cache admission stays within entry limits while retaining admitted pending work', async () => {
    const desktop = createFixture();
    const smallPreview = {kind: 'preview', width: boundedPreviewDimensions.width,
        height: boundedPreviewDimensions.height};
    const desktopLoads = Array.from({length: 13}, (_, index) => desktop.owner.preload(`/approved/desktop-${index}.jpg`, smallPreview));
    assert.equal(desktop.owner.snapshot().entries, 12,
        'Speculative pending entries remain within the desktop count cap.');
    assert.equal(desktop.images.images.length, 12,
        'The thirteenth speculative request is deferred before network/decode work.');
    assert.equal(desktop.owner.cacheStatus('/approved/desktop-0.jpg'), 'pending');
    desktop.images.images[0].finish();
    await desktopLoads[0];
    assert.equal(desktop.owner.snapshot().entries, 12);
    assert.equal(desktop.owner.cacheStatus('/approved/desktop-0.jpg'), 'cached');
    assert.equal(desktop.owner.cacheStatus('/approved/desktop-1.jpg'), 'pending');
    assert.equal(await desktopLoads[12], null,
        'Over-cap speculation resolves as a deferred result.');
    desktop.owner.dispose();

    const lru = createFixture();
    const settledLoads = Array.from({length: 12}, (_, index) => lru.owner.preload(`/approved/lru-${index}.jpg`, smallPreview));
    for (let index = 0; index < settledLoads.length; index += 1) lru.images.images[index].finish();
    await Promise.all(settledLoads);
    await lru.owner.loadDecoded('/approved/lru-0.jpg');
    const thirteenth = lru.owner.preload('/approved/lru-12.jpg', smallPreview);
    lru.images.images[12].finish();
    await thirteenth;
    assert.equal(lru.owner.cacheStatus('/approved/lru-0.jpg'), 'cached', 'a cache touch makes that settled entry newest');
    assert.equal(lru.owner.cacheStatus('/approved/lru-1.jpg'), null, 'the oldest untouched settled entry is evicted');
    lru.owner.dispose();

    const mobile = createFixture({mobile: true});
    const mobileLoads = Array.from({length: 7}, (_, index) => mobile.owner.preload(`/approved/mobile-${index}.jpg`, smallPreview));
    mobile.images.images[0].finish();
    await mobileLoads[0];
    assert.equal(mobile.owner.snapshot().limit, 6);
    assert.equal(mobile.owner.snapshot().entries, 6);
    assert.equal(mobile.owner.cacheStatus('/approved/mobile-0.jpg'), 'cached');
    assert.equal(mobile.images.images.length, 6,
        'The mobile cache defers speculation beyond its smaller entry limit.');
    assert.equal(await mobileLoads[6], null);
    mobile.owner.dispose();
});

test('mandatory oversized foreground decode remains usable beyond the speculative cache budget', async () => {
    const f = createFixture();
    const src = '/authorized/mandatory-8k-full.jpg';
    const foreground = f.owner.loadDecoded(src, {
        kind: 'full',
        priority: 'high',
        width: oversizedFixtureDimensions.width,
        height: oversizedFixtureDimensions.height,
    });
    const image = f.images.images[0];
    image.naturalWidth = oversizedFixtureDimensions.width;
    image.naturalHeight = oversizedFixtureDimensions.height;
    image.finish();
    const decoded = await foreground;
    assert.equal(decoded, image,
        'The required foreground source resolves even when it cannot remain cached.');
    const snapshot = f.owner.snapshot();
    assert.ok(snapshot.peakEstimatedBytes > snapshot.budgetBytes,
        'The cache accounts for the mandatory image exceeding its speculative budget.');
    assert.equal(f.owner.cacheStatus(src), null,
        'An unpinned oversized result may be evicted after its foreground consumer receives it.');
    f.owner.dispose();
});

test('memory pressure evicts oversized speculation while retaining pinned presentation pixels', async () => {
    const f = createFixture();
    const displayedSrc = '/authorized/current-full.jpg';
    const displayedPromise = f.owner.loadDecoded(displayedSrc, {
        kind: 'full', width: 480, height: 320,
    });
    const displayed = f.images.images[0];
    displayed.naturalWidth = 480;
    displayed.naturalHeight = 320;
    displayed.finish();
    await displayedPromise;
    f.owner.setPresentationSources([{
        src: displayedSrc, kind: 'full', width: 480, height: 320,
    }]);

    const oneSurfaceBytes = f.owner.snapshot().estimatedPresentationBytes;
    f.owner.setPresentationSources([
        {src: displayedSrc, kind: 'full', width: 480, height: 320},
        {src: displayedSrc, kind: 'full', width: 480, height: 320},
    ]);
    assert.equal(f.owner.snapshot().presentationSurfaces, 2,
        'Two actual nodes may share a URL while retaining separate compositor surfaces.');
    assert.equal(f.owner.snapshot().estimatedPresentationBytes,
        oneSurfaceBytes + 480 * 320 * 4,
        'Each duplicate displayed surface receives its own 4 B/pixel reserve.');

    const speculativeSrc = '/authorized/speculative-8k-full.jpg';
    const speculation = f.owner.preload(speculativeSrc, {
        kind: 'full', priority: 'low',
        width: oversizedFixtureDimensions.width,
        height: oversizedFixtureDimensions.height,
    });
    assert.equal(await speculation, null,
        'Speculation larger than the total budget is deferred before a detached request starts.');
    assert.equal(f.images.images.length, 1,
        'Deferring oversized speculation avoids an unnecessary network/decode operation.');
    assert.equal(f.owner.cacheStatus(displayedSrc), 'cached',
        'Visible presentation sources remain pinned under cache pressure.');
    assert.equal(f.owner.cacheStatus(speculativeSrc), null,
        'An oversized speculative result cannot displace the visible photograph.');
    assert.ok(f.owner.snapshot().estimatedBytes <= f.owner.snapshot().budgetBytes);
    f.owner.dispose();
});

test('a ranked constrained window keeps both immediate previews when a large original cannot fit', async () => {
    const f = createFixture({mobile: true});
    const previews = ['/approved/next-preview.jpg', '/approved/reverse-preview.jpg'];
    const original = '/approved/near-budget-original.jpg';
    f.owner.setPreloadWindow([...previews, original]);
    const loading = previews.map(src => f.owner.preload(src, {
        kind: 'preview', ...nearestPreviewDimensions,
    }));
    for (const image of f.images.images) {
        image.naturalWidth = nearestPreviewDimensions.width;
        image.naturalHeight = nearestPreviewDimensions.height;
        image.finish();
    }
    await Promise.all(loading);

    const speculation = f.owner.preload(original, {
        kind: 'full', ...nearBudgetOriginalDimensions,
    });
    assert.deepEqual(f.images.urls, previews,
        'Speculation is deferred before a large original can displace a ranked preview.');
    assert.equal(await speculation, null);
    assert.ok(previews.every(src => f.owner.cacheStatus(src) === 'cached'));
    assert.ok(f.owner.snapshot().estimatedBytes <= f.owner.snapshot().budgetBytes);
    f.owner.dispose();
});

test('presentation lease retains a ready target until render ownership is handed off', async () => {
    const f = createFixture();
    const src = '/approved/prepared-full.jpg';
    const ready = f.owner.preload(src, {kind: 'full', width: 120, height: 80});
    f.images.images[0].finish();
    await ready;
    const release = f.owner.retainForPresentation(src);
    assert.equal(f.owner.snapshot().presentationLeaseSources, 1);
    f.scheduler.advance(60000);
    assert.equal(f.owner.cacheStatus(src), 'cached',
        'Idle cleanup must not evict a prepared target while the coordinator owns its lease.');
    release();
    release();
    assert.equal(f.owner.snapshot().presentationLeaseSources, 0,
        'Repeated release calls retire one exact-source lease.');
    f.scheduler.advance(60000);
    assert.equal(f.owner.cacheStatus(src), null,
        'The idempotent handoff release restores normal idle eviction.');

    const controller = new AbortController();
    const secondSrc = '/approved/aborted-presentation-lease.jpg';
    const second = f.owner.preload(secondSrc, {kind: 'preview', width: 120, height: 80});
    f.images.images[1].finish();
    await second;
    f.owner.retainForPresentation(secondSrc, controller.signal);
    assert.equal(f.owner.snapshot().presentationLeaseSources, 1);
    controller.abort();
    assert.equal(f.owner.snapshot().presentationLeaseSources, 0,
        'Caller abort releases the source lease immediately.');
    f.scheduler.advance(60000);
    assert.equal(f.owner.cacheStatus(secondSrc), null,
        'Aborting the navigation signal releases its presentation lease.');
    f.owner.dispose();
});

test('LRU touch refreshes idle age while hidden cleanup preserves displayed image nodes', async () => {
    const f = createFixture();
    const first = f.owner.preload('/approved/first.jpg', {kind: 'preview',
        width: boundedPreviewDimensions.width, height: boundedPreviewDimensions.height});
    const second = f.owner.preload('/approved/second.jpg', {kind: 'preview',
        width: boundedPreviewDimensions.width, height: boundedPreviewDimensions.height});
    f.images.images[0].finish();
    f.images.images[1].finish();
    const displayed = await first;
    await second;
    f.scheduler.advance(30000);
    assert.equal(await f.owner.loadDecoded('/approved/first.jpg'), displayed);
    f.scheduler.advance(30000);
    f.owner.setHidden(false, true);
    assert.equal(f.owner.cacheStatus('/approved/first.jpg'), 'cached', 'a cache hit refreshes last-used time');
    f.scheduler.advance(29999);
    f.owner.setHidden(false, true);
    assert.equal(f.owner.cacheStatus('/approved/first.jpg'), 'cached');
    f.owner.setHidden(true, true);
    assert.equal(f.owner.snapshot().hiddenCleanupScheduled, true);
    assert.equal(f.owner.snapshot().idleCleanupScheduled, true);
    assert.equal(f.scheduler.timers.size, 2,
        'One idle-age timer and one hidden-page cleanup timer are independently owned.');
    assert.deepEqual([...f.scheduler.timers.values()].map(timer => timer.delay).sort((a, b) => a - b),
        [1, 60000],
        'Idle expiry keeps its remaining visible age while hidden release owns a full bounded window.');
    f.owner.setHidden(false, true);
    assert.equal(f.owner.snapshot().hiddenCleanupScheduled, false,
        'Visible transition cancels the hidden-page cleanup timer.');
    assert.equal(f.owner.snapshot().idleCleanupScheduled, true,
        'Visible cache entries retain their own bounded idle-age release.');
    const pending = f.owner.preload('/approved/still-loading.jpg');
    f.owner.setHidden(true, true);
    f.scheduler.advance(19999);
    assert.equal(f.owner.cacheStatus('/approved/still-loading.jpg'), 'pending',
        'Unsettled work remains owned until its bounded load deadline.');
    f.scheduler.advance(1);
    assert.equal(await pending, null,
        'An unavailable speculative image settles through the bounded load deadline.');
    f.scheduler.advance(40000);
    assert.equal(f.owner.cacheStatus('/approved/first.jpg'), null);
    assert.equal(f.owner.cacheStatus('/approved/second.jpg'), null);
    assert.equal(f.owner.cacheStatus('/approved/still-loading.jpg'), null,
        'The hidden release drops settled failures after their load deadline.');
    assert.equal(displayed.src, '/approved/first.jpg', 'eviction must not detach an image already handed to presentation');
    assert.equal(displayed.removed, false);
    f.owner.dispose();
    assert.equal(await pending, null);
});

test('a pending decode outlives a short idle age and receives a full idle window after settlement', async () => {
    let finishDecode;
    const f = createFixture({idleMs: 10,
        decodeImage: () => new Promise(resolve => { finishDecode = resolve; })});
    const pending = f.owner.preload('/approved/slow-to-decode.jpg');
    f.images.images[0].finish();
    await settlePromises();
    f.scheduler.advance(15);
    assert.equal(f.owner.cacheStatus('/approved/slow-to-decode.jpg'), 'pending',
        'The short idle age cannot evict an active decode.');
    finishDecode();
    await pending;
    assert.equal(f.owner.cacheStatus('/approved/slow-to-decode.jpg'), 'cached');
    f.scheduler.advance(9);
    f.owner.sweep();
    assert.equal(f.owner.cacheStatus('/approved/slow-to-decode.jpg'), 'cached');
    f.scheduler.advance(1);
    f.owner.sweep();
    assert.equal(f.owner.cacheStatus('/approved/slow-to-decode.jpg'), null);
    f.owner.dispose();
});

test('clear cancels pending detached images, fences late completion, and leaves the owner reusable', async () => {
    const f = createFixture();
    const caller = new AbortController();
    const pending = f.owner.loadFresh('/authorized/pending.jpg', {signal: caller.signal});
    const image = f.images.images[0];
    const lateOnload = image.onload;
    f.owner.clear();
    assert.equal(image.removed, true);
    assert.equal(image.onload, null);
    assert.equal(image.onerror, null);
    assert.equal(image.fragmentAppends, 1,
        'A retired parentless IMG briefly enters a disconnected fragment to release native listeners.');
    assert.equal(image.fragmentRemovals, 1);
    assert.equal(image.parentNode, null, 'The retirement fragment stays disconnected after removal.');
    assert.equal(await rejectionName(pending), 'AbortError');
    lateOnload();
    await settlePromises();
    assert.equal(f.owner.snapshot().entries, 0, 'cleared work cannot reinsert a stale entry');

    const next = f.owner.preload('/authorized/reopened.jpg');
    f.images.images[1].finish();
    assert.equal((await next).src, '/authorized/reopened.jpg');
    assert.equal(f.images.images[1].removed, false,
        'A successfully decoded image retains its exact source.');
    assert.equal(f.images.images[1].fragmentAppends, 0,
        'Successful presentation-ready images are not retired through a fragment.');
    assert.equal(f.owner.snapshot().disposed, false);
    f.owner.dispose();
});

test('one shared foreground consumer can cancel without aborting another exact-URL consumer', async () => {
    const f = createFixture();
    const navigation = new AbortController();
    const source = '/approved/shared.jpg';
    const foreground = f.owner.loadDecoded(source, {signal: navigation.signal});
    const retainedConsumer = f.owner.loadDecoded(source);
    navigation.abort();
    assert.equal(await rejectionName(foreground), 'AbortError',
        'A stale navigation consumer settles as cancelled.');
    f.images.images[0].finish();
    assert.equal((await retainedConsumer).src, source,
        'The remaining exact-URL consumer keeps the shared decoded operation alive.');

    const preloadSignal = new AbortController();
    const oldPromise = f.owner.preload('/approved/reused-key.jpg', {signal: preloadSignal.signal});
    f.owner.clear();
    const replacement = f.owner.preload('/approved/reused-key.jpg');
    preloadSignal.abort();
    assert.equal(f.owner.cacheStatus('/approved/reused-key.jpg'), 'pending');
    assert.equal(await oldPromise, null);
    assert.equal(f.owner.cacheStatus('/approved/reused-key.jpg'), 'pending', 'late cancellation of an old entry cannot delete a newer same-key entry');
    f.images.images[2].finish();
    assert.equal((await replacement).src, '/approved/reused-key.jpg');
    f.owner.dispose();
});

test('rebasing releases only retired interests and preserves the adopted full transfer', async () => {
    const f = createFixture();
    const source = '/approved/adopted-original.jpg';
    const retired = new AbortController();
    const remaining = new AbortController();
    const originalOptions = {kind: 'full', ...boundedPreviewDimensions};
    f.owner.setPreloadWindow([source]);
    const oldInterest = f.owner.preload(source, {
        ...originalOptions, signal: retired.signal, priority: 'low',
    });
    const retainedInterest = f.owner.preload(source, {
        ...originalOptions, signal: remaining.signal,
    });

    f.owner.setPreloadWindow([]);
    retired.abort();
    assert.equal(await oldInterest, null,
        'The obsolete queue interest settles before the shared transfer finishes.');
    assert.equal(f.owner.snapshot().activeDetachedImageLoads, 1);
    assert.equal(f.owner.cacheStatus(source), 'pending');

    const foreground = f.owner.loadDecoded(source, {...originalOptions, priority: 'high'});
    remaining.abort();
    assert.equal(await retainedInterest, null);
    assert.equal(f.images.images[0].fetchPriority, 'high');
    assert.equal(f.owner.snapshot().activeDetachedImageLoads, 1,
        'Dropping speculation preserves the foreground consumer and its request.');
    assert.deepEqual(f.images.urls, [source], 'Phase handoff starts no duplicate request.');

    f.images.images[0].finish();
    assert.equal(await foreground, f.images.images[0]);
    assert.equal(f.owner.snapshot().activeOperations, 0);
    assert.equal(f.owner.cacheStatus(source), null,
        'An unpinned original outside the window is evicted after handoff.');
    f.owner.dispose();
});

test('a same-turn foreground request skips an abandoned speculative flight', async () => {
    const f = createFixture();
    const source = '/approved/abandoned-preview.jpg';
    const retired = new AbortController();
    const obsolete = f.owner.preload(source, {signal: retired.signal});
    retired.abort();
    assert.equal(f.owner.cacheStatus(source), null,
        'An aborted operation is unavailable before its continuation settles.');
    const foreground = f.owner.loadDecoded(source);
    assert.equal(f.owner.cacheStatus(source), 'pending');
    assert.equal(await obsolete, null);
    f.images.images[1].finish();
    assert.equal((await foreground).src, source);
    assert.equal(f.owner.snapshot().retries, 0,
        'An abandoned preload does not consume the new foreground attempt budget.');
    assert.deepEqual(f.images.urls, [source, source]);
    f.owner.dispose();
});

test('fullscreen adopts tracked preparation success/failure, mode abort, and shared timeout', async () => {
    const successful = createFixture();
    const successfulWait = trackedPreparationWaiter(successful.scheduler);
    const successfulOwner = new AbortController();
    const successfulLoad = successful.owner.loadTracked('/approved/adopted-full.jpg', {
        signal: successfulOwner.signal,
    }).then(() => true);
    await settlePromises();
    assert.equal(successful.images.images.length, 1);
    successful.images.images[0].finish();
    assert.equal(await successfulLoad, true);
    assert.equal(await successfulWait(successfulLoad, successfulOwner, new AbortController().signal), true);
    assert.equal(successfulOwner.signal.aborted, false,
        'A ready tracked original is reused without cancelling its owner.');
    assert.equal(successful.scheduler.timers.size, 0,
        'Successful adoption clears its shared wait timer.');
    successful.owner.dispose();

    const terminal = createFixture();
    const terminalWait = trackedPreparationWaiter(terminal.scheduler);
    const terminalOwner = new AbortController();
    assert.equal(await terminalWait(Promise.resolve(false), terminalOwner,
        new AbortController().signal), false);
    assert.equal(terminalOwner.signal.aborted, false,
        'A terminal active-quality failure must not abort or retry its completed owner.');
    assert.equal(terminal.scheduler.timers.size, 0,
        'Terminal failure clears the shared wait timer immediately.');
    terminal.owner.dispose();

    const modeAbort = createFixture();
    const modeAbortWait = trackedPreparationWaiter(modeAbort.scheduler);
    const oldOwner = new AbortController();
    const modeController = new AbortController();
    let completeOldPresentation;
    const oldPresentation = new Promise(resolve => { completeOldPresentation = resolve; });
    const modeReady = modeAbortWait(oldPresentation, oldOwner, modeController.signal);
    assert.equal(modeAbort.scheduler.timers.size, 1);
    modeController.abort();
    assert.equal(await modeReady, false);
    assert.equal(oldOwner.signal.aborted, false,
        'Leaving fullscreen releases only the mode consumer, preserving shared tracked work.');
    assert.equal(modeAbort.scheduler.timers.size, 0,
        'Mode cancellation clears its own deadline timer.');
    completeOldPresentation(false);
    await settlePromises();
    modeAbort.owner.dispose();

    let resolveRead;
    let signalFetchStarted;
    const fetchStarted = new Promise(resolve => { signalFetchStarted = resolve; });
    const timedOut = createFixture({fetchImpl: async () => ({
        ok: true,
        headers: {get: () => '1'},
        body: {getReader: () => ({
            read: () => {
                signalFetchStarted();
                return new Promise(resolve => { resolveRead = resolve; });
            },
            cancel: () => {
                resolveRead?.({done: true});
                return Promise.resolve();
            },
            releaseLock: () => {},
        })},
    })});
    const timeoutWait = trackedPreparationWaiter(timedOut.scheduler);
    const timeoutOwner = new AbortController();
    const activeFetch = timedOut.owner.loadTracked('/approved/slow-active-full.jpg', {
        signal: timeoutOwner.signal,
    }).then(() => true, () => false);
    await fetchStarted;
    await settlePromises();
    assert.equal(typeof resolveRead, 'function', 'Tracked fetch must be waiting on its owned reader.');
    const deadline = timeoutWait(activeFetch, timeoutOwner, new AbortController().signal);
    assert.ok([...timedOut.scheduler.timers.values()].some(timer =>
        timer.delay === LIGHTBOX_SHARED_LOAD_DEADLINE_MILLISECONDS));
    timedOut.scheduler.advance(LIGHTBOX_SHARED_LOAD_DEADLINE_MILLISECONDS);
    assert.equal(await deadline, false);
    assert.equal(await activeFetch, false);
    assert.equal(timeoutOwner.signal.aborted, true,
        'The shared deadline cancels the legacy tracked owner that did not settle.');
    assert.equal(timedOut.owner.snapshot().activeOperations, 0,
        'A deadline-aborted tracked request releases its owner operation.');
    assert.equal(timedOut.scheduler.timers.size, 0,
        'Timeout clears both the adoption timer and tracked request deadline.');
    timedOut.owner.dispose();
});

test('tracked Fetch reports progress and decodes the exact response without a second URL load', async () => {
    const responseState = {};
    let fetched;
    const f = createFixture({
        fetchImpl: async (src, request) => {
            fetched = {src, request};
            return responseFor([new Uint8Array([1, 2]), new Uint8Array([3])], 3, responseState);
        },
        /**
         * Throw to prove optional cache diagnostics cannot interrupt a resource load.
         * @param {ResourceDiagnosticEvent} event Cache lifecycle event supplied by the owner.
         * @return {void} Raises the fixture-only observer error.
         */
        onCacheEvent(event) { throw new Error('optional cache diagnostics'); },
        /**
         * Throw to prove optional load diagnostics cannot interrupt a resource load.
         * @param {ResourceDiagnosticEvent} event Load lifecycle event supplied by the owner.
         * @return {void} Raises the fixture-only observer error.
         */
        onLoadEvent(event) { throw new Error('optional load diagnostics'); },
    });
    const progress = [];
    const load = f.owner.loadTracked('/approved/active-full.jpg', {
        priority: 'high',
        /**
         * Record byte progress and throw to verify observer isolation.
         * @param {number} loaded Received response bytes.
         * @param {number} total Declared response bytes when known.
         * @return {void} Records progress then raises a fixture-only observer error.
         */
        onProgress(loaded, total) {
            progress.push([loaded, total]);
            throw new Error('optional progress display');
        },
    });
    assert.equal(fetched.src, '/approved/active-full.jpg', 'quality Fetch starts in the initiating input task');
    assert.equal(fetched.src, '/approved/active-full.jpg');
    assert.equal(fetched.request.credentials, 'same-origin');
    assert.equal(fetched.request.cache, 'default');
    await settlePromises();
    assert.equal(f.owner.snapshot().activeTrackedLoads, 1);
    assert.equal(f.owner.snapshot().activeFetchTransfers, 0, 'the byte transfer has finished before detached decoding starts');
    assert.equal(f.owner.snapshot().activeDetachedImageLoads, 1, 'the Image node is counted separately from its tracked request');
    assert.match(f.images.urls[0], /^blob:/);
    const detached = f.images.images[0];
    detached.getAttribute = () => detached.src;
    detached.finish();
    const image = await load;
    assert.equal(f.owner.sourceFor(image), '/approved/active-full.jpg');
    assert.deepEqual(progress, [[0, 3], [2, 3], [3, 3], [3, 3]]);
    assert.equal(responseState.released, true);
    assert.equal(f.owner.snapshot().activeTrackedLoads, 0);
    assert.equal(f.owner.snapshot().activeDetachedImageLoads, 0);
    assert.deepEqual(f.images.urls, [image.src]);
    f.owner.dispose();
});

test('foreground joins a tracked preload and replays its bytes while readiness waits for decode', async () => {
    const src = '/approved/shared-full.jpg';
    let finishTransfer;
    const remainder = new Promise(resolve => { finishTransfer = resolve; });
    let requests = 0;
    let reads = 0;
    const f = createFixture({fetchImpl: async () => {
        requests += 1;
        return {
            ok: true,
            headers: {get: (name) => name === 'Content-Length' ? '4' : null},
            body: {getReader: () => ({
                read: () => {
                    reads += 1;
                    if (reads === 1) return Promise.resolve({value: new Uint8Array(2)});
                    if (reads === 2) return remainder;
                    return Promise.resolve({done: true});
                },
                cancel: () => finishTransfer({done: true}),
                releaseLock: () => {},
            })},
        };
    }});
    const background = new AbortController();
    const samples = [];
    try {
        f.owner.setPreloadWindow([src]);
        const preload = f.owner.preload(src, {
            signal: background.signal, kind: 'full', width: 800, height: 600, priority: 'low',
            onProgress: () => {},
        });
        await settlePromises();
        assert.equal(f.owner.cacheStatus(src), 'pending');
        const foreground = f.owner.loadDecoded(src, {
            priority: 'high', onProgress: (loaded, total) => samples.push([loaded, total]),
        });
        assert.deepEqual(samples, [[2, 4]]);
        background.abort();
        assert.equal(await preload, null);
        assert.equal(requests, 1);

        finishTransfer({value: new Uint8Array(2)});
        await settlePromises();
        assert.deepEqual(f.owner.transferStatus(src), {loaded: 4, total: 4, complete: true, failed: false});
        assert.equal(f.owner.cacheStatus(src), 'pending');
        f.images.images[0].finish();
        assert.equal(await foreground, f.images.images[0]);
        assert.equal(f.owner.cacheStatus(src), 'cached');
        assert.equal(requests, 1);
        f.owner.setPreloadWindow([]);
        assert.equal(f.owner.cacheStatus(src), null);
    } finally {
        f.owner.dispose();
    }
});

test('HTTP warming skips a non-cacheable speculative body and preserves its foreground decode fallback', async () => {
    const source = '/approved/oversized-hdr.jpg';
    const requests = [];
    let cancelled = 0;
    const f = createFixture({fetchImpl: async (src) => {
        requests.push(src);
        const response = responseFor([new Uint8Array(4)], 4);
        response.headers = {get: (name) => ({
            'Cache-Control': 'private, no-store, max-age=0',
            'Content-Length': '4',
            'Content-Type': 'image/jpeg',
        })[name] || null};
        response.body.cancel = async () => { cancelled += 1; };
        return response;
    }});
    const options = {kind: 'full', width: 8064, height: 6048, onProgress: () => {}};
    try {
        f.owner.setPreloadWindow([source]);
        assert.equal(await f.owner.preload(source, {...options, allowHttpWarm: true}), null);
        assert.equal(cancelled, 1, 'Speculation declines the no-store body at headers');
        assert.equal(f.owner.cacheStatus(source), null);
        assert.equal(f.owner.snapshot().estimatedBytes, 0);
        assert.deepEqual(f.images.urls, []);

        const foreground = f.owner.loadDecoded(source, options);
        await settlePromises();
        assert.equal(f.images.images.length, 1);
        assert.match(f.images.images[0].src, /^blob:/);
        const image = f.images.images[0];
        image.getAttribute = () => image.src;
        image.finish();
        assert.equal(f.owner.sourceFor(await foreground), source);
        assert.deepEqual(requests, [source, source]);
        assert.equal(cancelled, 1);
    } finally {
        f.owner.dispose();
    }
});

test('bounded encoded originals are decoded from retained bytes and release their working URL on eviction', async () => {
    const source = '/approved/warmed-hdr.jpg';
    const oversized = '/approved/excessive-response.jpg';
    const bytes = new Uint8Array([0xff, 0xd8, 0xff, 0xd9]);
    // Type: number. Units: bytes. Scope: one metadata-only fixture response.
    // Consumers: speculative admission. Rationale: exceed the encoded allowance without allocating the body.
    const oversizedLength = 32 * 1024 * 1024;
    const requests = [];
    let cancelled = 0;
    const f = createFixture({fetchImpl: async (src) => {
        requests.push(src);
        const total = src === oversized ? oversizedLength : bytes.length;
        const response = responseFor([bytes], total);
        response.headers = {get: (name) => ({
            'Cache-Control': 'private, max-age=60',
            'Content-Length': String(total),
            'Content-Type': 'image/jpeg',
        })[name] || null};
        response.body.cancel = async () => { cancelled += 1; };
        return response;
    }});
    const options = {kind: 'full', width: 8064, height: 6048, allowHttpWarm: true};
    try {
        f.owner.setPreloadWindow([source, oversized]);
        assert.equal(await f.owner.preload(oversized, options), null);
        assert.equal(cancelled, 1, 'An oversized speculative body is declined at headers');
        assert.equal(await f.owner.preload(source, options), null);
        assert.equal(f.owner.cacheStatus(source), null, 'Encoded readiness preserves the decoded readiness distinction');
        assert.equal(f.owner.snapshot().preloadedEncodedBytes, bytes.length);
        const foreground = f.owner.loadDecoded(source, options);
        await settlePromises();
        assert.deepEqual(requests, [oversized, source], 'Foreground must consume the retained body without a new URL request');
        const [node] = f.images.images;
        node.getAttribute = () => node.src;
        node.finish();
        assert.equal(await foreground, node);
        assert.equal(f.owner.sourceFor(node), source);
        assert.equal(f.owner.snapshot().preloadedEncodedBytes, 0);
        assert.equal(f.owner.snapshot().reusableResponseBytes, bytes.length);
        const opened = await fetch(node.src);
        assert.deepEqual(new Uint8Array(await opened.arrayBuffer()), bytes, 'A reusable image keeps the exact authorized bytes available');
        f.owner.setPreloadWindow([]);
        assert.equal(f.owner.snapshot().reusableResponseBytes, 0);
        await assert.rejects(() => fetch(node.src), 'Retiring the node releases its object URL');
    } finally {
        f.owner.dispose();
    }
});

test('tracked Fetch excludes compressed Content-Length from decoded chunk progress', async () => {
    const f = createFixture({fetchImpl: async () => {
        const response = responseFor([new Uint8Array(2), new Uint8Array(4)], 3);
        response.headers = {get: (name) => name === 'Content-Encoding' ? 'gzip' : '3'};
        return response;
    }});
    const samples = [];
    try {
        const load = f.owner.loadTracked('/approved/compressed-full.jpg', {
            onProgress: (loaded, total) => samples.push([loaded, total]),
        });
        await settlePromises();
        assert.deepEqual(samples, [[0, 0], [2, 0], [6, 0], [6, 6]]);
        f.images.images[0].finish();
        await load;
    } finally {
        f.owner.dispose();
    }
});

test('clear and terminal dispose cancel tracked Fetch readers before a detached Image can start', async () => {
    let readPending;
    let fetchSignal;
    const readerState = {};
    const f = createFixture({fetchImpl: async (src, request) => {
        fetchSignal = request.signal;
        const response = responseFor([], 5, readerState);
        response.reader.read = () => new Promise((resolve) => { readPending = resolve; });
        response.reader.cancel = async () => {
            readerState.cancelled = true;
            readPending?.({done: true});
        };
        return response;
    }});
    const load = f.owner.loadTracked('/approved/slow-full.jpg');
    await settlePromises();
    assert.equal(typeof readPending, 'function');
    f.owner.clear();
    assert.equal(fetchSignal.aborted, true);
    assert.equal(readerState.cancelled, true);
    readPending({done: true});
    assert.equal(await rejectionName(load), 'AbortError');
    assert.equal(f.images.images.length, 0, 'cancelled transfer cannot start late image decode');
    assert.equal(f.owner.snapshot().activeOperations, 0);

    const next = f.owner.loadTracked('/approved/terminal-full.jpg');
    await settlePromises();
    const nextSignal = fetchSignal;
    f.ownerController.abort();
    assert.equal(nextSignal.aborted, true);
    assert.equal(await rejectionName(next), 'AbortError');
    assert.equal(f.owner.snapshot().disposed, true);
    assert.equal(f.owner.snapshot().activeOperations, 0);
    assert.equal(f.images.images.length, 0);
    f.owner.dispose();
});

test('snapshot is copied and frozen, while clear remains distinct from terminal dispose', async () => {
    const f = createFixture();
    const load = f.owner.preload('/approved/snapshot.jpg');
    const snapshot = f.owner.snapshot();
    assert.equal(Object.isFrozen(snapshot), true);
    assert.equal(snapshot.pending, 1);
    assert.equal('cache' in snapshot, false);
    assert.equal('activeOperationsSet' in snapshot, false);
    f.owner.clear();
    assert.equal(await load, null, 'a cancelled preload settles with the established null sentinel');
    assert.equal(f.owner.snapshot().disposed, false);
    assert.equal(f.owner.hasCached('/approved/snapshot.jpg'), false);
    f.owner.dispose();
    f.owner.dispose();
    assert.equal(f.owner.snapshot().disposed, true);
    assert.equal(f.owner.snapshot().activeOperations, 0);
});

/**
 * Start a controllable manifest-sized Fetch response with a short pending tail.
 * @param {Record<string,string>} headers Response policy and optional Content-Length.
 * @param {number|null} [deviceMemory=null] Optional deterministic browser memory hint in GiB.
 * @returns {{fixture:ResourceFixture, requests:Array<{src:string,signal:AbortSignal}>, body:ReadableStreamDefaultController<Uint8Array>[]}} Stream controls and observed request ownership.
 */
function manualOriginalFixture(headers, deviceMemory = null) {
    const requests = [];
    const body = [];
    const fixture = createFixture({deviceMemory, fetchImpl: async (src, options) => {
        requests.push({src, signal: options.signal});
        return new Response(new ReadableStream({
            start: stream => {
                body.push(stream);
                options.signal.addEventListener('abort', () => {
                    try {
                        stream.error(new DOMException('Canceled test transfer', 'AbortError'));
                    } catch {
                        // A response may already be closed when its last consumer leaves.
                    }
                }, {once: true});
            },
        }), {headers});
    }});
    return {fixture, requests, body};
}

// Type: integer. Units: bytes. Scope: professional original transfer fixture.
// Consumers: manifest allowance and retained-tail regression. Rationale: compare
// an original twice the historical encoded limit against the same short tail.
const professionalOriginalBytes = 48 * 1024 * 1024;
// Type: integer dimensions. Units: pixels. Scope: professional original fixture.
// Consumers: adaptive workload planning. Rationale: model 48 Mpx independently of transfer size.
const professionalOriginalDimensions = Object.freeze({width: 8000, height: 6000});

test('a known 48 MiB original can finish its adjacent tail on a capable desktop', async () => {
    const {fixture: f, requests, body} = manualOriginalFixture({
        'Content-Length': String(professionalOriginalBytes), 'Cache-Control': 'private, max-age=60',
    }, 8);
    const first = '/authorized/professional-original.jpg';
    const next = '/authorized/selected-professional-original.jpg';
    const previous = new AbortController();
    const options = {kind: 'full', ...professionalOriginalDimensions, onProgress: () => {}};
    const firstSource = {src: first, kind: 'full', ...professionalOriginalDimensions, encodedBytes: professionalOriginalBytes};
    const nextSource = {...firstSource, src: next};
    try {
        f.owner.setPreloadWindow([next], [firstSource, nextSource]);
        const request = f.owner.loadDecoded(first, {...options, signal: previous.signal});
        const canceled = assert.rejects(request, {name: 'AbortError'});
        await settlePromises();
        body[0].enqueue(new Uint8Array(professionalOriginalBytes - 1));
        await settlePromises();
        assert.equal(f.owner.transferStatus(first).loaded, professionalOriginalBytes - 1);
        f.owner.setPreloadWindow([first], [nextSource, firstSource]);
        f.owner.prioritizeManualOriginal(next, [first], first);
        previous.abort();
        await canceled;
        assert.equal(requests[0].signal.aborted, false, 'The planned 48 MiB body retains its active request.');
        body[0].enqueue(new Uint8Array(1));
        body[0].close();
        await settlePromises();
        assert.equal(f.owner.snapshot().preloadedEncodedBytes, professionalOriginalBytes);
        assert.equal(f.images.images.length, 0, 'An unselected tail never starts native decode.');
    } finally {
        f.owner.dispose();
    }
});

test('known workload grows across sparse windows and separates encoded size from pixel cost', () => {
    const f = createFixture({deviceMemory: 8});
    const first = {src: '/authorized/current.jpg', kind: 'full', width: 4032, height: 3024,
        encodedBytes: professionalOriginalBytes / 16};
    const next = {src: '/authorized/neighbor.jpg', kind: 'full', ...professionalOriginalDimensions,
        encodedBytes: professionalOriginalBytes};
    try {
        f.owner.setWorkload([first]);
        const small = f.owner.snapshot().budgetBytes;
        f.owner.setWorkload([first, {...next, width: first.width, height: first.height}]);
        const largerBody = f.owner.snapshot().budgetBytes;
        f.owner.setWorkload([first, next]);
        const largerPixels = f.owner.snapshot().budgetBytes;
        assert.ok(small < largerBody && largerBody < largerPixels);
        assert.equal(f.owner.snapshot().estimatedBytes, 0, 'Planning capacity allocates no image data.');
        f.owner.setWorkload([next, first]);
        assert.equal(f.owner.snapshot().budgetBytes, largerPixels, 'An identical window does not thrash on reversal.');
        f.owner.setWorkload([first]);
        assert.equal(f.owner.snapshot().budgetBytes, small, 'A materially smaller window releases its higher allowance.');
    } finally {
        f.owner.dispose();
    }
});

test('device ceilings limit huge manifests and malformed planning data retains the legacy fallback', () => {
    const sources = ['/current.jpg', '/next.jpg', '/previous.jpg'].map(src => ({src, kind: 'full',
        width: professionalOriginalDimensions.width * 4, height: professionalOriginalDimensions.height * 4,
        encodedBytes: professionalOriginalBytes * 2}));
    const profiles = [{deviceMemory: 1}, {deviceMemory: 2}, {deviceMemory: 4}, {}, {deviceMemory: 8}];
    let previous = 0;
    for (const profile of profiles) {
        const f = createFixture(profile);
        try {
            const fallback = f.owner.snapshot().budgetBytes;
            f.owner.setWorkload([{src: sources[0].src, kind: 'full', width: Number.NaN, height: -1,
                encodedBytes: Number.POSITIVE_INFINITY}]);
            assert.equal(f.owner.snapshot().budgetBytes, fallback);
            f.owner.setWorkload(sources);
            const {budgetBytes, budgetCeilingBytes} = f.owner.snapshot();
            assert.ok(budgetBytes > previous);
            assert.equal(budgetBytes, budgetCeilingBytes);
            previous = budgetBytes;
            f.owner.clear();
            assert.equal(f.owner.snapshot().budgetBytes, fallback);
        } finally {
            f.owner.dispose();
        }
    }
    assert.equal(previous, 2 * 1024 ** 3, 'The highest supported profile is bounded to 2 GiB.');
});

test('an oversized actual stream cannot use a valid manifest to bypass speculative admission', async () => {
    const {fixture: f, body} = manualOriginalFixture({'Content-Length': '8', 'Cache-Control': 'private, max-age=60'});
    const src = '/authorized/incorrect-response.jpg';
    const descriptor = {src, kind: 'full', ...boundedPreviewDimensions, encodedBytes: 8};
    try {
        f.owner.setPreloadWindow([src], [descriptor]);
        const resource = f.owner.preload(src, descriptor);
        await settlePromises();
        body[0].enqueue(new Uint8Array(7));
        await settlePromises();
        assert.equal(f.owner.snapshot().bufferedBytes, 7);
        assert.equal(f.owner.snapshot().estimatedBytes, f.owner.snapshot().estimatedDecodedBytes + 7);
        body[0].enqueue(new Uint8Array(2));
        assert.equal(await resource, null);
        await settlePromises();
        assert.equal(f.images.images.length, 0);
        assert.equal(f.owner.snapshot().bufferedBytes, 0);
        assert.equal(f.owner.snapshot().preloadedEncodedBytes, 0);
    } finally {
        f.owner.dispose();
    }
});

test('a relinquished foreground stream cannot keep its foreground buffer allowance', async () => {
    const {fixture: f, requests, body} = manualOriginalFixture({
        'Content-Length': String(professionalOriginalBytes), 'Cache-Control': 'private, max-age=60',
    }, 1);
    const src = '/authorized/relinquished-large-original.jpg';
    const foreground = new AbortController();
    const options = {kind: 'full', ...boundedPreviewDimensions};
    try {
        const request = f.owner.loadDecoded(src, {...options, onProgress: () => {}, signal: foreground.signal});
        const rejected = assert.rejects(request, {name: 'AbortError'});
        await settlePromises();
        const speculative = f.owner.preload(src, options);
        foreground.abort();
        await rejected;
        assert.equal(await speculative, null);
        assert.equal(requests[0].signal.aborted, true);
        assert.equal(body.length, 1, 'No new speculative request replaces the retired transfer.');
        assert.equal(f.owner.snapshot().bufferedBytes, 0);
    } finally {
        f.owner.dispose();
    }
});

// Type: integer dimensions. Units: pixels. Scope: one large native composition pair.
// Consumers: shared presentation admission fixture. Rationale: two 100 Mpx
// decoded images fit under 2 GiB until a second native surface is requested.
const compositionLimitDimensions = Object.freeze({width: 10000, height: 10000});

test('two ready originals skip a fade that would cross the absolute composition ceiling', async () => {
    const f = createFixture({deviceMemory: 8});
    const [first, next] = ['/first-large.jpg', '/next-large.jpg'].map(src => ({src, kind: 'full', ...compositionLimitDimensions}));
    try {
        f.owner.setPreloadWindow([next.src], [first, next]);
        const loadFirst = f.owner.loadDecoded(first.src, first);
        const showFirst = f.owner.retainForPresentation(first.src);
        Object.assign(f.images.images[0], {naturalWidth: first.width, naturalHeight: first.height});
        f.images.images[0].finish();
        await loadFirst;
        f.owner.setPresentationSources([first]);
        showFirst();
        const loadNext = f.owner.preload(next.src, next);
        Object.assign(f.images.images[1], {naturalWidth: next.width, naturalHeight: next.height});
        f.images.images[1].finish();
        assert.ok(await loadNext);
        assert.equal(f.owner.canCompose(next), false, 'The fade would add another 400 MB surface.');
        assert.equal(f.owner.canCompose(next, first.src), true, 'An atomic stage replacement fits.');
        f.owner.setPresentationSources([next]);
        assert.ok(f.owner.snapshot().estimatedBytes <= f.owner.snapshot().budgetCeilingBytes);
        assert.equal(f.owner.snapshot().presentationSurfaces, 1);
    } finally {
        f.owner.dispose();
    }
});

// Type: integer dimensions. Units: pixels. Scope: unequal-size native presentation fixture.
// Consumers: immediate replacement and foreground reservation regressions.
// Rationale: exercise the observed difference between removing a compositor surface and retiring its decoded source.
const unequalPresentationDimensions = [{width: 8000, height: 10000}, {width: 13800, height: 10000}];

test('a single-stage swap reclaims the outgoing image before recording its resource peak', async () => {
    const f = createFixture({deviceMemory: 8});
    const [first, next] = unequalPresentationDimensions.map((size, index) => ({
        src: `/large-${index}.jpg`, kind: 'full', ...size,
    }));
    try {
        f.owner.setPreloadWindow([next.src], [first, next]);
        const showFirst = f.owner.retainForPresentation(first.src);
        const loadFirst = f.owner.loadDecoded(first.src, first);
        Object.assign(f.images.images[0], {naturalWidth: first.width, naturalHeight: first.height});
        f.images.images[0].finish();
        await loadFirst;
        f.owner.setPresentationSources([first]);
        const loadNext = f.owner.loadDecoded(next.src, next);
        Object.assign(f.images.images[1], {naturalWidth: next.width, naturalHeight: next.height});
        f.images.images[1].finish();
        await loadNext;
        assert.equal(f.owner.canCompose(next, first.src), false);
        assert.equal(f.owner.canPresentAlone(next), false, 'An independently leased outgoing source still consumes memory.');
        showFirst();
        assert.equal(f.owner.canPresentAlone(next), true, 'An unleased outgoing source can be reclaimed during the swap.');
        f.owner.setPresentationSources([next]);
        const snapshot = f.owner.snapshot();
        assert.ok(snapshot.peakEstimatedBytes <= snapshot.budgetCeilingBytes);
        assert.equal(f.owner.cacheStatus(first.src), null);
    } finally {
        f.owner.dispose();
    }
});

test('foreground reservations that cannot coexist with the current image fail before starting decode', async () => {
    const f = createFixture({deviceMemory: 8});
    const first = {src: '/huge-presented.jpg', kind: 'full', ...unequalPresentationDimensions[1]};
    const next = {src: '/huge-requested.jpg', kind: 'full', ...compositionLimitDimensions};
    try {
        f.owner.setPreloadWindow([next.src], [first, next]);
        f.owner.setPresentationSources([first]);
        await assert.rejects(f.owner.loadDecoded(next.src, next), /resource budget/);
        assert.equal(f.images.images.length, 0, 'No native image was allocated for an inadmissible reservation.');
        const snapshot = f.owner.snapshot();
        assert.ok(snapshot.peakEstimatedBytes <= snapshot.budgetCeilingBytes);
        assert.equal(snapshot.presentationSurfaces, 1);
    } finally {
        f.owner.dispose();
    }
});

for (const outcome of ['installed', 'canceled']) {
    test(`manual reversal keeps an encoded tail until the newest decode is ${outcome}`, async () => {
        const {fixture: f, requests, body} = manualOriginalFixture({
            'Content-Length': '8', 'Cache-Control': 'private, max-age=60',
        });
        const first = '/authorized/reversal-original.jpg';
        const next = '/authorized/current-original.jpg';
        const previous = new AbortController();
        const options = {kind: 'full', ...boundedPreviewDimensions, onProgress: () => {}};
        try {
            f.owner.setPreloadWindow([next]);
            const original = f.owner.loadDecoded(first, {...options, signal: previous.signal});
            const canceled = assert.rejects(original, {name: 'AbortError'});
            await settlePromises();
            body[0].enqueue(new Uint8Array(7));
            await settlePromises();
            assert.equal(f.owner.transferStatus(first).loaded, 7);

            f.owner.prioritizeManualOriginal(next, [first]);
            previous.abort();
            await canceled;
            f.owner.setPreloadWindow([first]);
            assert.equal(requests[0].signal.aborted, false, 'The same adjacent response survives navigation.');
            assert.equal(f.owner.hasFinishingOriginal(), true);
            body[0].enqueue(new Uint8Array(1));
            body[0].close();
            await settlePromises();
            assert.equal(f.owner.snapshot().preloadedEncodedBytes, 8);
            assert.equal(f.owner.hasFinishingOriginal(), false);
            assert.equal(f.images.images.length, 0, 'Unselected encoded work does not start native decode.');

            f.owner.prioritizeManualOriginal(first, [next]);
            const comeback = new AbortController();
            const returning = f.owner.loadDecoded(first, {...options, signal: comeback.signal});
            await settlePromises();
            assert.equal(f.owner.snapshot().activeDetachedImageLoads, 1);
            if (outcome === 'canceled') {
                const canceledDecode = assert.rejects(returning, {name: 'AbortError'});
                comeback.abort();
                await canceledDecode;
                await settlePromises();
                assert.equal(f.owner.snapshot().activeDetachedImageLoads, 0,
                    'A replacement decode cannot inherit the last transfer’s ownership.');
            } else {
                f.images.images[0].getAttribute = () => f.images.images[0].src;
                f.images.images[0].finish();
                assert.equal(f.owner.sourceFor(await returning), first);
            }
            assert.deepEqual(requests.map(request => request.src), [first]);
            assert.equal(f.owner.snapshot().preloadedEncodedBytes, 0);
        } finally {
            f.owner.dispose();
        }
    });
}

test('manual selection preempts a long competitor and adopts the exact active URL on reversal', async () => {
    const {fixture: f, requests, body} = manualOriginalFixture({
        'Content-Length': '8', 'Cache-Control': 'private, max-age=60',
    });
    const background = '/authorized/long-speculation.jpg';
    const current = '/authorized/foreground.jpg';
    const queue = new AbortController();
    const options = {kind: 'full', ...boundedPreviewDimensions, onProgress: () => {}};
    try {
        f.owner.setPreloadWindow([background, current]);
        const competing = f.owner.preload(background, {...options, signal: queue.signal, priority: 'low'});
        await settlePromises();
        body[0].enqueue(new Uint8Array(1));
        await settlePromises();
        f.owner.prioritizeManualOriginal(current, [background]);
        assert.equal(requests[0].signal.aborted, true);
        assert.equal(await competing, null);
        assert.equal(await f.owner.preload(background, options), null, 'The same selection cannot restart its preempted preload.');
        const replacement = f.owner.preload(current, {...options, signal: queue.signal, priority: 'low'});
        const release = f.owner.prioritizeManualOriginal(current, [background]);
        const selected = f.owner.loadDecoded(current, options);
        release();
        queue.abort();
        assert.equal(await replacement, null);
        assert.deepEqual(requests.map(request => request.src), [background, current]);
        body[1].enqueue(new Uint8Array(8));
        body[1].close();
        await settlePromises();
        f.images.images[0].getAttribute = () => f.images.images[0].src;
        f.images.images[0].finish();
        assert.equal(f.owner.sourceFor(await selected), current);
    } finally {
        f.owner.dispose();
    }
});

for (const [label, headers, relevant] of [
    ['unknown length', {'Cache-Control': 'private, max-age=60'}, true],
    ['no-store', {'Content-Length': '8', 'Cache-Control': 'private, no-store, max-age=60'}, true],
    ['vary star', {'Content-Length': '8', 'Cache-Control': 'private, max-age=60', Vary: '*'}, true],
    ['expired', {'Content-Length': '8', 'Cache-Control': 'private, max-age=60', Age: '60'}, true],
    ['stale response date', {'Content-Length': '8', 'Cache-Control': 'private, max-age=60',
        Date: 'Thu, 01 Jan 1970 00:00:00 GMT'}, true],
    ['outside the next window', {'Content-Length': '8', 'Cache-Control': 'private, max-age=60'}, false],
]) {
    test(`manual handoff releases ${label} rather than retaining it`, async () => {
        const {fixture: f, requests, body} = manualOriginalFixture(headers);
        const first = '/authorized/retired-original.jpg';
        const next = '/authorized/new-original.jpg';
        const previous = new AbortController();
        const options = {kind: 'full', ...boundedPreviewDimensions, onProgress: () => {}};
        try {
            const original = f.owner.loadDecoded(first, {...options, signal: previous.signal});
            const canceled = assert.rejects(original, {name: 'AbortError'});
            await settlePromises();
            body[0].enqueue(new Uint8Array(7));
            await settlePromises();
            f.owner.prioritizeManualOriginal(next, relevant ? [first] : []);
            previous.abort();
            await canceled;
            await settlePromises();
            assert.equal(requests[0].signal.aborted, true);
            assert.equal(f.owner.hasFinishingOriginal(), false);
            assert.equal(f.owner.snapshot().preloadedEncodedBytes, 0);
            assert.equal(f.owner.snapshot().activeFetchTransfers, 0);
        } finally {
            f.owner.dispose();
        }
    });
}

for (const state of ['streaming', 'decoding']) {
    test(`reselecting a non-cacheable original during ${state} preserves its existing request`, async () => {
        const {fixture: f, requests, body} = manualOriginalFixture({'Cache-Control': 'private, no-store'});
        const source = '/authorized/same-target-original.jpg';
        const old = new AbortController();
        const next = new AbortController();
        const options = {kind: 'full', ...boundedPreviewDimensions, onProgress: () => {}};
        try {
            f.owner.prioritizeManualOriginal(source);
            const first = f.owner.loadDecoded(source, {...options, signal: old.signal});
            const canceled = assert.rejects(first, {name: 'AbortError'});
            await settlePromises();
            body[0].enqueue(new Uint8Array(2));
            if (state === 'decoding') body[0].close();
            await settlePromises();
            assert.equal(f.owner.transferStatus(source).complete, state === 'decoding');
            const release = f.owner.prioritizeManualOriginal(source);
            old.abort();
            const newest = f.owner.loadDecoded(source, {...options, signal: next.signal});
            release();
            await canceled;
            assert.equal(requests.length, 1);
            assert.equal(requests[0].signal.aborted, false);
            if (state === 'streaming') {
                body[0].enqueue(new Uint8Array(1));
                body[0].close();
            }
            await settlePromises();
            f.images.images[0].getAttribute = () => f.images.images[0].src;
            f.images.images[0].finish();
            assert.equal(f.owner.sourceFor(await newest), source);
            assert.equal(f.owner.snapshot().preloadedEncodedBytes, 0);
        } finally {
            f.owner.dispose();
        }
    });
}

test('an expensive abandoned foreground does not restart speculatively on the next selection', async () => {
    const {fixture: f, requests, body} = manualOriginalFixture({
        'Content-Length': '8', 'Cache-Control': 'private, max-age=60',
    });
    const first = '/authorized/abandoned-partial.jpg';
    const next = '/authorized/new-manual-original.jpg';
    const previous = new AbortController();
    const options = {kind: 'full', ...boundedPreviewDimensions, onProgress: () => {}};
    try {
        const load = f.owner.loadDecoded(first, {...options, signal: previous.signal});
        const canceled = assert.rejects(load, {name: 'AbortError'});
        await settlePromises();
        body[0].enqueue(new Uint8Array(2));
        await settlePromises();
        f.owner.prioritizeManualOriginal(next, [first], first);
        previous.abort();
        await canceled;
        assert.equal(await f.owner.preload(first, options), null);
        assert.equal(requests.length, 1, 'Speculation does not immediately reopen the retired partial body.');

        f.owner.prioritizeManualOriginal(first, [next]);
        const resumed = f.owner.loadDecoded(first, options);
        assert.equal(requests.length, 2, 'A real return can immediately fetch the selected original.');
        await settlePromises();
        body[1].enqueue(new Uint8Array(8));
        body[1].close();
        await settlePromises();
        f.images.images[0].getAttribute = () => f.images.images[0].src;
        f.images.images[0].finish();
        assert.equal(f.owner.sourceFor(await resumed), first);
    } finally {
        f.owner.dispose();
    }
});
