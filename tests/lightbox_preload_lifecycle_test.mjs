/**
 * Project: PHP Gallery
 * Purpose: Verify the production nearby-preview lifecycle and viewer integration seam.
 * Responsibilities:
 *   - Exercise queue generations, bounded work and cancellation.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_preload_lifecycle_test.mjs
 * Module Type: Test Script
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Last Updated:
 *   2026-09-20
 */

/** Runtime contracts for the production nearby-preview lifecycle and its viewer seam. */
import assert from 'node:assert/strict';
import {getEventListeners} from 'node:events';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';
import vm from 'node:vm';
import {createLightboxPreloadLifecycle} from '../public/assets/gallery-modules/lightbox-preload-lifecycle.js';
import {createLightboxResourceLifecycle} from '../public/assets/gallery-modules/lightbox-resource-lifecycle.js';

/**
 * Type: number. Units: concurrent previews. Scope: preload lifecycle fixture.
 * Consumers: fixture() default and runtime concurrency-change scenario.
 * Rationale: exercise a deterministic two-slot starting capacity.
 * Purpose: provide a stable baseline for queue and connection-policy scenarios.
 */
const FIXTURE_DEFAULT_PRELOAD_CONCURRENCY = 2;

/** @typedef {function():void} ScheduledCallback */

/**
 * @typedef {Object} ScheduledItem
 * @property {ScheduledCallback} callback Scheduled work retained by the fixture clock.
 * @property {number|{timeout:number}} delay Timeout duration or idle timeout options.
 */

/**
 * @typedef {Object} SchedulerFixture
 * @property {Map<number,ScheduledItem>} pending Work not yet dispatched by the clock.
 * @property {string[]} cancelled Scheduler kinds cancelled by the lifecycle.
 * @property {function(ScheduledCallback,number|{timeout:number}):number} [requestIdleCallback] Idle scheduling boundary.
 * @property {function(number):void} [cancelIdleCallback] Idle cancellation boundary.
 * @property {function(ScheduledCallback,number):number} setTimeout Timeout scheduling boundary.
 * @property {function(number):void} clearTimeout Timeout cancellation boundary.
 * @property {function():void} run Dispatch and remove the oldest pending callback.
 * @property {function():ScheduledCallback} nextCallback Read the oldest callback without consuming its ticket.
 */

/** @typedef {function(string,{signal:AbortSignal},string):Promise<unknown>} PreloadCallback */
/** @typedef {function(unknown,string):void} PreloadErrorCallback */
/** @typedef {function(unknown):void} PromiseSettler */

/**
 * @typedef {Object} PreloadFixtureOptions
 * @property {boolean} [idle=true] Whether idle callback scheduling is available.
 * @property {number} [limit=FIXTURE_DEFAULT_PRELOAD_CONCURRENCY] Concurrent preview limit.
 * @property {boolean} [settleOnAbort=true] Whether abort settles pending mock loads.
 * @property {PreloadCallback} [preload] Image loader supplied by an individual scenario.
 * @property {PreloadErrorCallback} [onError] Diagnostic handler supplied by an individual scenario.
 */

/**
 * @typedef {Object} PreloadFixture
 * @property {AbortController} owner Abort authority for the lifecycle.
 * @property {SchedulerFixture} scheduler Deterministic work scheduler.
 * @property {Array<{src:string,signal:AbortSignal,reason:string,resolve:PromiseSettler,reject:PromiseSettler}>} calls Controllable image load records.
 * @property {{limit:number}} policy Mutable concurrency read by the lifecycle.
 * @property {ReturnType<typeof createLightboxPreloadLifecycle>} queue Production queue instance.
 */

/** Controlled idle/timeout scheduling, including callbacks dispatched before cancellation.
 *
 * @param {boolean} [idle=true] Whether to expose requestIdleCallback scheduling; defaults to true.
 * @returns {SchedulerFixture} Scheduler functions and observable pending work.
 */
