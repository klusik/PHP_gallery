/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/lightbox-resource-lifecycle.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Own decoded lightbox image reuse and detached media resource lifetimes.
 *
 * Responsibilities:
 *   - Bound decoded URL cache retention and idle cleanup
 *   - Cancel detached image and tracked Fetch work with listener cleanup
 *   - Expose copied resource snapshots without exposing mutable collections
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Last Updated:
 *   2026-10-06
 */

/**
 * Bound the reusable desktop working set to limit decoded pixel memory.
 * Type: number. Units: reusable image entries.
 * Scope: one lightbox resource owner on desktop.
 * Consumers: limit().
 * Rationale: decoded originals can retain substantial pixel memory, so cache growth stays bounded.
 */
const desktopCacheLimit = 12;
/**
 * Reduce retained decoded images for touch devices with tighter memory budgets.
 * Type: number. Units: reusable image entries.
 * Scope: one lightbox resource owner on mobile/touch devices.
 * Consumers: limit().
 * Rationale: touch devices commonly have less available memory for decoded pixels.
 */
const mobileCacheLimit = 6;
/**
 * Default decoded-cache budget for desktop devices. Type: number. Units: bytes.
 * Scope: one resource owner. Consumers: trim() and snapshot(). Rationale:
 * 256 MiB supports nearby decoded work without starving ordinary desktops.
 */
const defaultDecodedBudgetBytes = 256 * 1024 * 1024;
/**
 * Use this budget for capable desktop devices. Type: number. Units: bytes.
 * Scope: one resource owner at >=8 GiB reported device memory. Consumers:
 * estimatedBytes(), trim(). Rationale: supports several 4K full images plus
 * actual transition surfaces while remaining bounded.
 */
const capableDecodedBudgetBytes = 384 * 1024 * 1024;
/**
 * Use this budget for constrained devices. Type: number. Units: bytes.
 * Scope: mobile/touch or <=2 GiB reported device memory. Consumers:
 * estimatedBytes(), trim(). Rationale: reduce decoded retention on constrained
 * hardware while still admitting mandatory foreground sources.
 */
const constrainedDecodedBudgetBytes = 128 * 1024 * 1024;
/**
 * Bound speculation without a served size in the manifest.
 * Type: number. Units: bytes. Scope: legacy and incomplete lightbox metadata.
 * Consumers: encodedAllowance(). Rationale: preserve bounded legacy HTTP warming.
 */
const unknownEncodedBudgetBytes = 24 * 1024 * 1024;
/**
 * Round known working sets to a bounded budget increment.
 * Type: number. Units: bytes. Scope: one workload update. Consumers: setWorkload().
 * Rationale: absorb modest changes in nearby photos without repeated eviction.
 */
const budgetIncrementBytes = 32 * 1024 * 1024;
/**
 * Reserve capacity for small known windows and legacy preview estimates.
 * Type: number. Units: bytes. Scope: adaptive working set. Consumers: setWorkload().
 * Rationale: allow several bounded preview decodes during sparse metadata arrival.
 */
const minimumAdaptiveBudgetBytes = 64 * 1024 * 1024;
/**
 * Cap the adaptive allowance for mobile and desktops reporting up to 2 GiB.
 * Type: number. Units: bytes. Scope: constrained adaptive resource owner.
 * Consumers: deviceBudgetCeiling. Rationale: fit a 12 Mpx HDR layer and small
 * encoded neighbors while deferring their decoded originals.
 */
const constrainedBudgetCeilingBytes = 192 * 1024 * 1024;
/**
 * Cap the adaptive allowance for a desktop reporting between 2 and 8 GiB.
 * Type: number. Units: bytes. Scope: mid-tier adaptive resource owner.
 * Consumers: deviceBudgetCeiling. Rationale: allow one large foreground image
 * and bounded useful adjacent work within a fraction of a typical 4 GiB hint.
 */
const desktopBudgetCeilingBytes = 768 * 1024 * 1024;
/**
 * Cap desktops with no credible device-memory hint.
 * Type: number. Units: bytes. Scope: unknown-hint adaptive desktop owner.
 * Consumers: deviceBudgetCeiling. Rationale: allow professional files in Safari
 * and Firefox under a lower ceiling than 8 GiB desktops.
 */
const unknownDesktopBudgetCeilingBytes = 1024 * 1024 * 1024;
/**
 * Cap the shared adaptive application allowance on every device.
 * Type: number. Units: bytes. Scope: lightbox resource accounting.
 * Consumers: deviceBudgetCeiling and tracked buffer admission.
 * Rationale: allow professional images on capable desktops under a common hard ceiling.
 */
const absoluteBudgetCeilingBytes = 2 * 1024 * 1024 * 1024;
/**
 * Reserve source chunks and one copy during Blob construction.
 * Type: number. Units: copies. Scope: a streamed response. Consumers: loadTracked()
 * and canFinishOriginal(). Rationale: Blob construction may copy every chunk.
 */
const responseAssemblyCopies = 2;
/**
 * Plan for the viewer's live and incoming composition layers.
 * Type: number. Units: layers. Scope: one transition. Consumers: setWorkload().
 * Rationale: the existing renderer owns at most two concurrent surfaces.
 */
const plannedPresentationLayers = 2;

/**
 * Bound competing bytes of a useful fullscreen neighbor already downloading.
 * Type: number. Units: bytes remaining. Scope: one near-complete manual handoff.
 * Consumers: canFinishOriginal(). Rationale: let a short tail finish without
 * giving an unrelated speculative response a large share of the foreground link.
 */
const manualOriginalTailBytes = 768 * 1024;
/**
 * Base FULL decode estimate. Type: number. Units: bytes/pixel. Scope: cached
 * FULL source pixels. Consumers: estimateDecodedBytes(). Rationale: reserve
 * RGBA plus the additional full-quality/HDR decode storage.
 */
const fullDecodedBytesPerPixel = 8;
/**
 * Base PREVIEW decode estimate. Type: number. Units: bytes/pixel. Scope:
 * cached preview pixels. Consumers: estimateDecodedBytes(). Rationale: previews
 * use one RGBA decoded surface without the full-quality HDR reserve.
 */
const previewDecodedBytesPerPixel = 4;
/**
 * Reserve each displayed composition surface. Type: number. Units: bytes/pixel.
 * Scope: actual live or transition image surfaces only. Consumers:
 * estimatePresentationBytes(). Rationale: leases and ready lookahead do not
 * create compositor layers until the source is presented.
 */
const presentedSurfaceBytesPerPixel = 4;
/**
 * Reserve for unknown FULL dimensions, based on an 8K RGBA/HDR surface.
 * Type: number. Units: bytes. Scope: one unspecified FULL source estimate.
 * Consumers: estimateDecodedBytes() and preload() admission. Rationale: unknown
 * FULL speculation is suppressed rather than assumed to fit a device budget.
 */
const unknownFullEstimateBytes = 384 * 1024 * 1024;
/**
 * Bounded estimate for legacy and sparse PREVIEW preloads without dimensions.
 * Type: number. Units: bytes. Scope: one unspecified PREVIEW source estimate.
 * Consumers: estimateDecodedBytes(). Rationale: preserve preview-first nearby warming
 * while retaining a finite working-set reservation until actual size is known.
 */
const unknownPreviewEstimateBytes = 24 * 1024 * 1024;
/**
 * Estimate an unknown FULL presentation layer. Type: number. Units: bytes.
 * Scope: one external/actual FULL surface without dimensions. Consumers:
 * estimatePresentationBytes(). Rationale: use an 8K 4 B/pixel layer bound.
 */
const unknownFullPresentationBytes = 128 * 1024 * 1024;
/**
 * Estimate an unknown PREVIEW presentation layer. Type: number. Units: bytes.
 * Scope: one external/actual PREVIEW surface without dimensions. Consumers:
 * estimatePresentationBytes(). Rationale: preserve a bounded preview layer estimate.
 */
const unknownPreviewPresentationBytes = 8 * 1024 * 1024;
/**
 * Bound each first shared image load/decode phase. Type: number. Units: milliseconds.
 * Scope: one foreground miss or speculative preload. Consumers: loadFresh() and loadTracked().
 * Rationale: prepare within the slide's bounded wait window.
 */
const firstLoadDeadlineMs = 8000;
/**
 * Bound the one shared foreground retry. Type: number. Units: milliseconds.
 * Scope: one failed source after its initial deadline. Consumers: startDecodedMiss().
 * Rationale: first attempt plus retry has a 12 second total upper bound.
 */
const retryLoadDeadlineMs = 4000;
/**
 * Keep the explicit tracked quality request deadline. Type: number.
 * Units: milliseconds. Scope: one tracked transfer or decode. Consumers:
 * loadTracked(). Rationale: retain the explicit zoom/quality route's longer policy.
 */
const trackedLoadDeadlineMs = 20000;
/**
 * Maximum shared foreground preparation time: first decode plus one retry.
 * Type: number. Units: milliseconds. Scope: one target source preparation.
 * Consumers: fullscreen tracked-source adoption in lightbox.js. Rationale:
 * coordinator phases share the same 8 second first attempt and 4 second retry.
 */
export const LIGHTBOX_SHARED_LOAD_DEADLINE_MILLISECONDS = firstLoadDeadlineMs + retryLoadDeadlineMs;
/**
 * Release settled reusable images after one minute without a cache hit.
 * Type: number. Units: milliseconds.
 * Scope: idle decoded-image entries and sustained hidden-page cleanup.
 * Consumers: sweep() and setHidden().
 * Rationale: recent navigation can reuse decoded pixels while stale pages release them promptly.
 */
const defaultIdleMs = 60000;

/** @type {WeakMap<HTMLImageElement,{src:string,decodeSrc:string}>} Authorized provenance for response-backed images. */
const responseSources = new WeakMap();

/**
 * Resolve the authorized source of an unchanged prepared or live image.
 * @param {HTMLImageElement|null} image Image to identify.
 * @returns {string|null} Authorized URL, or null when the image has no source.
 */
export function lightboxImageSource(image) {
    const actualSrc = image?.getAttribute('src') ?? null;
    const responseSource = image && responseSources.get(image);
    return responseSource?.decodeSrc === actualSrc ? responseSource.src : actualSrc;
}
/**
 * Clock and timers used by this resource owner.
 * @typedef {Object} LightboxResourceScheduler
 * @property {function():number} [now] Return deterministic monotonic time in milliseconds.
 * @property {Performance} [performance] Browser monotonic clock provider.
 * @property {function(function():void,number):number} setTimeout Schedule one one-shot release timer.
 * @property {function(number):void} clearTimeout Cancel one owner timer.
 */

/**
 * One local cache or detached-load diagnostic observation.
 * @typedef {Object} LightboxResourceDiagnosticEvent
 * @property {string} name Bounded lifecycle event name.
 * @property {string} [src] Exact source URL supplied by the coordinator.
 * @property {string} [reason] Bounded policy reason for a cache event.
 * @property {string} [result] Cache state associated with a foreground lookup.
 * @property {string} [priority] Request priority hint, when supplied.
 * @property {number} [width] Decoded image width for a completed load.
 * @property {number} [height] Decoded image height for a completed load.
 */

/**
 * Configuration and injectable browser dependencies for one resource owner.
 * @typedef {Object} LightboxResourceOptions
 * @property {AbortSignal|null} [signal] Terminal setup signal; abort disposes this owner.
 * @property {LightboxResourceScheduler} [scheduler] Timer and monotonic clock provider.
 * @property {boolean} [mobile] Apply the smaller touch-device cache bound and memory budget.
 * @property {number} [deviceMemory] Browser-reported device memory in GiB.
 * @property {number} [idleMs] Settled-entry idle lifetime in milliseconds.
 * @property {function():HTMLImageElement} [createImage] Create one detached image node.
 * @property {function(HTMLImageElement):Promise<void>} [decodeImage] Decode one loaded image node.
 * @property {function(string,RequestInit):Promise<Response>} [fetchImpl] Fetch implementation used for tracked loads.
 * @property {function(LightboxResourceDiagnosticEvent):void} [onCacheEvent] Observe bounded cache lifecycle events.
 * @property {function(LightboxResourceDiagnosticEvent):void} [onLoadEvent] Observe detached-load lifecycle events.
 */

