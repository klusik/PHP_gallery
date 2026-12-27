/**
 * Project: PHP Gallery
 * Purpose: Own the nearby-preview queue for one lightbox setup instance.
 * Responsibilities:
 *   - Bound queue generations, concurrency, scheduling and cancellation.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/lightbox-preload-lifecycle.js
 * Module Type: Browser Module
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

/**
 * Bound how long idle scheduling may wait before draining queued previews.
 * Type: number. Units: milliseconds. Scope: one idle queue drain request.
 * Consumers: scheduler.requestIdleCallback() timeout.
 * Rationale: preserve the existing upper bound for deferred preview work.
 */
const LIGHTBOX_PRELOAD_IDLE_TIMEOUT_MILLISECONDS = 350;

/**
 * Yield briefly before draining when idle callbacks are unavailable.
 * Type: number. Units: milliseconds. Scope: fallback queue drain request.
 * Consumers: scheduler.setTimeout() fallback.
 * Rationale: preserve the existing delay before background work enters the queue.
 */
const LIGHTBOX_PRELOAD_TIMER_FALLBACK_MILLISECONDS = 80;

/**
 * Queue priority at which browser fetch priority becomes high.
 * Type: number. Units: coordinator priority rank. Scope: one queue item.
 * Consumers: drainLightboxPreloadQueue(). Rationale: speculative entries stay
 * low priority unless the coordinator marks a truly imminent source at 100+.
 */
const LIGHTBOX_PRELOAD_HIGH_PRIORITY_THRESHOLD = 100;

/**
 * Allow one original to occupy the nearby preload queue at a time.
 * Type: number. Units: active originals. Scope: one viewer's speculative queue.
 * Consumers: drainLightboxPreloadQueue().
 * Rationale: leave a slot available for previews even when an original stalls.
 */
const LIGHTBOX_PRELOAD_MAX_ACTIVE_ORIGINALS = 1;

/**
 * One exact authorized source in the coordinator's rebase window.
 * @typedef {Object} LightboxPreloadDescriptor
 * @property {string} src Exact source URL supplied by the coordinator.
 * @property {string} reason Bounded coordinator reason for diagnostics.
 * @property {'full'|'preview'} kind Semantic source class.
 * @property {number} width Expected pixel width for memory admission.
 * @property {number} height Expected pixel height for memory admission.
 * @property {number} priority Numeric queue rank; higher values run first.
 */

/**
 * One active queue item and its cancellation owner.
 * @typedef {Object} LightboxActivePreload
 * @property {LightboxPreloadDescriptor} item Source descriptor occupying one concurrency slot.
 * @property {AbortController} controller Per-item cancellation owner.
 */

/**
 * Browser scheduling operations used by the preview queue.
 * @typedef {Object} LightboxPreloadScheduler
 * @property {function(function():void, {timeout:number}):number} [requestIdleCallback] Schedule a low-priority drain with a finite timeout.
 * @property {function(number):void} [cancelIdleCallback] Cancel an idle callback handle.
 * @property {function(function():void, number):number} setTimeout Schedule the fallback drain.
 * @property {function(number):void} clearTimeout Cancel the fallback timer handle.
 */

/**
 * Own the nearby-preview queue for one lightbox setup instance.
 *
 * The viewer supplies authorized sources, decoding, and connection policy. This
 * module owns only queue generations, concurrency, scheduling, and cancellation;
 * it never selects media, changes the DOM, or owns foreground navigation tokens.
 *
 * @param {{signal:AbortSignal, preload:function(string, {signal:AbortSignal}, string):Promise<unknown>|unknown, concurrency:function():number, canStartOriginal?:function():boolean, onSettled?:function():void, onError?:function(unknown, string):void, scheduler?:LightboxPreloadScheduler}} options Lifecycle owner signal, authorized preload operation, concurrency provider and optional scheduler/diagnostics hooks.
 * @returns {{enqueue:function(string, string, number=):void, resume:function():void, hasPending:function(string):boolean, rebase:function(Array<{src:string,reason:string,kind:'full'|'preview',width:number,height:number,priority:number}>):void, reset:function({abortActive?:boolean=}):void, dispose:function():void, generation:number, signal:AbortSignal, snapshot:function():{queued:number, queuedSources:number, active:number, generation:number, scheduled:boolean, disposed:boolean}}} Frozen queue lifecycle API.
 */