function schedulerFixture(idle = true) {
    let sequence = 0;
    const pending = new Map();
    const cancelled = [];
    const schedule = (callback, delay) => {
        const handle = sequence++;
        pending.set(handle, {callback, delay});
        return handle;
    };
    const cancel = (kind, handle) => {
        cancelled.push(kind);
        pending.delete(handle);
    };
    return {
        pending, cancelled,
        ...(idle ? {
            requestIdleCallback: schedule,
            cancelIdleCallback: handle => cancel('idle', handle),
        } : {}),
        setTimeout: schedule,
        clearTimeout: handle => cancel('timeout', handle),
        /** Run and remove the oldest pending scheduled callback.
         * @returns {void} Dispatches the callback and removes its ticket.
         */
        run() {
            const [handle, item] = pending.entries().next().value;
            pending.delete(handle);
            item.callback();
        },
        /** Return the oldest pending callback without consuming its ticket.
         * @returns {ScheduledCallback} Callback retained by the oldest ticket.
         */
        nextCallback() { return pending.values().next().value.callback; },
    };
}

/**
 * Drain the fixture's queued promise continuations without wall-clock delay.
 * @returns {Promise<void>} Resolves after the microtask turns complete.
 */
async function settle() {
    for (let index = 0; index < 8; index += 1) await Promise.resolve();
}

/**
 * Create queue, scheduler, and controllable image work for one lifecycle scenario.
 * @param {PreloadFixtureOptions} [options] Fixture settings; defaults to an empty options object.
 * @returns {PreloadFixture} Controllable lifecycle state.
 */
function fixture(options = {}) {
    const {idle = true, limit = FIXTURE_DEFAULT_PRELOAD_CONCURRENCY, settleOnAbort = true, preload, onError} = options;
    const owner = new AbortController();
    const scheduler = schedulerFixture(idle);
    const calls = [];
    const policy = {limit, foregroundBusy: false};
    const queue = createLightboxPreloadLifecycle({
        signal: owner.signal, scheduler, concurrency: () => policy.limit, onError,
        canStartOriginal: () => !policy.foregroundBusy,
        preload: preload || ((src, {signal, kind, priority}, reason) => new Promise((resolve, reject) => {
            const call = {src, signal, kind, priority, reason,
                resolve: finish(resolve), reject: finish(reject)};
            /** Wrap settlement to detach the abort listener before resolving or rejecting.
             * @param {PromiseSettler} callback Promise settlement callback.
             * @returns {PromiseSettler} Wrapped settlement callback.
             */
            function finish(callback) {
                return value => {
                    signal.removeEventListener('abort', onAbort);
                    callback(value);
                };
            }
            /** Settle this image load when its owner signal aborts.
             * @returns {void} Resolve the pending load with the fixture's cancelled value.
             */
            function onAbort() { call.resolve(null); }
            if (settleOnAbort) signal.addEventListener('abort', onAbort, {once: true});
            calls.push(call);
        })),
    });
    return {owner, scheduler, calls, policy, queue};
}

test('foreground preparation gates originals while nearby previews keep their slots', async () => {
    const f = fixture();
    f.policy.foregroundBusy = true;
    try {
        f.queue.rebase([
            {src: 'next-full', kind: 'full', priority: 1},
            {src: 'previous-full', kind: 'full', priority: 0},
            {src: 'next-preview', kind: 'preview', priority: 2},
        ]);
        f.scheduler.run();
        assert.deepEqual(f.calls.map(call => call.src), ['next-preview']);
        assert.equal(f.queue.hasPending('next-preview'), true);
        assert.equal(f.queue.hasPending('next-full'), true);
        f.calls[0].resolve({});
        await settle();
        f.scheduler.run();
        assert.equal(f.queue.snapshot().active, 0);
        assert.equal(f.queue.hasPending('next-preview'), false);
        assert.equal(f.queue.hasPending('next-full'), true);
        f.policy.foregroundBusy = false;
        f.queue.resume();
        f.scheduler.run();
        assert.deepEqual(f.calls.map(call => call.src), ['next-preview', 'next-full']);
        f.calls[1].resolve({});
        await settle();
        f.scheduler.run();
        assert.deepEqual(f.calls.map(call => call.src), ['next-preview', 'next-full', 'previous-full']);
        assert.equal(f.queue.hasPending('next-full'), false);
        f.queue.reset();
        assert.equal(f.queue.hasPending('previous-full'), false);
    } finally {
        f.owner.abort();
        await settle();
    }
});