/**
 * Priority, cancellation, and diagnostics controls for reusable image lookup.
 * @typedef {Object} LightboxDecodedLoadOptions
 * @property {string} [priority] Browser fetch priority for a cache miss.
 * @property {function(number,number):void} [onProgress] Observe received and total bytes, replaying the latest shared sample on join.
 * @property {function(string,string):void} [onCacheResult] Observe a foreground hit or miss.
 * @property {string} [cacheResult] Attach the bounded result label to the decoded node.
 * @property {'full'|'preview'} [kind] Semantic source class supplied by coordinator.
 * @property {number} [width] Expected decoded width for estimated memory accounting.
 * @property {number} [height] Expected decoded height for estimated memory accounting.
 * @property {AbortSignal|null} [signal] Per-consumer cancellation signal.
 * @property {boolean} [speculative] Apply the encoded speculation bound until foreground adoption.
 */

/**
 * Cancellation and priority controls for one detached image request.
 * @typedef {Object} LightboxFreshLoadOptions
 * @property {string} [priority] Browser fetch priority hint.
 * @property {AbortSignal|null} [signal] Cancellation signal owned by this request.
 * @property {string} [cacheResult] Attach the bounded cache result to the decoded node.
 * @property {'full'|'preview'} [kind] Semantic source class supplied by coordinator.
 * @property {number} [width] Expected decoded width for estimated memory accounting.
 * @property {number} [height] Expected decoded height for estimated memory accounting.
 * @property {function(HTMLImageElement|null):void} [onImage] Receive the created node and null when its temporary promotion state can be released.
 * @property {number} [deadlineMs] Internal bounded network/decode deadline in milliseconds.
 * @property {string} [decodeSrc] Temporary object URL for unchanged response bytes.
 * @property {boolean} [retainDecodeUrl] Preserve the object URL for a reusable image's lifetime.
 * @property {function(HTMLImageElement):boolean} [admitImage] Check observed dimensions before requesting native decode.
 */

/**
 * Controls for one tracked byte transfer and native decode.
 * @typedef {Object} LightboxTrackedLoadOptions
 * @property {string} [priority] Fetch and image priority hint.
 * @property {AbortSignal|null} [signal] Active quality request cancellation signal.
 * @property {function(HTMLImageElement|null):void} [onImage] Observe the native decode node for priority promotion.
 * @property {function(number,number,boolean):void} [onProgress] Observe received bytes, total bytes, and completion.
 * @property {string} [cacheResult] Attach the bounded cache result to the decoded node.
 * @property {number} [deadlineMs] Total shared transfer and native decode deadline in milliseconds.
 * @property {function():boolean} [hasForeground] Whether foreground now owns a speculative transfer.
 * @property {function():boolean} [shouldWarmBody] Whether an unowned response should finish without native decode.
 * @property {function(Blob):void} [onWarmBody] Retain the completed speculative response for foreground decode.
 * @property {function(number):void} [onCacheableUntil] Record the monotonic expiry of a fresh cacheable response.
 * @property {boolean} [retainDecodeUrl] Preserve the object URL for a reusable image's lifetime.
 * @property {function(HTMLImageElement):boolean} [admitImage] Check observed dimensions before requesting native decode.
 */

/**
 * Controls for warming one supplied URL through the nearby preload queue.
 * @typedef {Object} LightboxPreloadOptions
 * @property {string} [priority] Browser fetch priority hint.
 * @property {AbortSignal|null} [signal] Nearby preload queue cancellation signal.
 * @property {function(number,number):void} [onProgress] Observe received and total bytes for tracked warming.
 * @property {string} [reason] Bounded insertion reason for resource diagnostics.
 * @property {boolean} [allowHttpWarm] Prepare encoded bytes of a fresh cacheable original when decoded memory is unavailable.
 * @property {'full'|'preview'} [kind] Semantic source class supplied by coordinator.
 * @property {number} [width] Expected decoded width for estimated memory accounting.
 * @property {number} [height] Expected decoded height for estimated memory accounting.
 */

/**
 * Controls for the bounded cache sweep.
 * @typedef {Object} LightboxSweepOptions
 * @property {boolean} [releaseAllSettled] Release every settled cache entry.
 */

/**
 * One shared reusable decoded-image cache entry.
 * @typedef {Object} LightboxResourceCacheEntry
 * @property {Promise<HTMLImageElement|null>} promise Shared decoded image or null failure sentinel.
 * @property {number} lastUsedAt Monotonic timestamp for idle and LRU policy.
 * @property {boolean} settled Whether loading and decoding has completed.
 * @property {number} epoch Owner epoch captured when this load began.
 * @property {number} bytes Estimated decoded-source bytes (not compositor layers).
 * @property {boolean} [deferredDecode] Flight admitted without speculative decoded pixels.
 * @property {Blob} [warmBody] Bounded encoded original waiting for foreground decode.
 * @property {number} [cacheableUntil] Monotonic deadline for reusing an encoded response.
 * @property {boolean} [finishEncoded] A manual handoff may finish this short tail without a decode.
 * @property {HTMLImageElement|null} image Settled physical reusable image node.
 * @property {Set<AbortController>} consumers Active foreground consumer controllers.
 * @property {Set<Object>} speculativeConsumers Active preload queue interests.
 * @property {string} cacheResult Cache-result label assigned to consumers of this flight.
 * @property {Error} [failure] Preserved network/decode/cancellation failure for retry diagnostics.
 * @property {AbortController} [flightController] Shared fetch/decode cancellation owner.
 * @property {{sample:number[]|null,complete:boolean,listeners:Set<function(number,number):void>}} [transfer] Latest shared byte sample and attached observers.
 * @property {function():void} [promote] Raise an in-flight image request priority.
 */

/**
 * One cancellable Fetch or detached-image operation owned by this module.
 * @typedef {Object} LightboxResourceOperation
 * @property {AbortController} controller Signal passed to browser work.
 * @property {function():void} cancel Abort this operation's browser work.
 * @property {function():void} cleanup Remove caller listeners and active ownership.
 * @property {'detached-image'|'tracked-request'} kind Read-only operation category.
 * @property {boolean} fetching Whether a tracked response body is still being consumed.
 * @property {number} bufferedBytes Estimated owned chunks and assembly copies.
 * @property {boolean} [deadlineExceeded] Whether owner timeout ended this operation.
 */

/**
 * Read-only counts and cache policy published to diagnostic consumers.
 * @typedef {Object} LightboxResourceSnapshot
 * @property {number} entries Total reusable URL entries.
 * @property {number} pending Unsettled reusable URL entries.
 * @property {number} settled Settled reusable URL entries.
 * @property {number} limit Device-specific reusable cache bound.
 * @property {number} idleMs Settled-entry idle lifetime in milliseconds.
 * @property {number} estimatedBytes Estimated decoded, presentation and reusable response memory.
 * @property {number} estimatedDecodedBytes Cached decoded sources plus live sources absent from cache.
 * @property {number} estimatedPresentationBytes Actual live/transition composition surfaces only.
 * @property {number} preloadedEncodedBytes Encoded originals awaiting foreground decode.
 * @property {number} reusableResponseBytes Encoded bytes backing reusable image object URLs.
 * @property {number} budgetBytes Shared workload budget in bytes.
 * @property {number} budgetCeilingBytes Device ceiling in bytes.
 * @property {number} bufferedBytes Transfer and assembly bytes held by active operations.
 * @property {boolean} memoryPressure Whether estimated retained memory exceeds budget.
 * @property {number} cacheHits Foreground requests served from reusable work.
 * @property {number} cacheMisses Foreground cold requests.
 * @property {number} sharedFlights Foreground requests joining in-flight work.
 * @property {number} retries Foreground requests retrying reusable failure once.
 * @property {number} peakEstimatedBytes Highest estimated decoded memory observed.
 * @property {number} peakPending Highest simultaneous pending cache entries observed.
 * @property {number} peakActiveOperations Highest simultaneous browser operations observed.
 * @property {number} presentationLeaseSources Distinct URLs with active leases.
 * @property {number} presentationSurfaces Actual live/transition surface count.
 * @property {number} activeOperations Total active browser resource operations.
 * @property {number} activeDetachedImageLoads Active detached Image nodes.
 * @property {number} activeTrackedLoads Active quality Fetch/decode operations.
 * @property {number} activeFetchTransfers Active response-body transfers.
 * @property {boolean} hiddenCleanupScheduled Whether the single hidden release timer exists.
 * @property {boolean} idleCleanupScheduled Whether the settled-entry idle timer exists.
 * @property {number} epoch Cache ownership generation.
 * @property {boolean} disposed Whether terminal disposal has occurred.
 */

/**
 * Public setup-scoped resource lifecycle API.
 * @typedef {Object} LightboxResourceOwner
 * @property {function(string,LightboxPreloadOptions=):Promise<HTMLImageElement|null>} preload Warm a reusable source and resolve failures to null.
 * @property {function(string,LightboxDecodedLoadOptions=):Promise<HTMLImageElement>} loadDecoded Load through the shared cache and retry null entries.
 * @property {function(string,LightboxFreshLoadOptions=):Promise<HTMLImageElement>} loadFresh Load one detached image without cache reuse.
 * @property {function(string,LightboxTrackedLoadOptions=):Promise<HTMLImageElement>} loadTracked Track Fetch byte progress and natively decode the authorized response.
 * @property {function(LightboxSweepOptions=):void} sweep Expire idle settled entries and enforce the active cache bound.
 * @property {function(boolean,boolean):void} setHidden Apply hidden-page cache release policy.
 * @property {function(string):('cached'|'pending'|null)} cacheStatus Read one URL's cache state.
 * @property {function(string):boolean} hasCached Check whether one URL has a reusable entry.
 * @property {function(Array<{src:string,kind:'full'|'preview',width:number,height:number}>):void} setPresentationSources Pin live/incoming source URLs.
 * @property {function(LightboxPresentationSource,string|null=):boolean} canCompose Admit a prospective composition layer before a transition starts.
 * @property {function(LightboxPresentationSource):boolean} canPresentAlone Admit a single incoming layer after retiring the old composition.
 * @property {function(string,AbortSignal|null=):function():void} retainForPresentation Acquire an idempotent exact-source lease and return its release function.
 * @property {function(string,HTMLImageElement):boolean} forget Remove only if source maps to that exact image node.
 * @property {function(string):({loaded:number,total:number,complete:boolean,failed:boolean}|null)} transferStatus Inspect a shared tracked source.
 * @property {function(string,string[]=,string=):((function():void)|null)} prioritizeManualOriginal Reconcile tracked originals and borrow the matching active flight during the input task.
 * @property {function():boolean} hasFinishingOriginal Whether a retained competing tail still occupies the original slot.
 * @property {function(Array<string>,Array<LightboxWorkloadSource>=):void} setPreloadWindow Set URL eviction order and optional workload.
 * @property {function(Array<LightboxWorkloadSource>):void} setWorkload Plan capacity before reconciling active ownership.
 * @property {function(HTMLImageElement|null):string|null} sourceFor Read the exact authorized identity of a live or prepared image.
 * @property {function(HTMLImageElement):string} cacheResultFor Read an image's bounded cache-result label.
 * @property {function():LightboxResourceSnapshot} snapshot Copy resource counts and policy state.
 * @property {function():void} clear Clear and cancel while leaving this setup reusable.
 * @property {function():void} dispose Permanently retire this owner and its listeners.
 */