export function createLightboxPreloadLifecycle(options) {
    const {signal, preload, concurrency, canStartOriginal = () => true, onSettled = () => {}, onError = () => {}, scheduler = globalThis} = options;
    // lightboxPreloadQueue holds nearby preview work so opening a photo does not start all downloads at once.
    const lightboxPreloadQueue = [];
    // lightboxQueuedSources prevents duplicate queued work while still allowing cached image reuse.
    const lightboxQueuedSources = new Set();
    // lightboxPreloadGeneration invalidates stale queued work after fast next/previous navigation.
    let lightboxPreloadGeneration = 0;
    // activeLightboxPreloads tracks how many background image decodes are currently active.
    let activeLightboxPreloads = 0;
    let activeOriginalPreloads = 0;
    // lightboxPreloadAbortController owns active nearby preview preloads for the current navigation generation.
    let lightboxPreloadAbortController = new AbortController();
    const activeItems = new Map();
    // lightboxPreloadDrainHandle stores the pending queue drain callback handle.
    let lightboxPreloadDrainHandle = null;
    // lightboxPreloadDrainUsesIdleCallback tracks which browser timer API owns the drain handle.
    let lightboxPreloadDrainUsesIdleCallback = false;
    let disposed = false;

    /** Schedule a low-priority drain of the nearby-image preload queue.
     * @returns {void} Schedules one idle callback or fallback timer when none is pending.
     */
    function scheduleLightboxPreloadDrain() {
        if (lightboxPreloadDrainHandle !== null || disposed) {
            return;
        }
        const generation = lightboxPreloadGeneration;
        /** Drain the preload queue when the selected idle mechanism fires. */
        const drain = () => {
            // A callback already dispatched before cancellation must not drain a reopened queue.
            if (disposed || generation !== lightboxPreloadGeneration) {
                return;
            }
            lightboxPreloadDrainHandle = null;
            lightboxPreloadDrainUsesIdleCallback = false;
            drainLightboxPreloadQueue();
        };
        if (typeof scheduler.requestIdleCallback === 'function') {
            lightboxPreloadDrainUsesIdleCallback = true;
            lightboxPreloadDrainHandle = scheduler.requestIdleCallback(drain, {timeout: LIGHTBOX_PRELOAD_IDLE_TIMEOUT_MILLISECONDS});
            return;
        }
        lightboxPreloadDrainUsesIdleCallback = false;
        lightboxPreloadDrainHandle = scheduler.setTimeout(drain, LIGHTBOX_PRELOAD_TIMER_FALLBACK_MILLISECONDS);
    }

    /** Cancel queued nearby-image preload work that has not started yet.
     * @param {{abortActive?:boolean}} [options={}] Whether to abort active background preloads and advance their cancellation signal.
     * @returns {void} Clears queued work and the pending drain; active work is aborted unless disabled.
     */
    function resetLightboxPreloadQueue(options = {}) {
        if (disposed) {
            return;
        }
        const abortActive = options.abortActive !== false;
        lightboxPreloadGeneration += 1;
        lightboxPreloadQueue.length = 0;
        lightboxQueuedSources.clear();
        if (lightboxPreloadDrainHandle !== null) {
            if (lightboxPreloadDrainUsesIdleCallback && typeof scheduler.cancelIdleCallback === 'function') {
                scheduler.cancelIdleCallback(lightboxPreloadDrainHandle);
            } else {
                scheduler.clearTimeout(lightboxPreloadDrainHandle);
            }
            lightboxPreloadDrainHandle = null;
            lightboxPreloadDrainUsesIdleCallback = false;
        }
        if (abortActive) {
            lightboxPreloadAbortController.abort();
            lightboxPreloadAbortController = new AbortController();
            for (const active of activeItems.values()) active.controller.abort();
            activeItems.clear();
        }
    }

    /**
     * Reconcile ordered source descriptors and abort work outside the new window.
     * @param {Array<LightboxPreloadDescriptor>} items Authorized sources in coordinator priority order; higher numeric priority runs first.
     * @return {void} Retains eligible work and schedules missing in-window sources.
     */
    function rebase(items) {
        if (disposed) return;
        const bySource = new Map();
        for (const item of Array.isArray(items) ? items : []) {
            if (!item?.src) continue;
            const previous = bySource.get(item.src);
            if (!previous) {
                bySource.set(item.src, {...item, priority: Number(item.priority) || 0});
                continue;
            }
            previous.priority = Math.max(previous.priority, Number(item.priority) || 0);
            if (item.kind === 'full') previous.kind = 'full';
            previous.width = previous.width || item.width || 0;
            previous.height = previous.height || item.height || 0;
        }
        const descriptors = Array.from(bySource.values());
        const wanted = new Map(descriptors.map((item) => [item.src, item]));
        lightboxPreloadGeneration += 1;
        lightboxPreloadQueue.length = 0;
        lightboxQueuedSources.clear();
        if (lightboxPreloadDrainHandle !== null) {
            if (lightboxPreloadDrainUsesIdleCallback && typeof scheduler.cancelIdleCallback === 'function') scheduler.cancelIdleCallback(lightboxPreloadDrainHandle);
            else scheduler.clearTimeout(lightboxPreloadDrainHandle);
            lightboxPreloadDrainHandle = null;
            lightboxPreloadDrainUsesIdleCallback = false;
        }
        for (const [src, active] of activeItems) {
            if (!wanted.has(src)) {
                active.controller.abort();
            }
        }
        for (const item of descriptors) {
            if (activeItems.has(item.src) && !activeItems.get(item.src).controller.signal.aborted) continue;
            lightboxQueuedSources.add(item.src);
            lightboxPreloadQueue.push({...item, generation: lightboxPreloadGeneration});
        }
        if (lightboxPreloadQueue.length) scheduleLightboxPreloadDrain();
    }

    /** Add one low-priority nearby-image preload to the queue.
     * @param {string} src Authorized image source to preload.
     * @param {string} reason Diagnostic reason for the queued preload.
     * @param {number} [generation=lightboxPreloadGeneration] Queue generation that owns the request.
     * @returns {void} Queues the source once when the lifecycle and generation are current.
     */
    function queueDecodedLightboxPreload(src, reason, generation = lightboxPreloadGeneration) {
        if (!src || disposed || generation !== lightboxPreloadGeneration || lightboxQueuedSources.has(src)) {
            return;
        }
        lightboxQueuedSources.add(src);
        lightboxPreloadQueue.push({src, reason, generation, priority: 0, kind: 'preview'});
        scheduleLightboxPreloadDrain();
    }

    /**
     * Start queued nearby-image preloads within the current concurrency limit.
     * @returns {void} Starts eligible queued work and consumes synchronous preload failures.
     */
    function drainLightboxPreloadQueue() {
        const limit = concurrency();
        while (!disposed && activeLightboxPreloads < limit && lightboxPreloadQueue.length > 0) {
            lightboxPreloadQueue.sort((a, b) => b.priority - a.priority || Number(b.kind === 'full') - Number(a.kind === 'full'));
            const nextIndex = lightboxPreloadQueue.findIndex((item) =>
                item.kind === 'preview'
                || (activeOriginalPreloads < LIGHTBOX_PRELOAD_MAX_ACTIVE_ORIGINALS && canStartOriginal()));
            if (nextIndex < 0) return;
            const [item] = lightboxPreloadQueue.splice(nextIndex, 1);
            lightboxQueuedSources.delete(item.src);
            if (item.generation !== lightboxPreloadGeneration) {
                continue;
            }
            const controller = new AbortController();
            const activeRecord = {item, controller};
            activeItems.set(item.src, activeRecord);
            activeLightboxPreloads += 1;
            if (item.kind === 'full') activeOriginalPreloads += 1;
            let preloadPromise = null;
            try {
                preloadPromise = preload(item.src, {signal: controller.signal, kind: item.kind, width: item.width, height: item.height, priority: item.priority >= LIGHTBOX_PRELOAD_HIGH_PRIORITY_THRESHOLD ? 'high' : 'low'}, item.reason || 'queued-preview');
            } catch (error) {
                releaseSlot(item.src, activeRecord);
                reportError(error, item.src);
                continue;
            }
            // Both fulfillment and rejection release exactly one slot. Rejection
            // is consumed here because background warming has no foreground result.
            const settle = () => {
                releaseSlot(item.src, activeRecord);
                if (!disposed && lightboxPreloadQueue.length > 0) {
                    scheduleLightboxPreloadDrain();
                }
            };
            Promise.resolve(preloadPromise).then(settle, settle);
        }
    }

    /**
     * Check whether the queue still owns work for an exact authorized source.
     * @param {string} src Exact source URL supplied to the current queue.
     * @return {boolean} True for an active interest or a queued source.
     */
    function hasPending(src) {
        const active = activeItems.get(src);
        return lightboxQueuedSources.has(src) || Boolean(active && !active.controller.signal.aborted);
    }

    /**
     * Release one settled preload slot and schedule remaining work for a live owner.
     * @param {string} src Exact source URL for the settled queue item.
     * @param {LightboxActivePreload} record Identity of the active queue slot.
     * @returns {void} Releases the corresponding global and original slot.
     */
    function releaseSlot(src, record) {
        if (activeItems.get(src) === record) activeItems.delete(src);
        activeLightboxPreloads = Math.max(0, activeLightboxPreloads - 1);
        if (record.item.kind === 'full') activeOriginalPreloads -= 1;
        if (!disposed) {
            try {
                onSettled();
            } catch (error) {
                reportError(error, src);
            }
        }
    }

    /** Report a synchronous preload failure without letting diagnostics interrupt the queue.
     * @param {unknown} error Synchronous error thrown by the preload operation.
     * @param {string} src Source whose preload failed.
     * @returns {void} Invokes optional diagnostics and consumes any diagnostics exception.
     */
    function reportError(error, src) {
        try {
            onError(error, src);
        } catch (diagnosticError) {
            // Optional diagnostics must not strand the remaining queue.
        }
    }

    /**
     * Permanently retire this setup instance; closing the viewer uses reset instead.
     * @returns {void} Clears queued work, aborts active preloads, and removes the owner abort listener.
     */
    function dispose() {
        if (disposed) {
            return;
        }
        resetLightboxPreloadQueue({abortActive: false});
        disposed = true;
        signal.removeEventListener('abort', dispose);
        lightboxPreloadAbortController.abort();
        for (const active of activeItems.values()) active.controller.abort();
    }

    signal.addEventListener('abort', dispose, {once: true});
    if (signal.aborted) {
        dispose();
    }

    return Object.freeze({
        enqueue: queueDecodedLightboxPreload,
        rebase,
        resume: scheduleLightboxPreloadDrain,
        hasPending,
        reset: resetLightboxPreloadQueue,
        dispose,
        /** Current generation; reset advances it to invalidate stale queue entries. @returns {number} Monotonic generation for this lifecycle instance. */
        get generation() { return lightboxPreloadGeneration; },
        // Immediate current-preview warming shares cancellation, but not queue slots.
        /** Signal used by active preloads; aborting reset replaces it for reopened work. @returns {AbortSignal} Current nearby-preload cancellation signal. */
        get signal() { return lightboxPreloadAbortController.signal; },
        snapshot: () => ({
            queued: lightboxPreloadQueue.length,
            queuedSources: lightboxQueuedSources.size,
            active: activeLightboxPreloads,
            generation: lightboxPreloadGeneration,
            scheduled: lightboxPreloadDrainHandle !== null,
            disposed,
        }),
    });
}