for (const idle of [true, false]) {
    test(`FIFO, deduplication, bounded concurrency, and ${idle ? 'idle' : 'timeout'} scheduling`, async () => {
        const f = fixture({idle});
        assert.equal(f.scheduler.pending.size, 0, 'initialization must not schedule work');
        assert.equal(getEventListeners(f.owner.signal, 'abort').length, 1);
        for (const src of ['a', 'b', 'a', 'c', 'd']) f.queue.enqueue(src, 'adjacent-preview');
        assert.equal(f.queue.snapshot().queued, 4);
        assert.equal(f.queue.snapshot().queuedSources, 4);
        assert.equal(f.scheduler.pending.size, 1);
        assert.deepEqual(f.scheduler.pending.values().next().value.delay, idle ? {timeout: 350} : 80);
        f.scheduler.run();
        assert.deepEqual(f.calls.map(call => call.src), ['a', 'b']);
        assert.equal(f.queue.snapshot().active, 2);
        f.calls[0].resolve({});
        f.calls[1].resolve({});
        await settle();
        assert.equal(f.scheduler.pending.size, 1, 'settlements must coalesce scheduling');
        f.scheduler.run();
        assert.deepEqual(f.calls.map(call => call.src), ['a', 'b', 'c', 'd']);
        assert.ok(f.calls.every(call => call.reason === 'adjacent-preview'));
        f.queue.reset();
        await settle();
        assert.equal(f.queue.snapshot().active, 0);
        assert.equal(f.scheduler.pending.size, 0);
        f.queue.enqueue('e');
        f.queue.reset();
        assert.equal(f.scheduler.cancelled.at(-1), idle ? 'idle' : 'timeout');
        f.queue.dispose();
        assert.equal(getEventListeners(f.owner.signal, 'abort').length, 0);
    });
}

test('soft reset preserves running previews, drops queued neighbors, and uses one generation authority', async () => {
    const f = fixture({limit: 1});
    f.queue.enqueue('running');
    f.queue.enqueue('old-neighbor');
    f.scheduler.run();
    const signal = f.queue.signal;
    const oldGeneration = f.queue.generation;
    f.queue.reset({abortActive: false});
    assert.equal(f.queue.signal, signal);
    assert.equal(signal.aborted, false);
    assert.equal(f.queue.generation, oldGeneration + 1);
    f.queue.enqueue('new-neighbor', 'stale', oldGeneration);
    f.queue.enqueue('new-neighbor', 'fresh', f.queue.generation);
    f.scheduler.run();
    assert.equal(f.calls.length, 1, 'old running requests still consume a slot');
    f.calls[0].resolve({});
    await settle();
    f.scheduler.run();
    assert.deepEqual(f.calls.map(call => call.src), ['running', 'new-neighbor']);
    assert.equal(f.calls[1].reason, 'fresh');
    f.queue.dispose();
    await settle();
});