/**
 * One actual presentation surface; duplicate URLs represent separate visible layers.
 * @typedef {Object} LightboxPresentationSource
 * @property {string} src Exact source URL shown by one live or transition image node.
 * @property {'full'|'preview'} kind Decoded quality class for memory estimation.
 * @property {number} width Natural or prepared surface width in pixels.
 * @property {number} height Natural or prepared surface height in pixels.
 */

/**
 * One exact URL from the selected photo and its authorized preload window.
 * @typedef {Object} LightboxWorkloadSource
 * @property {string} src Exact authorized source URL.
 * @property {'full'|'preview'} kind Decode cost class.
 * @property {number} [width] Known display width in pixels.
 * @property {number} [height] Known display height in pixels.
 * @property {number} [encodedBytes] Known file bytes for the same representation.
 */

/**
 * Create one setup-scoped owner for decoded-image cache and detached resource lifetimes.
 *
 * Sources are accepted exactly as supplied by the lightbox coordinator, which
 * owns neighboring media discovery and quality selection.
 *
 * @param {LightboxResourceOptions} options Resource dependencies and policy for one lightbox setup.
 * @return {LightboxResourceOwner} Frozen resource owner API with load, cache, visibility, and teardown methods.
 */
export function createLightboxResourceLifecycle(options = {}) {
    const {
        signal = null,
        scheduler = globalThis,
        mobile = false,
        deviceMemory = globalThis.navigator?.deviceMemory ?? null,
        idleMs = defaultIdleMs,
        createImage = () => new Image(),
        decodeImage = (image) => typeof image.decode === 'function' ? image.decode() : Promise.resolve(),
        fetchImpl = (...args) => globalThis.fetch(...args),
        onCacheEvent = () => {},
        onLoadEvent = () => {},
    } = options;
    const cache = new Map();
    const cacheResults = new WeakMap();
    const reusableResponseUrls = new Map();
    const presentationSurfaces = new Map();
    const presentationLeases = new Map();
    const activePresentationLeaseReleases = new Set();
    let preloadWindow = [];
    let workload = new Map();
    let preloadWindowConfigured = false;
    let cacheHits = 0;
    let cacheMisses = 0;
    let sharedFlights = 0;
    let retries = 0;
    let peakEstimatedBytes = 0;
    let peakPending = 0;
    let peakActiveOperations = 0;
    const activeOperations = new Set();
    let epoch = 0;
    let disposed = false;
    let hiddenCleanupTimer = null;
    let idleCleanupTimer = null;
    let documentHidden = false;
    let manualOriginalSrc = '';
    let finishingOriginalSrc = '';
    const preemptedOriginals = new Set();
    let viewerOpen = false;
    const effectiveIdleMs = Number.isFinite(idleMs) && idleMs >= 0 ? idleMs : defaultIdleMs;
    const reportedDeviceMemory = typeof deviceMemory === 'number' && deviceMemory > 0
        && Number.isFinite(deviceMemory) ? deviceMemory : null;
    /**
     * Effective full working-set budget. Type: number. Units: bytes. Scope:
     * one resource owner; selected from mobile and navigator deviceMemory.
     * Consumers: trim(), preload(), snapshot(). Rationale: match bounded decoded
     * plus presentation surfaces to available device memory.
     */
    const initialBudgetBytes = mobile || (reportedDeviceMemory !== null && reportedDeviceMemory <= 2)
        ? constrainedDecodedBudgetBytes
        : (reportedDeviceMemory >= 8
            ? capableDecodedBudgetBytes
            : defaultDecodedBudgetBytes);
    const deviceBudgetCeiling = reportedDeviceMemory !== null && reportedDeviceMemory <= 1
        ? constrainedDecodedBudgetBytes
        : mobile || (reportedDeviceMemory !== null && reportedDeviceMemory <= 2)
            ? constrainedBudgetCeilingBytes : reportedDeviceMemory === null
                ? unknownDesktopBudgetCeilingBytes : reportedDeviceMemory >= 8
                    ? absoluteBudgetCeilingBytes : desktopBudgetCeilingBytes;
    let effectiveBudgetBytes = initialBudgetBytes;

    /**
     * Read a positive integral metadata value without coercing untrusted input.
     * @param {number|undefined} value Candidate byte count or pixel dimension.
     * @returns {number} Safe positive value or zero for an unknown value.
     */
    function positiveInteger(value) {
        return Number.isSafeInteger(value) && value > 0 ? value : 0;
    }

    /**
     * Plan shared capacity from a bounded authorized window and two composition surfaces.
     * @param {Array<LightboxWorkloadSource>} sources Current sources followed by ranked nearby sources.
     * @returns {void} Updates admission capacity without allocating memory or releasing a flight during handoff.
     */
    function setWorkload(sources) {
        workload = new Map();
        let demand = 0;
        let largestBody = 0;
        let known = false;
        const layers = [];
        for (const source of sources) {
            if (!source?.src || workload.has(source.src)) continue;
            if (workload.size === limit()) break;
            const {src, kind, width, height} = source;
            const size = positiveInteger(source.encodedBytes);
            const encodedBytes = size <= absoluteBudgetCeilingBytes ? size : 0;
            const hasDimensions = positiveInteger(width) && positiveInteger(height);
            workload.set(src, {src, kind, width, height, encodedBytes});
            known ||= Boolean(encodedBytes || hasDimensions);
            demand += encodedBytes;
            largestBody = Math.max(largestBody, encodedBytes);
            if (kind === 'full' && !hasDimensions) continue;
            demand += estimateDecodedBytes(width, height, kind);
            layers.push(estimatePresentationBytes(width, height, kind));
        }
        layers.sort((first, second) => second - first);
        demand += layers.slice(0, plannedPresentationLayers).reduce((total, bytes) => total + bytes, 0);
        demand += largestBody || (layers.length ? unknownEncodedBudgetBytes : 0);
        const target = known ? Math.min(deviceBudgetCeiling, Math.max(minimumAdaptiveBudgetBytes,
            Math.ceil(demand / budgetIncrementBytes) * budgetIncrementBytes)) : initialBudgetBytes;
        if (!known || target > effectiveBudgetBytes || target < effectiveBudgetBytes - budgetIncrementBytes) {
            effectiveBudgetBytes = target;
        }
    }

    /**
     * Bound an individual speculative response by its manifest-known size or the legacy allowance.
     * @param {string} src Exact authorized source identity.
     * @returns {number} Encoded response allowance within the shared working set.
     */
    function encodedAllowance(src) {
        return Math.max(unknownEncodedBudgetBytes, workload.get(src)?.encodedBytes || 0);
    }

    /**
     * Return the scheduler's monotonic time when available.
     * @return {number} Current resource-lifecycle time in milliseconds.
     */
    function now() {
        return typeof scheduler.now === 'function'
            ? scheduler.now()
            : (typeof scheduler.performance?.now === 'function' ? scheduler.performance.now() : Date.now());
    }

    /**
     * Refresh scalar high-water marks after owner state changes.
     * @return {void} Stores peak bytes, pending entries and active operations.
     */
    function recordPeaks() {
        peakEstimatedBytes = Math.max(peakEstimatedBytes, estimatedBytes());
        peakActiveOperations = Math.max(peakActiveOperations, activeOperations.size);
        let pendingCount = 0;
        for (const entry of cache.values()) if (!entry.settled) pendingCount += 1;
        peakPending = Math.max(peakPending, pendingCount);
    }

    /**
     * Invoke an optional diagnostic observer without allowing it to interrupt cleanup.
     * @param {Function} observer Optional callback supplied by the coordinator.
     * @param {...unknown} args Values passed to the optional callback.
     * @return {void} Isolates callback failures from resource ownership.
     */
    function report(observer, ...args) {
        try {
            observer(...args);
        } catch (error) {
            // Resource ownership must remain independent from optional diagnostics.
        }
    }

    /**
     * Create a consistent cancellation error for detached browser work.
     * @return {Error} Error named AbortError.
     */
    function abortError() {
        const error = new Error('Lightbox resource load cancelled.');
        error.name = 'AbortError';
        return error;
    }

    /**
     * Create a distinct bounded-deadline failure for resource diagnostics.
     * @return {Error} Error named TimeoutError.
     */
    function deadlineError() {
        const error = new Error('Lightbox image load exceeded its deadline.');
        error.name = 'TimeoutError';
        return error;
    }

    /**
     * Return the cache bound selected for this setup.
     * @return {number} Maximum reusable entries for this device class.
     */
    function limit() {
        return mobile ? mobileCacheLimit : desktopCacheLimit;
    }

    /**
     * Return whether an exact source has a lease or actual presentation surface.
     * @param {string} src Exact source URL to inspect.
     * @return {boolean} Whether trim and full-window eviction must preserve the URL.
     */
    function isPinned(src) {
        return presentationSurfaces.has(src) || presentationLeases.has(src);
    }

    /**
     * Retire unowned FULL work outside a configured source window.
     * @return {void} Releases unpinned entries without an active consumer.
     */
    function evictOutOfWindowFull() {
        if (!preloadWindowConfigured) return;
        const inWindow = new Set(preloadWindow);
        for (const [src, entry] of cache) {
            if (entry.kind !== 'full' || inWindow.has(src) || isPinned(src)
                || (entry.finishEncoded && src === finishingOriginalSrc && !entry.settled)) continue;
            if (entry.consumers.size || (!entry.settled && entry.speculativeConsumers.size)) continue;
            if (!entry.settled) entry.flightController?.abort();
            cache.delete(src);
            releaseDecodeUrl(entry.image);
            report(onCacheEvent, {name: 'evicted', src, reason: 'outside-preload-window'});
        }
        scheduleIdleCleanup();
    }

    /**
     * Delete one settled cache entry and publish its bounded lifecycle event.
     * @param {string} src Exact caller-supplied URL key.
     * @param {string} reason Bounded eviction reason.
     * @return {boolean} True when a settled entry was removed.
     */
    function evict(src, reason) {
        if (isPinned(src)) return false;
        const entry = cache.get(src);
        if (!entry?.settled) {
            return false;
        }
        cache.delete(src);
        releaseDecodeUrl(entry.image);
        report(onCacheEvent, {name: 'evicted', src, reason});
        return true;
    }

    /**
     * Remove expired settled entries and then enforce the active LRU count bound.
     * @param {LightboxSweepOptions} options Optional idle-sweep controls.
     * @param {boolean} options.releaseAllSettled Whether to release every settled entry.
     * @return {void} Updates only reusable cache ownership.
     */
    function sweep(options = {}) {
        const releaseAllSettled = options.releaseAllSettled === true;
        const timestamp = now();
        for (const [src, entry] of cache) {
            if (entry.settled && (releaseAllSettled || timestamp - entry.lastUsedAt >= effectiveIdleMs
                || (entry.warmBody && entry.cacheableUntil <= timestamp))) {
                evict(src, releaseAllSettled ? 'hidden' : 'idle');
            }
        }
        trim();
        scheduleIdleCleanup();
    }

    /**
     * Trim settled entries and account for prospective speculative source bytes.
     * @param {number} [additionalBytes=0] Candidate speculative bytes to reserve.
     * @param {string} [candidateSrc=''] Candidate URL whose higher-ranked neighbors are protected.
     * @param {number} [additionalEntries=0] Candidate cache entries to reserve.
     * @param {number} [byteLimit=effectiveBudgetBytes] Applicable shared byte ceiling.
     * @param {boolean} [honorRanking=true] Whether nearer entries must survive speculative admission.
     * @return {void} Enforces the device-specific settled-entry bound.
     */
    function trim(additionalBytes = 0, candidateSrc = '', additionalEntries = 0, byteLimit = effectiveBudgetBytes,
        honorRanking = true) {
        const candidateRank = candidateSrc ? preloadWindow.indexOf(candidateSrc) : -1;
        while (cache.size + additionalEntries > limit() || estimatedBytes() + additionalBytes > byteLimit) {
            let oldestSettled = null;
            const overEntryLimit = cache.size + additionalEntries > limit();
            for (const [src, entry] of cache) {
                if (entry.settled && !isPinned(src) && !entry.consumers.size && (overEntryLimit || entry.bytes || entry.warmBody)) {
                    const rank = preloadWindow.indexOf(src);
                    if (src === candidateSrc || (honorRanking && candidateSrc
                        && (candidateRank < 0 ? rank >= 0 : rank >= 0 && rank <= candidateRank))) continue;
                    const selectedRank = oldestSettled === null ? -1 : preloadWindow.indexOf(oldestSettled);
                    if (oldestSettled === null
                        || (rank < 0 && selectedRank >= 0)
                        || (rank >= 0 && selectedRank >= 0 && rank > selectedRank)) oldestSettled = src;
                }
            }
            if (oldestSettled === null) {
                return;
            }
            evict(oldestSettled, 'limit');
        }
    }

    /**
     * Touch one cache entry and move it to the most-recently-used position.
     * @param {string} src Exact caller-supplied URL key.
     * @return {LightboxResourceCacheEntry|null} Reusable entry or null for a cache miss or retired flight.
     */
    function useEntry(src) {
        sweep();
        const entry = cache.get(src);
        if (!entry) {
            return null;
        }
        if (entry.flightController?.signal.aborted) {
            cache.delete(src);
            releaseDecodeUrl(entry.image);
            return null;
        }
        entry.lastUsedAt = now();
        cache.delete(src);
        cache.set(src, entry);
        recordPeaks();
        scheduleIdleCleanup();
        return entry;
    }

    /**
     * Create an operation signal linked to its caller and registered for owner cleanup.
     * @param {AbortSignal|null} externalSignal Optional caller cancellation signal.
     * @param {'detached-image'|'tracked-request'} kind Resource operation kind for read-only counts.
     * @return {LightboxResourceOperation} Operation controller, cancellation, and cleanup ownership.
     */
    function createOperation(externalSignal, kind) {
        const controller = new AbortController();
        const operation = {controller, cancel: () => controller.abort(), kind, fetching: kind === 'tracked-request', bufferedBytes: 0, deadlineExceeded: false};
        const abortFromCaller = () => operation.cancel();
        if (externalSignal && typeof externalSignal.addEventListener === 'function') {
            if (externalSignal.aborted) {
                operation.cancel();
            } else {
                externalSignal.addEventListener('abort', abortFromCaller, {once: true});
            }
        }
        operation.cleanup = () => {
            externalSignal?.removeEventListener?.('abort', abortFromCaller);
            activeOperations.delete(operation);
        };
        activeOperations.add(operation);
        recordPeaks();
        return operation;
    }

    /**
     * Store one reusable promise and mark settlement only while its epoch still owns the key.
     * @param {string} src Exact caller-supplied URL key.
     * @param {Promise<HTMLImageElement|null>} promise Promise resolving to an image or null sentinel.
     * @param {number} insertionEpoch Owner epoch captured when work began.
     * @param {string} reason Bounded insertion reason for diagnostics.
     * @param {boolean} [deferredDecode=false] Reserve no pixels until a foreground consumer requests decode.
     * @param {LightboxDecodedLoadOptions} [options] Source geometry and quality known at admission.
     * @return {LightboxResourceCacheEntry} The cache entry inserted for this promise.
     */
    function remember(src, promise, insertionEpoch, reason, deferredDecode = false, options = {}) {
        const hint = presentationSurfaces.get(src) || workload.get(src);
        const kind = options.kind || hint?.kind || 'preview';
        const width = positiveInteger(options.width) || hint?.width || 0;
        const height = positiveInteger(options.height) || hint?.height || 0;
        const entry = {promise, lastUsedAt: now(), settled: false, epoch: insertionEpoch,
            bytes: estimateDecodedBytes(width, height, kind), deferredDecode, image: null,
            consumers: new Set(), speculativeConsumers: new Set(), kind, width, height,
            retryStarted: false, cacheResult: reason === 'load-fresh' ? 'miss' : 'hit'};
        // Synchronous diagnostics may dispose or clear the owner while a load starts.
        if (disposed || insertionEpoch !== epoch) {
            return entry;
        }
        cache.set(src, entry);
        recordPeaks();
        scheduleIdleCleanup();
        report(onCacheEvent, {name: 'inserted', src, reason});
        promise.then(
            (image) => {
                if (cache.get(src) !== entry || epoch !== insertionEpoch) {
                    releaseDecodeUrl(image);
                    return;
                }
                entry.lastUsedAt = now();
                entry.settled = true;
                entry.image = image || null;
                entry.bytes = image ? estimateDecodedBytes(image.naturalWidth || entry.width, image.naturalHeight || entry.height, entry.kind) : 0;
                entry.promote = undefined;
                recordPeaks();
                scheduleIdleCleanup();
                evictOutOfWindowFull();
                report(onCacheEvent, {name: 'settled', src, reason});
                sweep();
            },
            () => {
                if (cache.get(src) !== entry || epoch !== insertionEpoch) {
                    return;
                }
                entry.lastUsedAt = now();
                entry.settled = true;
                entry.promote = undefined;
                scheduleIdleCleanup();
                evictOutOfWindowFull();
                report(onCacheEvent, {name: 'settled', src, reason});
                sweep();
            }
        );
        trim();
        return entry;
    }

    /**
     * Estimate retained decoded sources: 8 B/pixel FULL, 4 B/pixel PREVIEW.
     * Unknown FULL dimensions reserve 8K; PREVIEW uses a bounded 24 MiB estimate.
     * @param {number} width Known or expected image width in pixels.
     * @param {number} height Known or expected image height in pixels.
     * @param {'full'|'preview'} [kind='preview'] Source class for unknown dimensions.
     * @return {number} Estimated decoded and reserve bytes.
     */
    function estimateDecodedBytes(width, height, kind = 'preview') {
        const w = positiveInteger(width);
        const h = positiveInteger(height);
        if (w && h) return w * h * (kind === 'full' ? fullDecodedBytesPerPixel : previewDecodedBytesPerPixel);
        return kind === 'full' ? unknownFullEstimateBytes : unknownPreviewEstimateBytes;
    }

    /**
     * Estimate one actual presented composition surface.
     * @param {number} width Known or expected presentation width in pixels.
     * @param {number} height Known or expected presentation height in pixels.
     * @param {'full'|'preview'} [kind='preview'] Source class for unknown dimensions.
     * @return {number} Estimated bytes for one composition surface.
     */
    function estimatePresentationBytes(width, height, kind = 'preview') {
        const w = positiveInteger(width);
        const h = positiveInteger(height);
        if (w && h) return w * h * presentedSurfaceBytesPerPixel;
        return kind === 'full' ? unknownFullPresentationBytes : unknownPreviewPresentationBytes;
    }
    /**
     * Sum decoded cache entries and actual external sources absent from cache.
     * @return {number} Estimated decoded-source bytes, counted once per source URL.
     */
    function estimatedDecodedBytes() {
        let total = 0;
        for (const [src, surface] of presentationSurfaces) {
            total += cache.get(src)?.image ? cache.get(src).bytes
                : estimateDecodedBytes(surface.width, surface.height, surface.kind);
        }
        for (const [src, entry] of cache) {
            if (presentationSurfaces.has(src) || (entry.settled && !entry.image)
                || ((entry.deferredDecode || entry.finishEncoded) && !entry.consumers.size)) continue;
            total += entry.bytes || estimateDecodedBytes(entry.width, entry.height, entry.kind);
        }
        return total;
    }

    /**
     * Sum exact live/transition composition layers, independent of preload leases.
     * @return {number} Estimated bytes for actual presentation layers.
     */
    function estimatedPresentationBytes() {
        let total = 0;
        for (const surface of presentationSurfaces.values()) {
            total += surface.count * estimatePresentationBytes(surface.width, surface.height, surface.kind);
        }
        return total;
    }

    /**
     * Sum the shared application estimate, including active response ownership.
     * @return {number} Estimated decoded, composited, response and buffered bytes.
     */
    function estimatedBytes() {
        return estimatedDecodedBytes() + estimatedPresentationBytes() + reusableResponseBytes()
            + preloadedEncodedBytes() + bufferedBytes();
    }

    /**
     * Sum transfer buffers and temporary assembly copies owned by active tasks.
     * @returns {number} Estimated application-held response buffer bytes.
     */
    function bufferedBytes() {
        let total = 0;
        for (const operation of activeOperations) total += operation.bufferedBytes;
        return total;
    }

    /**
     * Reserve incoming foreground pixels before publishing a cache entry or adopting encoded work.
     * @param {string} src Exact source whose decoded pixels are still unaccounted for.
     * @param {LightboxDecodedLoadOptions} options Source geometry and representation.
     * @returns {boolean} Whether existing mandatory resources leave room for the decode estimate.
     */
    function canReserveDecoded(src, options) {
        if (presentationSurfaces.has(src)) return true;
        const hint = workload.get(src);
        const additional = estimateDecodedBytes(positiveInteger(options.width) || hint?.width,
            positiveInteger(options.height) || hint?.height, options.kind || hint?.kind);
        if (estimatedBytes() + additional > absoluteBudgetCeilingBytes) {
            trim(additional, src, 0, absoluteBudgetCeilingBytes, false);
        }
        return estimatedBytes() + additional <= absoluteBudgetCeilingBytes;
    }

    /**
     * Admit observed decoded dimensions under the current ownership and budget.
     * @param {string} src Exact source being prepared.
     * @param {LightboxResourceCacheEntry} entry Current shared preparation.
     * @param {HTMLImageElement} image Native image exposing its observed dimensions.
     * @param {boolean} speculative Whether only speculative interests remain.
     * @returns {boolean} Whether the owner can proceed to native decode.
     */
    function admitImage(src, entry, image, speculative) {
        const width = image.naturalWidth;
        const height = image.naturalHeight;
        const observed = estimateDecodedBytes(width, height, entry.kind);
        const replacesReservation = !presentationSurfaces.has(src)
            && (!(entry.deferredDecode || entry.finishEncoded) || entry.consumers.size);
        const reserved = entry.bytes || estimateDecodedBytes(entry.width, entry.height, entry.kind);
        const additional = observed - (replacesReservation ? reserved : 0);
        const byteLimit = speculative ? effectiveBudgetBytes : absoluteBudgetCeilingBytes;
        const surface = estimatePresentationBytes(width, height, entry.kind);
        if (observed + surface > absoluteBudgetCeilingBytes) return false;
        trim(additional, speculative ? src : '', 0, byteLimit);
        if (estimatedBytes() + additional > byteLimit) return false;
        entry.bytes = observed;
        recordPeaks();
        return true;
    }

    /**
     * Count the encoded bytes behind the reusable native image URLs.
     * @returns {number} Encoded bytes owned by reusable response-backed images.
     */
    function reusableResponseBytes() {
        let total = 0;
        for (const size of reusableResponseUrls.values()) total += size;
        return total;
    }

    /**
     * Revoke a reusable image's object URL when its cache owner retires it.
     * @param {HTMLImageElement|null} image Retired reusable node.
     * @returns {void} Releases the response URL registration exactly once.
     */
    function releaseDecodeUrl(image) {
        const url = image && responseSources.get(image)?.decodeSrc;
        if (url && reusableResponseUrls.delete(url)) URL.revokeObjectURL(url);
    }

    /**
     * Count encoded originals retained alongside the decoded working set.
     * @returns {number} Retained speculative response bytes.
     */
    function preloadedEncodedBytes() {
        let total = 0;
        for (const entry of cache.values()) total += entry.warmBody?.size || 0;
        return total;
    }

    /**
     * Load and decode one detached image while owning all its listeners and cancellation.
     * @param {string} src Exact authorized URL supplied by the coordinator.
     * @param {LightboxFreshLoadOptions} options Decode priority, optional signal, and cache result label.
     * @return {Promise<HTMLImageElement>} Resolves with a decoded image with positive natural dimensions; rejects on load, decode, or cancellation failure.
     */
    function loadFresh(src, options = {}) {
        if (disposed) {
            return Promise.reject(abortError());
        }
        if (!src) {
            return Promise.reject(new Error('Missing lightbox image source.'));
        }
        const operation = createOperation(options.signal, 'detached-image');
        const priority = options.priority || '';
        const cacheResult = options.cacheResult || '';
        let imageObserver = options.onImage || null;
        const deadlineMs = Number.isFinite(options.deadlineMs) && options.deadlineMs > 0
            ? options.deadlineMs
            : firstLoadDeadlineMs;
        const deadline = scheduler.setTimeout(() => {
            operation.deadlineExceeded = true;
            operation.cancel();
        }, deadlineMs);
        return new Promise((resolve, reject) => {
            let image;
            let settled = false;
            const cleanup = (retireImage) => {
                const releasedImage = image;
                image = null;
                if (releasedImage) {
                    releasedImage.onload = null;
                    releasedImage.onerror = null;
                }
                const observer = imageObserver;
                imageObserver = null;
                report(observer || (() => {}), null);
                operation.controller.signal.removeEventListener('abort', cancel);
                scheduler.clearTimeout(deadline);
                operation.cleanup();
                if (retireImage) releaseRetiredImage(releasedImage);
            };
            const finishError = (error) => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup(true);
                report(onLoadEvent, {name: error?.name === 'AbortError' ? 'aborted' : (error?.name === 'TimeoutError' ? 'timed-out' : 'failed'), src, priority});
                reject(error);
            };
            const cancel = () => {
                if (settled) {
                    return;
                }
                finishError(operation.deadlineExceeded ? deadlineError() : abortError());
            };
            if (operation.controller.signal.aborted) {
                cancel();
                return;
            }
            operation.controller.signal.addEventListener('abort', cancel, {once: true});
            try {
                image = createImage();
                image.decoding = 'async';
                image.loading = 'eager';
                if ('fetchPriority' in image && priority) {
                    image.fetchPriority = priority;
                }
                imageObserver?.(image);
                image.onload = () => {
                    if (settled || !image) return;
                    Promise.resolve().then(() => {
                        if (settled || !image) return null;
                        if (options.admitImage && !options.admitImage(image)) {
                            throw new Error('Lightbox image exceeds the resource budget.');
                        }
                        return decodeImage(image);
                    }).then(() => {
                        if (settled || !image) return;
                        if (operation.controller.signal.aborted) {
                            cancel();
                            return;
                        }
                        if (image.naturalWidth <= 0 || image.naturalHeight <= 0) {
                            finishError(new Error('Lightbox image load failed.'));
                            return;
                        }
                        const decodedImage = image;
                        settled = true;
                        cleanup(false);
                        if (cacheResult) {
                            cacheResults.set(decodedImage, cacheResult);
                        }
                        report(onLoadEvent, {name: 'completed', src, priority, width: decodedImage.naturalWidth || 0, height: decodedImage.naturalHeight || 0});
                        resolve(decodedImage);
                    }).catch((error) => finishError(error));
                };
                image.onerror = () => finishError(new Error('Lightbox image load failed.'));
                if (options.decodeSrc) responseSources.set(image, {src, decodeSrc: options.decodeSrc});
                image.src = options.decodeSrc || src;
                report(onLoadEvent, {name: 'started', src, priority});
            } catch (error) {
                finishError(error);
            }
        });
    }

    /**
     * Remove a retired detached IMG's native viewport listener in Chromium.
     * Blink's parentless IMG removal does not always unregister that listener;
     * moving the source-less node into and back out of a disconnected fragment
     * invokes RemovedFrom without connecting it or issuing another request.
     * @param {HTMLImageElement|null|undefined} image Retired detached image node.
     * @return {void} Clears its source and performs fragment detach when available.
     */
    function releaseRetiredImage(image) {
        if (!image) return;
        if (image.parentNode) return;
        try {
            image.removeAttribute?.('src');
        } catch (error) {
            // Retirement continues if a custom image stub rejects attribute removal.
        }
        const document = image.ownerDocument;
        if (typeof document?.createDocumentFragment !== 'function') return;
        let fragment = null;
        try {
            fragment = document.createDocumentFragment();
            fragment.appendChild(image);
            fragment.removeChild(image);
        } catch (error) {
            if (fragment && image.parentNode === fragment) {
                try {
                    fragment.removeChild(image);
                } catch (detachError) {
                    // Best-effort native listener release must not mask load failure.
                }
            }
        }
    }

    /**
     * Decode the exact fetched bytes with the same native image owner as direct loads.
     * @param {string} src Authorized source URL used for ownership and diagnostics.
     * @param {Blob} body Unchanged image bytes from the authorized response.
     * @param {LightboxFreshLoadOptions} options Native preparation and cancellation options.
     * @returns {Promise<HTMLImageElement>} Decoded image retaining its authorized source identity.
     */
    async function decodeResponseBody(src, body, options) {
        const decodeSrc = URL.createObjectURL(body);
        reusableResponseUrls.set(decodeSrc, body.size);
        const sourceEpoch = epoch;
        let retained = false;
        try {
            const image = await loadFresh(src, {...options, decodeSrc});
            if (sourceEpoch !== epoch || disposed || options.signal?.aborted) throw abortError();
            retained = options.retainDecodeUrl === true;
            return image;
        } finally {
            if (!retained && reusableResponseUrls.delete(decodeSrc)) URL.revokeObjectURL(decodeSrc);
        }
    }

    /**
     * Load one caller-supplied URL with Fetch byte progress and native image decode.
     * @param {string} src Exact authorized URL supplied by the quality coordinator.
     * @param {LightboxTrackedLoadOptions} options Transfer priority, cancellation, progress, and result label.
     * @return {Promise<HTMLImageElement|null>} Decoded image, or null when only HTTP warming was requested.
     */
    function loadTracked(src, options = {}) {
        if (disposed) {
            return Promise.reject(abortError());
        }
        if (!src) {
            return Promise.reject(new Error('Missing lightbox image source.'));
        }
        const deadlineMs = options.deadlineMs ?? trackedLoadDeadlineMs;
        const operation = createOperation(options.signal, 'tracked-request');
        const deadline = scheduler.setTimeout(() => {
            operation.deadlineExceeded = true;
            cancel();
        }, deadlineMs);
        let reader = null;
        const cancel = () => {
            operation.controller.abort();
            if (reader) {
                try {
                    Promise.resolve(reader.cancel()).catch(() => undefined);
                } catch (error) {
                    // A broken stream cancel hook must not prevent operation cleanup.
                }
            }
        };
        operation.cancel = cancel;
        const reportProgress = (loaded, total, complete = false) => report(options.onProgress, loaded, total, complete);
        const speculative = () => options.hasForeground && !options.hasForeground();
        const canBuffer = (bytes) => {
            const background = speculative();
            if (background && bytes > encodedAllowance(src)) return false;
            const additional = bytes * responseAssemblyCopies - operation.bufferedBytes;
            const byteLimit = background ? effectiveBudgetBytes : absoluteBudgetCeilingBytes;
            if (estimatedBytes() + additional > byteLimit) {
                trim(additional, background ? src : '');
            }
            return estimatedBytes() + additional <= byteLimit;
        };
        const transfer = async () => {
            if (operation.controller.signal.aborted) {
                throw abortError();
            }
            const response = await fetchImpl(src, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'default',
                signal: operation.controller.signal,
                ...(options.priority ? {priority: options.priority} : {}),
            });
            if (!response.ok) {
                throw new Error('Lightbox image load failed.');
            }
            // Fetch exposes content-decoded chunks. An encoded Content-Length
            // measures different bytes and cannot supply their denominator.
            const encoding = response.headers?.get?.('Content-Encoding')?.trim().toLowerCase();
            const length = response.headers?.get?.('Content-Length')?.trim() || '';
            const size = /^\d+$/.test(length) ? Number(length) : 0;
            const declaredTotal = (!encoding || encoding === 'identity') && Number.isSafeInteger(size) ? size : 0;
            const supportsStreaming = typeof response.body?.getReader === 'function';
            const cacheControl = response.headers?.get?.('Cache-Control') || '';
            const vary = response.headers?.get?.('Vary') || '';
            const maxAge = Number(cacheControl.match(/(?:^|,)\s*max-age\s*=\s*([1-9]\d*)(?:\s*,|\s*$)/i)?.[1] || 0);
            const age = Number(response.headers?.get?.('Age') || 0);
            const responseDate = Date.parse(response.headers?.get?.('Date') || '');
            const apparentAge = Number.isFinite(responseDate) ? Math.max(0, Date.now() - responseDate) : 0;
            const freshnessMs = maxAge * 1000 - Math.max(apparentAge, age * 1000);
            const cacheable = vary.trim() !== '*'
                && !/(?:^|,)\s*no-(?:store|cache)(?:\s*[,=]|\s*$)/i.test(cacheControl)
                && Number.isSafeInteger(freshnessMs) && Number.isSafeInteger(age) && age >= 0 && freshnessMs > 0;
            const cacheableUntil = cacheable ? now() + freshnessMs : 0;
            report(options.onCacheableUntil, cacheableUntil);
            // Encoded admission uses the same privacy policy for speculative
            // warming and a foreground flight relinquished by navigation.
            if (!supportsStreaming || !canBuffer(declaredTotal)
                || (speculative() && options.shouldWarmBody?.() && (!cacheable || !declaredTotal))) {
                await response.body?.cancel();
                if (!speculative()) throw new Error('Lightbox image response cannot be buffered.');
                return null;
            }
            let loaded = 0;
            reportProgress(0, declaredTotal);
            const chunks = [];
            reader = response.body.getReader();
            try {
                while (true) {
                    if (operation.controller.signal.aborted) throw abortError();
                    const result = await reader.read();
                    if (result.done) break;
                    loaded += result.value?.byteLength || 0;
                    if (!canBuffer(loaded) || (speculative() && declaredTotal && loaded > declaredTotal)) {
                        await reader.cancel();
                        if (!speculative()) throw new Error('Lightbox image response exceeds the resource budget.');
                        return null;
                    }
                    if (result.value) chunks.push(result.value);
                    operation.bufferedBytes = loaded;
                    recordPeaks();
                    reportProgress(loaded, loaded <= declaredTotal ? declaredTotal : 0);
                }
            } finally {
                try {
                    reader.releaseLock();
                } catch (error) {
                    // A cancelled stream may already have released its reader.
                }
                reader = null;
            }
            if (operation.controller.signal.aborted) throw abortError();
            if (!canBuffer(loaded)) {
                if (!speculative()) throw new Error('Lightbox image response exceeds the resource budget.');
                return null;
            }
            const warm = options.shouldWarmBody?.() && speculative();
            if (warm && (cacheableUntil <= now() || loaded !== declaredTotal)) return null;
            operation.bufferedBytes = loaded * responseAssemblyCopies;
            recordPeaks();
            const responseBody = new Blob(chunks, {type: response.headers?.get?.('Content-Type') || ''});
            chunks.length = 0;
            operation.bufferedBytes = responseBody.size;
            if (warm) {
                operation.bufferedBytes = 0;
                options.onWarmBody(responseBody);
                reportProgress(loaded, loaded, true);
                return null;
            }
            reportProgress(loaded, loaded, true);
            operation.fetching = false;
            operation.bufferedBytes = 0;
            return decodeResponseBody(src, responseBody, {
                priority: options.priority || 'high', signal: operation.controller.signal,
                cacheResult: options.cacheResult || 'miss', onImage: options.onImage, deadlineMs,
                retainDecodeUrl: options.retainDecodeUrl, admitImage: options.admitImage,
            });
        };
        return transfer().then((image) => image).catch((error) => {
            const failure = operation.deadlineExceeded ? deadlineError() : error;
            if (operation.fetching && failure?.name !== 'AbortError') {
                report(onLoadEvent, {name: operation.deadlineExceeded ? 'timed-out' : 'failed', src});
            }
            throw failure;
        }).finally(() => { scheduler.clearTimeout(deadline); operation.cleanup(); });
    }

    /**
     * Remove one hidden-page cache cleanup timer when visibility or lifecycle changes.
     * @return {void} Clears the active one-shot timer if present.
     */
    function clearHiddenTimer() {
        if (hiddenCleanupTimer === null) {
            return;
        }
        scheduler.clearTimeout(hiddenCleanupTimer);
        hiddenCleanupTimer = null;
    }

    /**
     * Schedule the earliest visible idle expiry for an unpinned settled source.
     * @return {void} Creates or clears the single settled-entry idle timer.
     */
    function scheduleIdleCleanup() {
        if (idleCleanupTimer !== null) scheduler.clearTimeout(idleCleanupTimer);
        idleCleanupTimer = null;
        if (disposed) return;
        let nextExpiry = Infinity;
        for (const [src, entry] of cache) {
            if (entry.settled && !isPinned(src)) {
                nextExpiry = Math.min(nextExpiry, entry.lastUsedAt + effectiveIdleMs,
                    entry.warmBody ? entry.cacheableUntil : Infinity);
            }
        }
        if (!Number.isFinite(nextExpiry)) return;
        idleCleanupTimer = scheduler.setTimeout(() => {
            idleCleanupTimer = null;
            sweep();
        }, Math.max(0, nextExpiry - now()));
    }

    /**
     * Load a reusable cache miss and retain only a null-settling copy for later retry.
     * @param {string} src Exact caller-supplied URL key.
     * @param {LightboxDecodedLoadOptions} options Foreground request options.
     * @param {string} reason Bounded insertion reason.
     * @param {boolean} [deferredDecode=false] Keep encoded bytes until a foreground consumer takes ownership.
     * @param {Blob|null} [warmBody=null] Previously transferred original selected for foreground decode.
     * @return {LightboxResourceCacheEntry} Shared foreground image flight entry.
     */
    function startDecodedMiss(src, options, reason, deferredDecode = false, warmBody = null) {
        const insertionEpoch = epoch;
        const flightController = new AbortController();
        const entryState = {image: null, priority: options.priority || 'high'};
        let entry = null;
        const transfer = {sample: warmBody ? [warmBody.size, warmBody.size] : null,
            complete: warmBody !== null, listeners: new Set()};
        const trackKnownOriginal = options.speculative && options.kind === 'full' && workload.get(src)?.encodedBytes;
        const load = options.onProgress || deferredDecode || trackKnownOriginal ? loadTracked : loadFresh;
        const hasForeground = () => entry ? entry.consumers.size > 0 : !options.speculative;
        const loadOptions = {
            priority: entryState.priority,
            cacheResult: options.cacheResult || (options.speculative && load === loadFresh ? '' : 'miss'),
            signal: flightController.signal,
            retainDecodeUrl: true,
            deadlineMs: reason === 'load-cache-retry' ? retryLoadDeadlineMs : firstLoadDeadlineMs,
            hasForeground,
            admitImage: (image) => cache.get(src) === entry && admitImage(src, entry, image, !hasForeground()),
            shouldWarmBody: () => deferredDecode || Boolean(entry?.finishEncoded),
            onCacheableUntil: (expiresAt) => { if (entry) entry.cacheableUntil = expiresAt; },
            onWarmBody: (body) => {
                if (cache.get(src) !== entry || entry.epoch !== epoch) return;
                entry.deferredDecode = true;
                entry.warmBody = body;
            },
            onImage: (image) => {
                if (image && entry?.deferredDecode) entry.deferredDecode = false;
                entryState.image = image;
                if (image && 'fetchPriority' in image) image.fetchPriority = entryState.priority;
            },
            onProgress: (loaded, total, complete) => {
                transfer.complete = complete;
                transfer.sample = [loaded, total];
                transfer.listeners.forEach((listener) => report(listener, loaded, total));
            },
        };
        const foreground = warmBody ? decodeResponseBody(src, warmBody, loadOptions) : load(src, loadOptions);
        const reusable = foreground.catch((error) => {
            if (entry) entry.failure = error;
            return null;
        });
        entry = remember(src, reusable, insertionEpoch, reason, deferredDecode, options);
        entry.flightController = flightController;
        if (load === loadTracked || warmBody) entry.transfer = transfer;
        entry.image = entryState.image;
        entry.promote = () => {
            entryState.priority = 'high';
            if (entryState.image && 'fetchPriority' in entryState.image) entryState.image.fetchPriority = 'high';
        };
        return entry;
    }

    /**
     * Attach one cancellable foreground consumer to a shared exact-URL flight.
     * @param {string} src Exact source URL for diagnostic context.
     * @param {LightboxResourceCacheEntry} entry Shared pending or settled cache entry.
     * @param {AbortSignal|null} signal This consumer's cancellation signal.
     * @param {LightboxDecodedLoadOptions} options Priority and cache-result observer.
     * @return {Promise<HTMLImageElement|null>} This consumer's result or null sentinel.
     */
    function consumeEntry(src, entry, signal, options) {
        if (entry.consumers.size || (options?.cacheResult === 'hit' && !entry.settled)) sharedFlights += 1;
        const consumer = new AbortController();
        entry.consumers.add(consumer);
        const abort = () => consumer.abort();
        if (signal?.aborted) consumer.abort();
        else signal?.addEventListener?.('abort', abort, {once: true});
        const onProgress = (loaded, total) => report(options?.onProgress, loaded, total);
        const promise = new Promise((resolve, reject) => {
            let finished = false;
            const finish = (fn, value) => {
                if (finished) return;
                finished = true;
                consumer.signal.removeEventListener('abort', onAbort);
                signal?.removeEventListener?.('abort', abort);
                entry.consumers.delete(consumer);
                entry.transfer?.listeners.delete(onProgress);
                evictOutOfWindowFull();
                if (!entry.consumers.size && !entry.speculativeConsumers.size && !entry.settled
                    && !entry.finishEncoded) entry.flightController?.abort();
                if (!entry.consumers.size && entry.speculativeConsumers.size && !entry.settled && !entry.finishEncoded) {
                    // Same-task exact-source adoption attaches the replacement consumer first.
                    queueMicrotask(() => {
                        if (cache.get(src) !== entry || entry.consumers.size || entry.settled || entry.finishEncoded) return;
                        const [loaded, total] = entry.transfer?.sample || [];
                        if (estimatedBytes() > effectiveBudgetBytes || Math.max(loaded || 0, total || 0) > encodedAllowance(src)) {
                            entry.flightController?.abort();
                        }
                    });
                }
                fn(value);
                if (!entry.consumers.size && entry.settled) trim();
            };
            const onAbort = () => finish(reject, abortError());
            if (consumer.signal.aborted) { onAbort(); return; }
            consumer.signal.addEventListener('abort', onAbort, {once: true});
            if (options?.onProgress && entry.transfer) {
                entry.transfer.listeners.add(onProgress);
                if (entry.transfer.sample) onProgress(...entry.transfer.sample);
            }
            entry.promise.then((image) => {
                if (disposed || entry.epoch !== epoch) { finish(reject, abortError()); return; }
                if (image) { cacheResults.set(image, options?.cacheResult || entry.cacheResult || 'hit'); finish(resolve, image); return; }
                finish(resolve, null);
            }, (error) => finish(reject, error));
        });
        if (options?.priority === 'high') entry.promote?.();
        return promise;
    }

    /**
     * Join or start the single foreground retry shared by all failed-flight consumers.
     * @param {string} src Exact source URL being retried.
     * @param {LightboxResourceCacheEntry} failedEntry Reusable failed source entry.
     * @param {LightboxDecodedLoadOptions} options Foreground cancellation and priority.
     * @return {Promise<HTMLImageElement>} Retried decoded image or a rejection.
     */
    function retryFailedEntry(src, failedEntry, options) {
        if (options.signal?.aborted || disposed || failedEntry.epoch !== epoch) return Promise.reject(abortError());
        let retryEntry = cache.get(src);
        if (!retryEntry || retryEntry === failedEntry) {
            if (failedEntry.retryStarted) return Promise.reject(new Error('Lightbox image load failed.'));
            if (!canReserveDecoded(src, options)) {
                return Promise.reject(new Error('Lightbox image exceeds the resource budget.'));
            }
            failedEntry.retryStarted = true;
            retries += 1;
            retryEntry = startDecodedMiss(src, options, 'load-cache-retry');
            retryEntry.retryStarted = true;
        }
        return consumeEntry(src, retryEntry, options.signal || null, {...options, cacheResult: 'miss'}).then((image) => {
            if (image) return image;
            if (cache.get(src) === retryEntry && retryEntry.epoch === epoch) {
                cache.delete(src);
                scheduleIdleCleanup();
            }
            throw retryEntry.failure || new Error('Lightbox image load failed.');
        });
    }

    /**
     * Wait for one speculative consumer while sharing the source transfer.
     * @param {LightboxResourceCacheEntry} entry Shared pending or settled source.
     * @param {AbortSignal|null} signal Queue item's cancellation signal.
     * @return {Promise<HTMLImageElement|null>} Decoded image or null after cancellation or failure.
     */
    function consumeSpeculativeEntry(entry, signal) {
        const interest = {};
        entry.speculativeConsumers.add(interest);
        const release = () => {
            if (!entry.speculativeConsumers.delete(interest)) return false;
            if (!entry.consumers.size && !entry.speculativeConsumers.size && !entry.settled && !entry.finishEncoded) {
                entry.flightController?.abort();
            }
            return true;
        };
        if (!signal) {
            entry.promise.then(release, release);
            return entry.promise;
        }
        return new Promise((resolve) => {
            const finish = (image) => {
                if (!release()) return;
                signal.removeEventListener('abort', onAbort);
                resolve(image);
            };
            const onAbort = () => finish(null);
            if (signal.aborted) {
                onAbort();
                return;
            }
            signal.addEventListener('abort', onAbort, {once: true});
            entry.promise.then(finish, onAbort);
        });
    }

    /**
     * Decode one exact source URL through the reusable cache, retrying null entries for foreground use.
     * @param {string} src Exact authorized URL supplied by the coordinator.
     * @param {LightboxDecodedLoadOptions} options Decode priority, per-consumer cancellation and cache-result observer.
     * @return {Promise<HTMLImageElement>} Decoded image or a rejected load.
     */
    function loadDecoded(src, options = {}) {
        if (!src) {
            return Promise.reject(new Error('Missing lightbox image source.'));
        }
        if (disposed) {
            return Promise.reject(abortError());
        }
        if (options.signal?.aborted) return Promise.reject(abortError());
        const hint = workload.get(src);
        const width = positiveInteger(options.width) || hint?.width;
        const height = positiveInteger(options.height) || hint?.height;
        const kind = options.kind || hint?.kind;
        if (estimateDecodedBytes(width, height, kind) + estimatePresentationBytes(width, height, kind)
            > absoluteBudgetCeilingBytes) {
            return Promise.reject(new Error('Lightbox image exceeds the resource budget.'));
        }
        const entry = useEntry(src);
        if (!entry || (entry.deferredDecode && entry.settled)) {
            if (!canReserveDecoded(src, options)) {
                return Promise.reject(new Error('Lightbox image exceeds the resource budget.'));
            }
            const requestEpoch = epoch;
            cacheMisses += 1;
            report(options.onCacheResult, 'miss', src);
            report(onCacheEvent, {name: 'miss', src});
            if (disposed || requestEpoch !== epoch) return Promise.reject(abortError());
            const warmBody = entry?.cacheableUntil > now() ? entry.warmBody || null : null;
            if (entry) delete entry.warmBody;
            const created = startDecodedMiss(src, options, 'load-fresh', false, warmBody);
            return consumeEntry(src, created, options.signal || null, {...options, cacheResult: 'miss'}).then((image) => image || retryFailedEntry(src, created, options));
        }
        if ((entry.deferredDecode || entry.finishEncoded) && !entry.consumers.size
            && !canReserveDecoded(src, entry)) {
            return Promise.reject(new Error('Lightbox image exceeds the resource budget.'));
        }
        if (options.kind) entry.kind = options.kind;
        if (options.width) entry.width = options.width;
        if (options.height) entry.height = options.height;
        report(onCacheEvent, {name: 'lookup', src, result: entry.settled ? 'ready' : 'pending'});
        return consumeEntry(src, entry, options.signal || null, {...options, cacheResult: 'hit'}).then((image) => {
            if (image) {
                cacheHits += 1;
                cacheResults.set(image, 'hit');
                report(options.onCacheResult, 'hit', src);
                return image;
            }
            if (epoch !== entry.epoch || disposed) {
                throw abortError();
            }
            if (cache.get(src) === entry && entry.warmBody) return loadDecoded(src, options);
            report(options.onCacheResult, 'miss', src);
            report(onCacheEvent, {name: 'miss', src});
            return retryFailedEntry(src, entry, options);
        });
    }

    /**
     * Warm one supplied source through the reusable cache, converting load failures to null.
     * @param {string} src Exact authorized URL supplied by the preload coordinator.
     * @param {LightboxPreloadOptions} options Priority, queue signal, and bounded diagnostic reason.
     * @return {Promise<HTMLImageElement|null>} Reusable decoded image or null for HTTP warming, failure, cancellation, or deferred admission.
     */
    function preload(src, options = {}) {
        if (!src || disposed || options.signal?.aborted
            || (options.kind === 'full' && preemptedOriginals.has(src))) {
            return Promise.resolve(null);
        }
        const entry = useEntry(src);
        if (entry) {
            return consumeSpeculativeEntry(entry, options.signal || null);
        }
        if (presentationSurfaces.has(src)) return Promise.resolve(null);
        const sourceKind = options.kind || 'preview';
        const hasDimensions = positiveInteger(options.width) && positiveInteger(options.height);
        if (sourceKind === 'full' && !hasDimensions) {
            report(onCacheEvent, {name: 'deferred', src, reason: 'unknown-full-dimensions'});
            return Promise.resolve(null);
        }
        const requestedBytes = estimateDecodedBytes(options.width, options.height, sourceKind);
        const manifestBytes = workload.get(src)?.encodedBytes || 0;
        const transferBytes = manifestBytes * responseAssemblyCopies;
        const reservation = requestedBytes + transferBytes;
        if (reservation <= effectiveBudgetBytes) trim(reservation, src, 1);
        const reason = reservation > effectiveBudgetBytes ? 'oversized-speculation'
            : cache.size + 1 > limit() ? 'entry-limit'
            : estimatedBytes() + reservation > effectiveBudgetBytes ? 'memory-pressure' : '';
        const deferredDecode = Boolean(reason && reason !== 'entry-limit' && cache.size < limit()
            && sourceKind === 'full' && options.allowHttpWarm && estimatedBytes() + transferBytes < effectiveBudgetBytes);
        if (reason && !deferredDecode) {
            report(onCacheEvent, {name: 'deferred', src, reason});
            return Promise.resolve(null);
        }
        const preloadEntry = startDecodedMiss(src, {...options, priority: options.priority || 'low', speculative: true},
            deferredDecode ? 'adjacent-encoded' : options.reason || 'preload', deferredDecode);
        if (preloadEntry.transfer) {
            const observer = (loaded, total) => {
                if (!options.signal?.aborted) report(options.onProgress, loaded, total);
            };
            preloadEntry.transfer.listeners.add(observer);
            preloadEntry.promise.then(() => preloadEntry.transfer.listeners.delete(observer));
        }
        recordPeaks();
        const speculativeResult = consumeSpeculativeEntry(preloadEntry, options.signal || null);
        evictOutOfWindowFull();
        return speculativeResult;
    }

    /**
     * Update hidden-page state and schedule one bounded release of settled entries.
     * @param {boolean} hidden Whether the page is hidden.
     * @param {boolean} isViewerOpen Whether the lightbox is currently open.
     * @return {void} Cancels or creates the single idle-age release timer.
     */
    function setHidden(hidden, isViewerOpen) {
        documentHidden = Boolean(hidden);
        viewerOpen = Boolean(isViewerOpen);
        clearHiddenTimer();
        if (!documentHidden) {
            sweep();
            return;
        }
        if (!viewerOpen || disposed) {
            return;
        }
        const scheduledEpoch = epoch;
        const timer = scheduler.setTimeout(() => {
            // A canceled callback cannot release a reopened cache or retire its replacement timer.
            if (hiddenCleanupTimer !== timer || epoch !== scheduledEpoch) {
                return;
            }
            hiddenCleanupTimer = null;
            if (documentHidden && viewerOpen && !disposed) {
                sweep({releaseAllSettled: true});
            }
        }, effectiveIdleMs);
        hiddenCleanupTimer = timer;
    }

    /**
     * Return a non-mutating cache state for one exact URL key.
     * @param {string} src Exact URL to inspect.
     * @return {'cached'|'pending'|null} Current ready or active cache state, or null for unavailable entries.
     */
    function cacheStatus(src) {
        const entry = cache.get(src);
        if (!entry || entry.flightController?.signal.aborted) return null;
        if (!entry.settled) return 'pending';
        if (!entry.image) return null;
        return isPinned(src) || now() - entry.lastUsedAt < effectiveIdleMs ? 'cached' : null;
    }

    /**
     * Inspect transfer progress without touching cache age or adding an owner.
     * @param {string} src Exact authorized source URL.
     * @return {{loaded:number,total:number,complete:boolean,failed:boolean}|null} Last sample or an unavailable flight.
     */
    function transferStatus(src) {
        const entry = cache.get(src);
        if (!entry?.transfer || entry.flightController.signal.aborted) return null;
        const [loaded, total] = entry.transfer.sample || [0, 0];
        return {loaded, total, complete: entry.transfer.complete, failed: entry.settled && !entry.image && (!entry.deferredDecode || Boolean(entry.failure))};
    }

    /**
     * Check whether streaming an adjacent original's short tail can save a useful body.
     * @param {string} src Exact authorized neighboring original URL.
     * @returns {boolean} The body is in flight, fresh and within the shared allowance.
     */
    function canFinishOriginal(src) {
        const entry = cache.get(src);
        const progress = transferStatus(src);
        if (!entry || entry.kind !== 'full' || entry.settled || !progress || progress.complete
            || !(entry.cacheableUntil > now()) || progress.total <= progress.loaded) return false;
        const remaining = progress.total - progress.loaded;
        const decoded = !presentationSurfaces.has(src) && !entry.deferredDecode
            && (!entry.finishEncoded || entry.consumers.size) ? entry.bytes : 0;
        const projected = estimatedBytes() - progress.loaded - decoded + progress.total * responseAssemblyCopies;
        return remaining <= manualOriginalTailBytes && remaining <= progress.loaded
            && progress.total <= encodedAllowance(src) && projected <= effectiveBudgetBytes;
    }

    /**
     * Keep an adjacent short tail owned before navigation cancels the previous foreground.
     * @param {string} src Exact authorized selected original, or empty outside manual fullscreen.
     * @param {string[]} neighbors Authorized immediate originals in reuse preference order, empty by default.
     * @param {string} previous Exact original of the retiring navigation, defaulting to the last manual selection.
     * @returns {(function():void)|null} Releases a temporary exact-source interest after foreground attaches, or null when no bridge is needed.
     */
    function prioritizeManualOriginal(src, neighbors = [], previous = manualOriginalSrc) {
        if (src !== manualOriginalSrc) preemptedOriginals.clear();
        manualOriginalSrc = src;
        const selected = src ? cache.get(src) : null;
        const bridge = selected?.flightController && !selected.settled
            && !selected.flightController.signal.aborted ? new AbortController() : null;
        if (bridge) void consumeSpeculativeEntry(selected, bridge.signal);
        const release = bridge ? () => bridge.abort() : null;
        const foregroundNeedsBytes = Boolean(src && cacheStatus(src) !== 'cached'
            && !(selected?.warmBody && selected.cacheableUntil > now())
            && !(bridge && selected.transfer?.complete) && !presentationSurfaces.has(src));
        const retained = neighbors.find(neighbor =>
            neighbor !== src && (foregroundNeedsBytes || neighbor === previous || neighbor === finishingOriginalSrc)
            && canFinishOriginal(neighbor)) || '';
        const released = finishingOriginalSrc && finishingOriginalSrc !== retained
            ? cache.get(finishingOriginalSrc) : null;
        if (released) {
            released.finishEncoded = false;
            if (!released.settled && !released.consumers.size && !released.speculativeConsumers.size) {
                released.flightController?.abort();
            }
        }
        finishingOriginalSrc = retained;
        const finisher = cache.get(retained);
        if (finisher && !finisher.settled) finisher.finishEncoded = true;

        // A partly read foreground that just lost its consumer should not
        // immediately start a fresh speculative response from byte zero.
        const departed = previous !== src && previous !== retained && neighbors.includes(previous)
            ? transferStatus(previous) : null;
        if (departed && !departed.complete && departed.loaded > 0) preemptedOriginals.add(previous);
        if (!foregroundNeedsBytes) return release;

        for (const [other, entry] of cache) {
            if (other === src || other === retained || entry.kind !== 'full' || entry.consumers.size
                || !entry.transfer || entry.transfer.complete || entry.settled
                || entry.flightController?.signal.aborted) continue;
            // Fetch cannot reprioritize an issued request. Stop this competing
            // preload and suppress its speculative restart for the same intent.
            preemptedOriginals.add(other);
            entry.flightController.abort();
        }
        return release;
    }

    /**
     * Check whether the manual handoff still occupies the speculative original slot.
     * @returns {boolean} True for one live adjacent response with a short tail.
     */
    function hasFinishingOriginal() {
        const entry = cache.get(finishingOriginalSrc);
        return Boolean(entry?.finishEncoded && finishingOriginalSrc !== manualOriginalSrc
            && !entry.settled && !entry.flightController.signal.aborted && !entry.transfer.complete);
    }

    /**
     * Return whether one exact URL currently has a reusable cache entry.
     * @param {string} src Exact URL to inspect.
     * @return {boolean} Whether a cache entry currently owns the URL.
     */
    function hasCached(src) {
        return cache.has(src);
    }

    /**
     * Check a prepared image's prospective layer against the absolute shared ceiling.
     * @param {LightboxPresentationSource} target Prepared source and natural pixel dimensions.
     * @param {string|null} [replacing=null] Exact URL of one composition layer removed in the same task.
     * @returns {boolean} Whether the existing native fade can use the new layer.
     */
    function canCompose(target, replacing = null) {
        const previous = presentationSurfaces.get(replacing);
        const released = previous ? estimatePresentationBytes(previous.width, previous.height, previous.kind) : 0;
        let additional = estimatePresentationBytes(target.width, target.height, target.kind) - released;
        if (!presentationSurfaces.has(target.src) && !cache.get(target.src)?.image) {
            additional += estimateDecodedBytes(target.width, target.height, target.kind);
        }
        if (estimatedBytes() + additional > absoluteBudgetCeilingBytes) {
            trim(additional, target.src, 0, absoluteBudgetCeilingBytes, false);
        }
        return estimatedBytes() + additional <= absoluteBudgetCeilingBytes;
    }

    /**
     * Check an immediate stage replacement after outgoing layers lose their pins.
     * @param {LightboxPresentationSource} target Prepared source and natural pixel dimensions.
     * @returns {boolean} Whether the target and resources that must survive the swap fit the absolute ceiling.
     */
    function canPresentAlone(target) {
        let projected = estimatedBytes() - estimatedPresentationBytes()
            + estimatePresentationBytes(target.width, target.height, target.kind);
        if (!presentationSurfaces.has(target.src) && !cache.get(target.src)?.image) {
            projected += estimateDecodedBytes(target.width, target.height, target.kind);
        }
        if (projected <= absoluteBudgetCeilingBytes) return true;
        for (const [src, surface] of presentationSurfaces) {
            if (src !== target.src && !cache.get(src)?.image) {
                projected -= estimateDecodedBytes(surface.width, surface.height, surface.kind);
            }
        }
        for (const [src, entry] of cache) {
            if (src === target.src || !entry.settled || entry.consumers.size || presentationLeases.has(src)) continue;
            if (entry.image) {
                projected -= entry.bytes;
                const url = responseSources.get(entry.image)?.decodeSrc;
                projected -= reusableResponseUrls.get(url) || 0;
            }
            projected -= entry.warmBody?.size || 0;
        }
        return projected <= absoluteBudgetCeilingBytes;
    }

    /**
     * Publish actual live and transition image surfaces for memory accounting.
     * Type: array of LightboxPresentationSource. Units: visible image nodes.
     * Scope: current lightbox presentation. Consumers: surface estimate and
     * eviction protection. Rationale: only visible nodes add compositor memory.
     * @param {Array<LightboxPresentationSource>} sources Current protected sources.
     * @return {void} Replaces displayed surfaces and reapplies cache policy.
     */
    function setPresentationSources(sources) {
        presentationSurfaces.clear();
        for (const item of Array.isArray(sources) ? sources : []) {
            if (!item?.src) continue;
            const previous = presentationSurfaces.get(item.src);
            presentationSurfaces.set(item.src, {
                kind: item.kind || previous?.kind || 'preview',
                width: item.width || previous?.width || 0,
                height: item.height || previous?.height || 0,
                count: (previous?.count || 0) + 1,
            });
            const entry = cache.get(item.src);
            if (entry) {
                entry.kind = item.kind || entry.kind;
                entry.width = item.width || entry.width;
                entry.height = item.height || entry.height;
                if (!entry.image) entry.bytes = estimateDecodedBytes(entry.width, entry.height, entry.kind);
            }
        }
        evictOutOfWindowFull();
        trim();
        recordPeaks();
        scheduleIdleCleanup();
    }

    /**
     * Pin an exact source across preparation and presentation handoff.
     * The lease protects cache ownership but does not count a composition layer;
     * call setPresentationSources() only when the image is actually displayed.
     * @param {string} src Exact authorized source URL to retain.
     * @param {AbortSignal|null} [signal=null] Consumer cancellation that releases this lease.
     * @return {function():void} Idempotent release function for commit or abort.
     */
    function retainForPresentation(src, signal = null) {
        let released = false;
        const lease = {};
        if (!src || disposed || signal?.aborted) return () => {};
        let leases = presentationLeases.get(src);
        if (!leases) {
            leases = new Set();
            presentationLeases.set(src, leases);
        }
        leases.add(lease);
        const release = () => {
            if (released) return;
            released = true;
            signal?.removeEventListener?.('abort', release);
            activePresentationLeaseReleases.delete(release);
            leases.delete(lease);
            if (leases.size === 0) presentationLeases.delete(src);
            evictOutOfWindowFull();
            trim();
            scheduleIdleCleanup();
        };
        activePresentationLeaseReleases.add(release);
        signal?.addEventListener?.('abort', release, {once: true});
        recordPeaks();
        trim();
        return release;
    }

    /**
     * Forget a cache key after a displayed node changes its source in place.
     * Type: identity-safe URL entry removal. Units: one source key.
     * Scope: explicit live-element src mutation. Consumers: coordinator cleanup.
     * Rationale: stale nodes must not revoke a newer cached node for the URL.
     * @param {string} src Exact source URL previously associated with the node.
     * @param {HTMLImageElement} image Previously cached decoded node identity.
     * @return {boolean} True only when that exact node still owns the cache key.
     */
    function forget(src, image) {
        const entry = cache.get(src);
        if (!entry || entry.image !== image) return false;
        cache.delete(src);
        releaseDecodeUrl(image);
        presentationSurfaces.delete(src);
        scheduleIdleCleanup();
        return true;
    }

    /**
     * Set source eviction rank and immediately retire obsolete FULL entries.
     * Type: array of exact URL strings. Units: source URLs, index 0 is highest.
     * Scope: one rebase window. Consumers: trim(). Rationale: keep likely next
     * sources resident longer while stale/unranked sources yield first.
     * @param {Array<string>} sources Exact authorized URLs ordered by priority.
     * @param {Array<LightboxWorkloadSource>} [sourcesForBudget] Optional workload observed at this rebase.
     * @return {void} Replaces the eviction ranking and trims current pressure.
     */
    function setPreloadWindow(sources, sourcesForBudget) {
        if (sourcesForBudget) setWorkload(sourcesForBudget);
        preloadWindow = Array.isArray(sources) ? sources.filter((src) => typeof src === 'string') : [];
        preloadWindowConfigured = true;
        if (finishingOriginalSrc && finishingOriginalSrc !== manualOriginalSrc
            && !preloadWindow.includes(finishingOriginalSrc)) {
            const entry = cache.get(finishingOriginalSrc);
            if (entry) entry.finishEncoded = false;
            finishingOriginalSrc = '';
        }
        evictOutOfWindowFull();
        trim();
        if (estimatedBytes() > effectiveBudgetBytes) {
            for (const [src, entry] of cache) {
                if (!entry.settled && !entry.consumers.size && !isPinned(src)) {
                    entry.flightController?.abort();
                }
            }
        }
    }

    /**
     * Return the bounded cache result attached to one decoded image node.
     * @param {HTMLImageElement} image Decoded image node returned by this owner.
     * @return {string} Cache result label or unknown when none is attached.
     */
    function cacheResultFor(image) {
        return cacheResults.get(image) || 'unknown';
    }

    /**
     * Return a copied snapshot of cache and active-operation counts.
     * @return {LightboxResourceSnapshot} Frozen read-only resource counts and policy values.
     */
    function snapshot() {
        let pending = 0;
        let settled = 0;
        for (const entry of cache.values()) {
            if (entry.settled) {
                settled += 1;
            } else {
                pending += 1;
            }
        }
        let activeDetachedImageLoads = 0;
        let activeTrackedLoads = 0;
        let activeFetchTransfers = 0;
        for (const operation of activeOperations) {
            if (operation.kind === 'detached-image') {
                activeDetachedImageLoads += 1;
            } else if (operation.kind === 'tracked-request') {
                activeTrackedLoads += 1;
                activeFetchTransfers += operation.fetching ? 1 : 0;
            }
        }
        let presentationSurfaceCount = 0;
        for (const surface of presentationSurfaces.values()) presentationSurfaceCount += surface.count;
        return Object.freeze({
            entries: cache.size,
            pending,
            settled,
            limit: limit(),
            idleMs: effectiveIdleMs,
            estimatedBytes: estimatedBytes(),
            estimatedDecodedBytes: estimatedDecodedBytes(),
            estimatedPresentationBytes: estimatedPresentationBytes(),
            preloadedEncodedBytes: preloadedEncodedBytes(),
            reusableResponseBytes: reusableResponseBytes(),
            budgetBytes: effectiveBudgetBytes,
            budgetCeilingBytes: deviceBudgetCeiling,
            bufferedBytes: bufferedBytes(),
            memoryPressure: estimatedBytes() > effectiveBudgetBytes,
            deviceMemoryGiB: reportedDeviceMemory,
            presentationLeaseSources: presentationLeases.size,
            presentationSurfaces: presentationSurfaceCount,
            cacheHits,
            cacheMisses,
            sharedFlights,
            retries,
            peakEstimatedBytes,
            peakPending,
            peakActiveOperations,
            activeOperations: activeOperations.size,
            activeDetachedImageLoads,
            activeTrackedLoads,
            activeFetchTransfers,
            hiddenCleanupScheduled: hiddenCleanupTimer !== null,
            idleCleanupScheduled: idleCleanupTimer !== null,
            epoch,
            disposed,
        });
    }

    /**
     * Clear reusable entries and cancel current detached work while leaving setup reusable.
     * @return {void} Advances the epoch so late work cannot regain cache ownership.
     */
    function clear() {
        if (disposed) {
            return;
        }
        epoch += 1;
        manualOriginalSrc = '';
        finishingOriginalSrc = '';
        preemptedOriginals.clear();
        cache.clear();
        for (const url of reusableResponseUrls.keys()) URL.revokeObjectURL(url);
        reusableResponseUrls.clear();
        presentationSurfaces.clear();
        for (const release of Array.from(activePresentationLeaseReleases)) release();
        preloadWindow = [];
        setWorkload([]);
        preloadWindowConfigured = false;
        clearHiddenTimer();
        if (idleCleanupTimer !== null) scheduler.clearTimeout(idleCleanupTimer);
        idleCleanupTimer = null;
        for (const operation of Array.from(activeOperations)) {
            try {
                operation.cancel();
            } catch (error) {
                // Teardown continues even if a browser cancellation hook throws.
            }
        }
    }

    /**
     * Permanently dispose this owner and release its component-signal listener.
     * @return {void} Performs terminal idempotent cancellation and cleanup.
     */
    function dispose() {
        if (disposed) {
            return;
        }
        disposed = true;
        epoch += 1;
        manualOriginalSrc = '';
        finishingOriginalSrc = '';
        preemptedOriginals.clear();
        cache.clear();
        for (const url of reusableResponseUrls.keys()) URL.revokeObjectURL(url);
        reusableResponseUrls.clear();
        presentationSurfaces.clear();
        for (const release of Array.from(activePresentationLeaseReleases)) release();
        preloadWindow = [];
        setWorkload([]);
        preloadWindowConfigured = false;
        clearHiddenTimer();
        if (idleCleanupTimer !== null) scheduler.clearTimeout(idleCleanupTimer);
        idleCleanupTimer = null;
        for (const operation of Array.from(activeOperations)) {
            try {
                operation.cancel();
            } catch (error) {
                // Terminal cleanup must remain idempotent.
            }
        }
        signal?.removeEventListener?.('abort', dispose);
    }

    signal?.addEventListener?.('abort', dispose, {once: true});
    if (signal?.aborted) {
        dispose();
    }

    return Object.freeze({
        preload,
        loadDecoded,
        loadFresh,
        loadTracked,
        transferStatus,
        prioritizeManualOriginal,
        hasFinishingOriginal,
        setWorkload,
        sourceFor: lightboxImageSource,
        sweep,
        setHidden,
        cacheStatus,
        hasCached,
        setPresentationSources,
        canCompose,
        canPresentAlone,
        retainForPresentation,
        forget,
        setPreloadWindow,
        cacheResultFor,
        snapshot,
        clear,
        dispose,
    });
}

/**
 * Select presentation candidates while preserving ordinary preview-first behavior.
 * @param {LightboxSourceSelectionOptions} options Authorized exact candidate URLs and quality policy.
 * @returns {{primary:string,fallback:string,full:string}} Selected source and one authorized fallback.
 */
export function selectLightboxSources(options = {}) {
    const {previewSrc = '', fullSrc = '', preferFull = false} = options;
    const preview = typeof previewSrc === 'string' ? previewSrc : '';
    const full = typeof fullSrc === 'string' ? fullSrc : '';
    if (preferFull) return {primary: full || preview, fallback: '', full};
    return {primary: preview || full, fallback: preview && full && preview !== full ? full : '', full};
}

/**
 * Authorized image source candidates and fullscreen quality preference.
 * @typedef {Object} LightboxSourceSelectionOptions
 * @property {string} [previewSrc] Exact authorized preview URL.
 * @property {string} [fullSrc] Exact authorized full-quality URL.
 * @property {boolean} [preferFull] Select full quality before preview when available.
 */