test('working-set rebase retains relevant in-flight work, cancels stale neighbors, and prioritizes full targets', async () => {
    const f = fixture({limit: 2});
    f.queue.enqueue('/authorized/kept-preview', 'old-window');
    f.queue.enqueue('/authorized/obsolete-preview', 'old-window');
    f.queue.enqueue('/authorized/dropped-preview', 'old-window');
    f.scheduler.run();
    const retained = f.calls[0];
    const obsolete = f.calls[1];

    f.queue.rebase([
        {src: '/authorized/kept-preview', kind: 'preview', priority: 0,
            reason: 'overlapping-window'},
        {src: '/authorized/next-full.jpg', kind: 'full', priority: 100,
            reason: 'likely-next'},
        {src: '/authorized/previous-full.jpg', kind: 'full', priority: 80,
            reason: 'previous'},
    ]);
    assert.equal(retained.signal.aborted, false,
        'An in-flight URL still inside the rebased window keeps its owner.');
    assert.equal(obsolete.signal.aborted, true,
        'A stale speculative URL outside the rebased window is cancelled.');
    assert.equal(f.queue.snapshot().queued, 2,
        'Old queued work is replaced by the current bounded working set.');

    await settle();
    f.scheduler.run();
    assert.equal(f.calls[2].src, '/authorized/next-full.jpg');
    assert.equal(f.calls[2].kind, 'full');
    assert.equal(f.calls[2].priority, 'high');
    assert.equal(f.calls.some(call => call.src === '/authorized/dropped-preview'), false);

    f.queue.dispose();
    await settle();
});

test('a stalled speculative original keeps the other slot available for previews', async () => {
    const f = fixture();
    f.queue.rebase([
        {src: 'next-full', kind: 'full', priority: 100},
        {src: 'reverse-full', kind: 'full', priority: 80},
        {src: 'next-preview', kind: 'preview', priority: 0},
        {src: 'reverse-preview', kind: 'preview', priority: 0},
    ]);
    f.scheduler.run();
    assert.deepEqual(f.calls.map(call => call.src), ['next-full', 'next-preview']);

    f.calls[1].resolve({});
    await settle();
    f.scheduler.run();
    assert.deepEqual(f.calls.map(call => call.src), [
        'next-full', 'next-preview', 'reverse-preview',
    ], 'Preview work can keep using its slot while the original is pending.');

    f.calls[0].resolve({});
    await settle();
    f.scheduler.run();
    assert.equal(f.calls[3].src, 'reverse-full',
        'Settlement releases the original slot without changing total capacity.');
    f.queue.dispose();
    await settle();
    assert.equal(f.queue.snapshot().active, 0);
});

test('hard reset cancels active and immediate preview signals; late settlement cannot exceed the limit', async () => {
    const f = fixture({limit: 1, settleOnAbort: false});
    const immediatePreviewSignal = f.queue.signal;
    f.queue.enqueue('old');
    f.scheduler.run();
    f.queue.reset();
    assert.equal(immediatePreviewSignal.aborted, true);
    assert.notEqual(f.queue.signal, immediatePreviewSignal);
    assert.equal(f.queue.signal.aborted, false);
    f.queue.enqueue('reopened');
    f.scheduler.run();
    assert.equal(f.calls.length, 1);
    f.calls[0].resolve(null);
    await settle();
    f.scheduler.run();
    assert.equal(f.calls[1].src, 'reopened');
    assert.equal(f.queue.snapshot().active, 1);
    f.calls[1].resolve({});
    await settle();
    assert.equal(f.queue.snapshot().active, 0);
    f.queue.dispose();
});

test('cancelled callbacks cannot drain a new generation or clear its scheduled handle', async () => {
    const f = fixture();
    f.queue.enqueue('old');
    const lateDrain = f.scheduler.nextCallback();
    f.queue.reset();
    f.queue.enqueue('new');
    lateDrain();
    assert.equal(f.calls.length, 0);
    assert.equal(f.queue.snapshot().scheduled, true);
    assert.equal(f.scheduler.pending.size, 1);
    f.scheduler.run();
    assert.equal(f.calls[0].src, 'new');
    f.queue.dispose();
    await settle();
});

test('sync throws, throwing diagnostics, and rejected promises do not strand slots or neighbors', async () => {
    const started = [];
    const errors = [];
    const f = fixture({limit: 1,
        /** Return a resolved mock load for resources that do not trigger a scenario branch.
         * @param {string} src Resource URL being decoded.
         * @returns {Promise<null>} Resolved mock value; selected cases throw or reject explicitly.
         */
        preload(src) {
            started.push(src);
            if (src === 'throw') throw new Error('decode setup');
            if (src === 'reject') return Promise.reject(new Error('decode failed'));
            return Promise.resolve(null);
        },
        /** Record the failed source and deliberately throw to test error isolation.
         * @param {unknown} error Rejected value reported by the production queue.
         * @param {string} src Resource URL whose preload failed.
         * @returns {void} Records the source before raising the diagnostic failure.
         */
        onError(error, src) { errors.push(src); throw new Error('diagnostics failed'); },
    });
    for (const src of ['throw', 'reject', 'success']) f.queue.enqueue(src);
    f.scheduler.run();
    assert.deepEqual(started, ['throw', 'reject']);
    await settle();
    f.scheduler.run();
    await settle();
    assert.deepEqual(started, ['throw', 'reject', 'success']);
    assert.deepEqual(errors, ['throw']);
    assert.equal(f.queue.snapshot().active, 0);
    assert.equal(f.scheduler.pending.size, 0);
    f.queue.dispose();
});

test('connection concurrency is read at drain time', async () => {
    const f = fixture();
    for (const src of ['a', 'b', 'c']) f.queue.enqueue(src);
    f.policy.limit = 1;
    f.scheduler.run();
    assert.equal(f.calls.length, 1);
    f.policy.limit = FIXTURE_DEFAULT_PRELOAD_CONCURRENCY;
    f.calls[0].resolve({});
    await settle();
    f.scheduler.run();
    assert.equal(f.calls.length, 3);
    f.queue.dispose();
    await settle();
});

test('owner abort and explicit disposal are terminal and idempotent', async () => {
    const f = fixture();
    f.queue.enqueue('active');
    f.scheduler.run();
    f.queue.enqueue('queued');
    const lateDrain = f.scheduler.nextCallback();
    f.owner.abort();
    const retiredGeneration = f.queue.generation;
    f.queue.dispose();
    f.queue.reset();
    f.queue.enqueue('must-not-start');
    lateDrain();
    await settle();
    assert.equal(f.calls.length, 1);
    assert.equal(f.calls[0].signal.aborted, true);
    assert.equal(f.queue.generation, retiredGeneration);
    assert.deepEqual(f.queue.snapshot(), {queued: 0, queuedSources: 0, active: 0,
        generation: retiredGeneration, scheduled: false, disposed: true});
    assert.equal(getEventListeners(f.owner.signal, 'abort').length, 0);
});

test('already-aborted setup cannot register work or retain an owner listener', () => {
    const owner = new AbortController();
    owner.abort();
    const scheduler = schedulerFixture();
    const queue = createLightboxPreloadLifecycle({signal: owner.signal, scheduler,
        concurrency: () => 2, preload: () => assert.fail('retired setup started work')});
    queue.enqueue('a');
    assert.equal(queue.signal.aborted, true);
    assert.equal(queue.snapshot().disposed, true);
    assert.equal(scheduler.pending.size, 0);
    assert.equal(getEventListeners(owner.signal, 'abort').length, 0);
});

test('repeated close/reopen and fragment replacement leave no scheduler or owner listeners behind', async () => {
    for (let index = 0; index < 30; index += 1) {
        const old = fixture({settleOnAbort: false});
        old.queue.enqueue('before-close');
        old.scheduler.run();
        old.queue.reset();
        old.queue.enqueue('after-reopen');
        const lateDrain = old.scheduler.nextCallback();
        old.owner.abort();
        const replacement = fixture();
        replacement.queue.enqueue('replacement-fragment');
        old.calls[0].resolve(null);
        lateDrain();
        await settle();
        assert.equal(old.queue.snapshot().active, 0);
        assert.equal(old.scheduler.pending.size, 0);
        assert.equal(getEventListeners(old.owner.signal, 'abort').length, 0);
        assert.equal(old.calls.length, 1);
        assert.equal(replacement.queue.snapshot().queued, 1);
        replacement.scheduler.run();
        assert.equal(replacement.calls[0].src, 'replacement-fragment');
        replacement.queue.dispose();
        await settle();
        assert.equal(replacement.scheduler.pending.size, 0);
        assert.equal(getEventListeners(replacement.owner.signal, 'abort').length, 0);
    }
});

const viewerSource = readFileSync(new URL('../public/assets/gallery-modules/lightbox.js', import.meta.url), 'utf8');
/**
 * Extract one named viewer declaration from the unmodified production source.
 * @param {string} name Closure function name expected by the fixture.
 * @returns {string} Complete extracted declaration.
 * @throws {AssertionError} When the production source no longer contains the seam.
 */
function productionFunction(name) {
    const match = viewerSource.match(new RegExp(`^(?:    )?function ${name}\\([^]*?^(?:    )?}`, 'm'));
    assert.ok(match, `Missing production viewer seam: ${name}`);
    return match[0];
}

for (const renderer of ['progressive', 'responsive']) {
    test(`${renderer} viewer rebases preview-first and fullscreen full-source windows`, () => {
        const cards = Array.from({length: 9}, (_, index) => ({
            dataset: {
                previewSrc: `/authorized/photo-${index}/preview.jpg`,
                fullSrc: `/authorized/photo-${index}/original.jpg`,
                fullBytes: String(index + 1),
            },
        }));
        const rebases = [];
        const cacheWindows = [];
        const workloads = [];
        const decoded = new Set();
        const policy = {fullRequired: false};
        const context = vm.createContext({
            cards,
            document: {hidden: false, body: {dataset: {publicThumbnailRenderingMode: renderer}}},
            navigator: {connection: {effectiveType: '4g', saveData: false}},
            isMobileTouchDevice: false,
            lightboxHdrOutput: {matches: false},
            lightboxPreviewPreloadRadius: 4,
            lightboxFullPreloadRadius: 1,
            lightboxNearestPreviewPriority: 2,
            lightboxPreloadDirection: 1,
            lightboxNavigation: {generation: 17},
            overlay: {hidden: false},
            lightboxNeedsFullSource: () => policy.fullRequired,
            isManualLightboxFullscreen: () => policy.fullRequired,
            syncLightboxAdjacentProgress: () => {},
            lightboxSlideshowActive: false,
            normalizeLightboxIndex: index => ((index % cards.length) + cards.length) % cards.length,
            lightboxWindowForIndex: index => ({offset: Math.floor(index / 4) * 4}),
            lightboxQualityCandidatesForCard: card => [
                {src: card.dataset.previewSrc, width: 120, height: 80},
                {src: card.dataset.fullSrc, width: 1200, height: 800},
            ],
            fetchLightboxWindowAround: async () => true,
            isCurrentLightboxImageRequest: () => true,
            preloadedSources: new Set(),
            lightboxResources: {setPreloadWindow: (sources, workload) => {
                cacheWindows.push(sources);
                workloads.push(workload);
            }, setWorkload: workload => workloads.push(workload),
                cacheStatus: source => decoded.has(source) ? 'cached' : null},
            lightboxPreloads: {rebase: items => rebases.push(items)},
        });
        const declarations = [
            'lightboxPreviewSource',
            'currentLightboxConnection', 'shouldLimitLightboxPreloading',
            'lightboxActivePreviewPreloadRadius', 'lightboxActiveFullPreloadRadius',
            'preloadAdjacentImages',
        ].map(productionFunction).join('\n');
        vm.runInContext(declarations, context);

        vm.runInContext('preloadAdjacentImages(4, false);', context);
        const ordinary = JSON.parse(JSON.stringify(rebases.at(-1)));
        assert.equal(ordinary.length, 8);
        assert.ok(ordinary.every(item => item.kind === 'preview'),
            'Ordinary browsing keeps the neighboring window preview-first.');
        assert.equal(ordinary[0].src, '/authorized/photo-5/preview.jpg',
            'The likely next preview leads the direction-ordered window.');
        assert.deepEqual(JSON.parse(JSON.stringify(cacheWindows.at(-1))),
            ordinary.map(item => item.src));
        assert.ok(workloads.at(-1).every(item => item.kind === 'preview'),
            'Windowed browsing excludes originals from the known working set.');

        policy.fullRequired = true;
        vm.runInContext('preloadAdjacentImages(4, false);', context);
        const fullscreen = JSON.parse(JSON.stringify(rebases.at(-1)));
        assert.equal(fullscreen.filter(item => item.kind === 'full').length, 2,
            'Manual fullscreen warms only previous and next full originals.');
        assert.deepEqual(fullscreen.slice(0, 2).map(item => item.src), [
            '/authorized/photo-5/preview.jpg',
            '/authorized/photo-3/preview.jpg',
        ], 'Both immediate previews lead the fullscreen queue.');
        assert.equal(fullscreen[2].src, '/authorized/photo-5/original.jpg',
            'The likely next original follows the immediate previews.');
        assert.equal(fullscreen[3].src, '/authorized/photo-3/original.jpg',
            'The reverse original still outranks distant previews.');
        assert.deepEqual(JSON.parse(JSON.stringify(cacheWindows.at(-1))),
            fullscreen.map(item => item.src),
            'Memory retention uses the same rank as the preload queue.');
        assert.equal(workloads.at(-1)[0].encodedBytes, 5,
            'The selected original leads the workload with its own indexed bytes.');

        context.navigator.connection.saveData = true;
        vm.runInContext('preloadAdjacentImages(4, false);', context);
        const constrained = JSON.parse(JSON.stringify(rebases.at(-1)));
        assert.equal(constrained.length, 2,
            'Save-Data constrains the preview radius and suppresses speculative originals.');
        assert.ok(constrained.every(item => item.kind === 'preview'));

        context.navigator.connection.saveData = false;
        context.navigator.connection.effectiveType = '3g';
        decoded.add('/authorized/photo-3/original.jpg');
        vm.runInContext('preloadAdjacentImages(4, false);', context);
        assert.equal(rebases.at(-1).length, 4,
            'Slow mobile networks use two preview neighbors per direction.');
        assert.ok(rebases.at(-1).every(item => item.kind === 'preview'));
        assert.ok(cacheWindows.at(-1).includes('/authorized/photo-3/original.jpg'),
            'Slow-network policy keeps an existing ready neighbor without queuing an original transfer');

        context.navigator.connection.effectiveType = '4g';
        vm.runInContext('lightboxPreloadDirection = -1;', context);
        vm.runInContext('preloadAdjacentImages(4, false);', context);
        const reversed = JSON.parse(JSON.stringify(rebases.at(-1)));
        assert.deepEqual(reversed.slice(0, 2).map(item => item.src), [
            '/authorized/photo-3/preview.jpg',
            '/authorized/photo-5/preview.jpg',
        ], 'Reversing direction changes preview priority.');
        assert.equal(reversed[2].src, '/authorized/photo-3/original.jpg',
            'Reversing direction changes original priority.');
        const sparseNeighbor = cards[3];
        delete cards[3];
        const rebaseCount = rebases.length;
        vm.runInContext('preloadAdjacentImages(4, false, true);', context);
        assert.ok(!workloads.at(-1).some(item => item.src === sparseNeighbor.dataset.fullSrc));
        assert.equal(rebases.length, rebaseCount, 'Updating the plan before handoff leaves interests in place.');
        cards[3] = sparseNeighbor;
        vm.runInContext('preloadAdjacentImages(4, false);', context);
        assert.ok(workloads.at(-1).some(item => item.src === sparseNeighbor.dataset.fullSrc && item.encodedBytes === 4),
            'A merged metadata window contributes its authorized original and bytes.');
    });
}
