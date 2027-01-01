/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/lightbox.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Provides client-side behavior for the PHP Gallery user interface.
 *
 * Responsibilities:
 *   - Attach behavior to existing server-rendered markup
 *   - Preserve direct-photo-tag source metadata across sparse lightbox navigation
 *   - Reconcile active-image order when Smart Gallery membership is refreshed
 *   - Keep DOM interaction predictable and readable
 *   - Avoid unnecessary layout work in performance-sensitive paths
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-12-12
 */

/**
 * Public gallery tag suggestions, lightbox viewer, map overlays, and viewer dev diagnostics.
 *
 * The lightbox, fullscreen handling, GPS split-map handling, and dev overlay
 * share one coherent viewer presentation. Navigation target/generation ownership
 * belongs to lightbox-navigation-lifecycle.js; decoded-resource cache, detached
 * loads, and idle cleanup belong to lightbox-resource-lifecycle.js. Nearby
 * queue work belongs to lightbox-preload-lifecycle.js. The same guarded DOM
 * presentation handles prepared manual and automatic targets.
 *
 * Example usage from the gallery entrypoint:
 *
 * import { setupTagSuggestions, setupGalleryLightbox } from './gallery-modules/lightbox.js';
 * setupTagSuggestions();
 * setupGalleryLightbox();
 */


import {
    getGalleryMusicPlayer, stopGalleryMusicViewer,
} from './gallery-music-player.js?v=20261216-p2c-localization-v1';

/**
 * Return a translated browser string with simple placeholder replacement.
 *
 * @param {string} key Translation key emitted by the server.
 * @param {string} fallback Safe English fallback.
 * @param {Object<string, string|number>} parameters Placeholder values.
 * @return {string} Browser-facing translated text.
 */
function i18n(key, fallback, parameters = {}) {
    const root = window.PHP_GALLERY_I18N && typeof window.PHP_GALLERY_I18N === 'object' ? window.PHP_GALLERY_I18N : {};
    const strings = root.strings && typeof root.strings === 'object' ? root.strings : {};
    let text = typeof strings[key] === 'string' ? strings[key] : fallback;
    Object.entries(parameters).forEach(([name, value]) => {
        text = text.split(`{${name}}`).join(String(value));
    });
    return text;
}
export { setupTagSuggestions } from './tag-suggestions.js?v=20261214-stage5b-qualification-r3';
import { currentLightboxVoteForm, syncLightboxVote, updateLightboxVoteButtons } from './lightbox-votes.js?v=20260512-modular-lightbox-v1-20261203-r1';
import { createLightboxPreloadLifecycle } from './lightbox-preload-lifecycle.js?v=20261227-full-progress-idle-v1';
import { createLightboxNavigationLifecycle } from './lightbox-navigation-lifecycle.js?v=20261006-lightbox-navigation-v1';
import {
    createLightboxResourceLifecycle,
    LIGHTBOX_SHARED_LOAD_DEADLINE_MILLISECONDS,
    selectLightboxSources,
} from './lightbox-resource-lifecycle.js?v=20261231-adaptive-resource-budget-v2';
import { createLightboxManualTransitionControl, selectLightboxTransition }
    from './lightbox-transition-policy.js?v=20261229-lightbox-original-handoff';
import {renderPhotoDescriptionOverlay} from './description-overlay-renderer.js?v=20261210-description-overlay-v1';
import {openPublicModal, closePublicModal} from './public-modal-lifecycle.js?v=20261030-smart-paint-v5';
import {
    LIGHTBOX_ZOOM_MAX_SCALE,
    LIGHTBOX_ZOOM_MIN_SCALE,
    LIGHTBOX_ZOOM_STEP,
    LIGHTBOX_CONTENT_POLICY,
    detectLightboxContentBounds,
    createLightboxZoomState,
    lightboxZoomPercentage,
    lightboxZoomRequiredSourceWidth,
    normalizeLightboxZoomState,
    normalizeLightboxZoomQualityCandidates,
    panLightboxZoomState,
    selectLightboxZoomQualityCandidate,
    zoomLightboxStateAtAnchor,
    zoomLightboxStateAtPhotoAnchor,
    zoomLightboxStateAtRenderedAnchor,
} from './lightbox-zoom-model.js?v=20261029-content-fit-v4-20261203-r1';

import {
    galleryPresentationOptions, GALLERY_PRESENTATION_SPEEDS,
} from './gallery-presentation.js?v=20261024-short-presentation-v1';

/**
 * Refresh optional deep diagnostics every 350 milliseconds while the viewer is active.
 * Type: number. Units: milliseconds. Scope: explicit admin benchmark diagnostics.
 * Consumers: startGalleryDevModeMonitoring() interval.
 * Rationale: sample live viewer state without coupling diagnostics to animation frames.
 */
const LIGHTBOX_DEV_DIAGNOSTICS_INTERVAL_MILLISECONDS = 350;

/**
 * Bound a shared metadata range fetch and response parse.
 * Type: number. Units: milliseconds. Scope: one request for a sparse gallery range.
 * Consumers: fetchLightboxRange().
 * Rationale: a stalled metadata endpoint must release target and autoplay waits.
 */
const LIGHTBOX_METADATA_DEADLINE_MILLISECONDS = 10000;

/**
 * Give the CSS fade's end event time to arrive after the requested duration.
 * Type: number. Units: milliseconds. Scope: one active lightbox transition.
 * Consumers: waitForLightboxPresentation(). Rationale: wait for the real
 * final opacity when available and bound engines that omit transitionend.
 */
const LIGHTBOX_TRANSITION_END_GRACE_MILLISECONDS = 100;

/**
 * Bound the time to free the upper slot of an interrupted F-mode blend.
 * Type: number. Units: milliseconds per unit opacity. Scope: manual fullscreen retargeting.
 * Consumers: retargetLightboxUnderlay(). Rationale: reuse the fast fade timing scale for
 * the short leg that reduces the old upper layer before installing its replacement.
 */
const LIGHTBOX_RETARGET_CLEAR_MILLISECONDS = 80;

/**
 * Bound the contribution of the upper layer at the instant its source changes.
 * Type: number. Units: opacity fraction. Scope: manual fullscreen retargeting.
 * Consumers: retargetLightboxUnderlay(). Rationale: leave a continuous backing
 * layer while avoiding an opaque frame between the two legs of the handoff.
 */
const LIGHTBOX_RETARGET_SWAP_OPACITY = 0.02;

/**
 * Keep discrete zoom animation styling for 140 milliseconds.
 * Type: number. Units: milliseconds. Scope: button and keyboard zoom changes.
 * Consumers: animateLightboxZoomChange() transition cleanup.
 * Rationale: match the existing short visual transition window.
 */
const LIGHTBOX_ZOOM_ANIMATION_DURATION_MILLISECONDS = 140;

/**
 * Hide the fullscreen HUD 1200 milliseconds after pointer activity stops.
 * Type: number. Units: milliseconds. Scope: fullscreen lightbox HUD visibility.
 * Consumers: scheduleHideLightboxHud() timer.
 * Rationale: leave controls available briefly after interaction.
 */
const LIGHTBOX_HUD_AUTO_HIDE_DELAY_MILLISECONDS = 1200;

/**
 * Retain up to 128 accepted photo descriptions while older lazy responses settle.
 * Type: integer. Units: photo identities. Scope: one lightbox setup instance.
 * Consumers: applyConfirmedDescription() bounded revision reconciliation.
 * Rationale: cover a few adjacent metadata windows without retaining gallery-wide state.
 */
const LIGHTBOX_DESCRIPTION_ACCEPTED_CACHE_LIMIT = 128;

/**
 * Finish the mobile swipe settle transition after 190 milliseconds.
 * Type: number. Units: milliseconds. Scope: canceled or sub-threshold photo swipe.
 * Consumers: resetMobileSwipeVisuals() transition cleanup.
 * Rationale: preserve the existing return-to-center animation duration.
 */
const MOBILE_SWIPE_SETTLE_DURATION_MILLISECONDS = 190;

/**
 * Defer viewport-save suppression reset to the next task.
 * Type: number. Units: milliseconds. Scope: Leaflet programmatic viewport changes.
 * Consumers: setMapViewportSilently() timer.
 * Rationale: keep synchronous map move events from persisting a programmatic fit.
 */
const MAP_VIEWPORT_SAVE_SUPPRESSION_TASK_DELAY_MILLISECONDS = 0;

/**
 * Defer popup photo navigation until the current Leaflet event dispatch completes.
 * Type: number. Units: milliseconds. Scope: map popup photo-link activation.
 * Consumers: scheduleMapPhotoLinkNavigation() timer.
 * Rationale: allow Leaflet to finish the click before replacing its popup surface.
 */
const MAP_POPUP_NAVIGATION_DISPATCH_DELAY_MILLISECONDS = 0;

/**
 * Decoded presentation measured without committing visible viewer state.
 * @typedef {object} LightboxPreparedGeometry
 * @property {number} viewportWidth Target stage width in CSS pixels.
 * @property {number} viewportHeight Target stage height in CSS pixels.
 * @property {number} imageWidth Fitted visible content width in CSS pixels.
 * @property {number} imageHeight Fitted visible content height in CSS pixels.
 * @property {number} panViewportWidth Horizontal pan boundary in CSS pixels.
 * @property {number} panViewportHeight Vertical pan boundary in CSS pixels.
 * @property {number} stageLeft Target stage's viewport-relative left edge.
 * @property {number} stageTop Target stage's viewport-relative top edge.
 * @property {string} stageWidth Prepared normal-stage CSS width variable.
 * @property {string} stageHeight Prepared normal-stage CSS height variable.
 * @property {{left:number,top:number,right:number,bottom:number}|null} contentBounds Detected normalized edges, including when original-frame mode is selected.
 */

const galleryLightboxState = {
    controller: null,
    cleanup: null,
    present: null,
};

/**
 * Authorized point fields consumed by map markers and photo popup navigation.
 * @typedef {Object} GalleryMapPoint
 * @property {number} lat Latitude.
 * @property {number} lng Longitude.
 * @property {number|string} [id] Photo identity.
 * @property {number|string} [gallery_id] Source gallery identity.
 * @property {string} [title] Authored display title.
 * @property {string} [name] Route waypoint name.
 * @property {string} [description] Plain popup description.
 * @property {string} [thumb] Authorized thumbnail URL.
 * @property {string} [page_url] Canonical photo page URL.
 * @property {string} [pageUrl] Compatible canonical photo page URL.
 * @property {string} [image] Legacy authorized photo URL.
 * @property {string} [point_type] Photo or route role.
 * @property {string} [type] Compatible point role.
 * @property {string} [source_type] Source route classification.
 * @property {string} [map_source_type] Compatible source classification.
 * @property {boolean} [active_photo] Active photograph marker.
 * @property {number|string} [galleryId] Compatible source gallery identity.
 * @property {number|string} [smart_gallery_id] Aggregate Smart Gallery identity.
 * @property {number|string} [smartGalleryId] Compatible Smart Gallery identity.
 * @property {string} [source_gallery_title] Source gallery display title.
 * @property {string} [sourceGalleryTitle] Compatible source gallery title.
 * @property {string} [source_gallery_breadcrumb] Source gallery breadcrumb label.
 * @property {string} [sourceGalleryBreadcrumb] Compatible breadcrumb label.
 * @property {string} [source_gallery_url] Canonical source gallery URL.
 * @property {string} [sourceGalleryUrl] Compatible source gallery URL.
 * @property {number} [latitude] Compatible latitude value before normalization.
 * @property {number} [longitude] Compatible longitude value before normalization.
 */

/**
 * Optional map geometry and route rendering metadata.
 * @typedef {Object} GalleryMapPayload
 * @property {GalleryMapPoint[]} [points] Authorized route/photo markers.
 * @property {{type:string,points:GalleryMapPoint[]}} [geometry] Route polyline.
 * @property {string} [sourceType] Source route classification.
 * @property {string} [source_type] Compatible source classification.
 * @property {string} [map_source_type] Compatible map classification.
 * @property {boolean} [renderPath] Explicit connected-route flag.
 * @property {boolean} [render_path] Compatible connected-route flag.
 * @property {boolean} [isPath] Compatible connected-route flag.
 * @property {boolean} [is_path] Compatible connected-route flag.
 * @property {GalleryMapPoint} [activePoint] Active photo point supplied by the payload.
 * @property {string} [endpointUrl] Resolved gallery route endpoint used by navigation.
 */

/**
 * Normalized map payload passed to Leaflet rendering and route composition.
 * @typedef {Object} NormalizedGalleryMapPayload
 * @property {string} title Display title, empty when none was supplied.
 * @property {GalleryMapPoint[]} points Valid points with numeric latitude and longitude.
 * @property {{type:string,points:GalleryMapPoint[]}|null} geometry Optional normalized route geometry.
 * @property {string} sourceType Canonical source classification.
 * @property {boolean} [renderPath] Whether normalized points should be connected.
 * @property {GalleryMapPoint} [activePoint] Active photo marker included in a route.
 * @property {string} [endpointUrl] Resolved gallery map endpoint.
 */

/**
 * Viewport options forwarded to Leaflet's fitBounds operation.
 * @typedef {Object} LightboxMapFitOptions
 * @property {boolean} [animate] Whether Leaflet animates the fit; callers here force false.
 * @property {[number,number]} [padding] Pixel padding applied on each map edge.
 */

/**
 * One authorized neighbor preload's metadata and cancellation options.
 * @typedef {Object} LightboxPreloadOptions
 * @property {string} [reason] Bounded queue reason for diagnostics.
 * @property {string} [priority] Browser priority hint.
 * @property {AbortSignal|null} [signal] Cancellation for this queue item.
 * @property {'full'|'preview'} [kind] Semantic authorized source variant.
 * @property {number} [width] Expected decoded width in pixels.
 * @property {number} [height] Expected decoded height in pixels.
 */

/**
 * Stable target metadata copied from a Leaflet popup before its DOM is removed.
 * @typedef {Object} MapPhotoNavigationTarget
 * @property {number} imageId Target photo identity.
 * @property {number} galleryId Target source gallery identity.
 * @property {string} pageUrl Canonical photo page fallback URL.
 * @property {boolean} smartGalleryContext Whether aggregate ordering owns lookup.
 * @property {boolean} viewerOpen Whether a lightbox was open at selection time.
 * @property {boolean} preserveMapSplit Whether fullscreen split-map presentation remains mounted.
 */

/**
 * Optional inputs retained by the existing canonical photo-navigation owner.
 * @typedef {Object} LightboxOpenOptions
 * @property {boolean} [revealHud] Reveal controls after navigation.
 * @property {boolean} [forceImmediateSwap] Skip the current transition.
 * @property {boolean} [preserveMapSplit] Retain the fullscreen map pane.
 * @property {AbortController} [mapPhotoNavigation] Owning map selection.
 * @property {number} [navigationIntentToken] Sparse navigation generation.
 * @property {number} [direction] Explicit next/previous direction including wraparound.
 * @property {boolean} [automatic] Whether this is a scheduled slideshow advance.
 * @property {LightboxPreparedPhoto} [preparedPhoto] Decoded candidate from the shared owner.
 * @property {string} [telemetryTrigger] Existing navigation trigger category.
 */

/**
 * One decoded image for an exact, card-authorized URL.
 * @typedef {{image:HTMLImageElement,src:string,fullSource:boolean,release:function():void}} LightboxPreparedPhoto
 */

/**
 * Presentation choices captured for one navigation intent.
 * @typedef {Object} LightboxPresentationOptions
 * @property {HTMLElement} card Exact photo metadata for the prepared source and geometry.
 * @property {boolean} immediate Whether to skip animation.
 * @property {boolean} automatic Whether the slideshow scheduled this step.
 * @property {boolean} fullSource Whether the prepared URL is the original source.
 * @property {boolean} [animated] Whether this installation occupies an animated stage slot.
 * @property {boolean} [interruptsPreviewFade] Whether this intent supersedes a fade to a preview.
 * @property {{ready:Promise<LightboxPreparedPhoto|null>,adopted:{photo:LightboxPreparedPhoto,startedAt:number}|null}} [originalHandoff] Original awaiting adoption by a manual fullscreen preview.
 * @property {function():void} [onCommit] Publish new photo metadata after installing its image.
 */

/**
 * Resource preparation inputs shared by navigation and slideshow lookahead.
 * @typedef {{signal:AbortSignal|null,telemetryIndex?:number,telemetryToken?:number,onProgress?:function(number,number):void,recoverWithPreview?:boolean}} LightboxPreparationOptions
 */

/**
 * One original in preparation for an already displayed photo during a mode change.
 * @typedef {{controller:AbortController,target:Promise<LightboxPreparedPhoto>|null,promise:Promise<boolean>|null,showProgress?:boolean}} LightboxModePreparation
 */

/**
 * Identity and metadata belonging to the committed live image. The navigation
 * owner separately records the most recent requested target and its generation.
 * @typedef {{index:number,card:HTMLElement,trigger:string,reported:boolean}} LightboxDisplayedPhoto
 */

/**
 * Launch the current authorized gallery with the existing viewer scheduler.
 * @returns {void} Start at photo one, or do nothing without an eligible viewer.
 */
export function startGalleryPresentation() {
    galleryLightboxState.present?.();
}

/**
 * Release viewer listeners and DOM references before public content replacement.
 * @returns {void} Retire the current launch callback, resources and controller.
 */
export function teardownGalleryLightbox() {
    window.dispatchEvent(new Event('quickPhotoTagViewerClosed'));
    galleryLightboxState.present = null;
    if (typeof galleryLightboxState.cleanup === 'function') {
        galleryLightboxState.cleanup();
        galleryLightboxState.cleanup = null;
    }
    if (galleryLightboxState.controller) {
        galleryLightboxState.controller.abort();
        galleryLightboxState.controller = null;
    }
}

/**
 * Read the preview representation already authorized for this source card.
 * @param {HTMLElement|null|undefined} card Visible or lazy lightbox card.
 * @return {string} Preview URL, or the full URL when the preview is shared.
 */
function lightboxPreviewSource(card) {
    return card?.dataset?.previewSrc ?? card?.dataset?.fullSrc ?? '';
}

/**
 * Read the canonical photo route from its native link or a detached source.
 * @param {HTMLElement|null} card Visible or lazy lightbox card.
 * @return {string} Photo page URL as supplied by the server, or an empty string.
 */
function lightboxCardPageUrl(card) {
    return card?.dataset.pageUrl
        || card?.querySelector?.('.image-preview-link[href]')?.getAttribute('href') || '';
}

/**
 * Handle setup gallery lightbox.
 *
 * Used by browser-side gallery behavior.
 * @return {void} Installs the single viewer lifecycle without returning a second viewer.
 */
export function setupGalleryLightbox() {
    teardownGalleryLightbox();
    window.PHPGalleryTelemetryLightboxOwner = 'native';

    const controller = new AbortController();
    galleryLightboxState.controller = controller;

    // Owner construction waits for viewer markup and device policy; early route-only cleanup is safe.
    let lightboxResources = null;

    // cards stores the authoritative image order for the viewer.
    let cards = [];
    /** @type {LightboxDisplayedPhoto|null} The photo whose node currently owns the stage. */
    let displayedLightboxPhoto = null;
    // Keep confirmed descriptions authoritative when lazy metadata arrives later.
    const acceptedDescriptions = new Map();
    let descriptionMutationEpoch = 0;
    let pendingDescriptionMembership = null;
    let retainedDescriptionPhoto = null;
    // Canonical navigation target and generation; view code reads its accessors without mirroring state.
    const lightboxNavigation = createLightboxNavigationLifecycle();
    // Variable `overlay` stores this steps working value.
    const overlay = document.querySelector('[data-lightbox]');
    // Capture link intent once before viewer navigation replaces its URL.
    const presentationOptions = galleryPresentationOptions(overlay);
    // lightboxConfig stores the server-rendered async metadata settings.
    let lightboxConfig = document.querySelector('[data-lightbox-config]');
    // lightboxEndpoint stores the JSON endpoint used when a requested image is not in the DOM yet.
    let lightboxEndpoint = lightboxConfig instanceof HTMLElement ? lightboxConfig.dataset.lightboxEndpoint || '' : '';
    // lightboxTotal stores the visitor-visible number of images in the full lightbox order.
    let lightboxTotal = Math.max(0, Number.parseInt(lightboxConfig?.dataset.lightboxTotal || '0', 10) || 0);
    let lightboxOrderRefreshGeneration = 0;
    let lightboxCatalogKey = '';
    // lightboxWindowSize stores how many metadata records are fetched per async request.
    const lightboxWindowSize = Math.max(12, Math.min(80, Number.parseInt(lightboxConfig?.dataset.lightboxWindowSize || '60', 10) || 60));
    // lightboxMapsEnabled stores whether this gallery branch may expose EXIF GPS maps.
    const lightboxMapsEnabled = (
        lightboxConfig instanceof HTMLElement && lightboxConfig.dataset.lightboxMapsEnabled === '1'
    ) || (
        overlay instanceof HTMLElement && overlay.dataset.lightboxMapsEnabled === '1'
    );
    // lightboxGalleryMapUrl stores the lazy gallery-level map payload endpoint.
    const lightboxGalleryMapUrl = (
        lightboxConfig instanceof HTMLElement ? lightboxConfig.dataset.lightboxGalleryMapUrl || '' : ''
    ) || (
        overlay instanceof HTMLElement ? overlay.dataset.lightboxGalleryMapUrl || '' : ''
    );
    // lightboxGalleryMapTitle stores the map title used for gallery route payloads.
    const lightboxGalleryMapTitle = (
        lightboxConfig instanceof HTMLElement ? lightboxConfig.dataset.lightboxGalleryMapTitle || '' : ''
    ) || (
        overlay instanceof HTMLElement ? overlay.dataset.lightboxGalleryMapTitle || '' : ''
    );
    // lightboxGalleryMapPayloadPromises stores lazy gallery map fetches keyed by endpoint URL.
    const lightboxGalleryMapPayloadPromises = new Map();
    let galleryMapConfig = lightboxConfig;

    // Monotonic render identity; closing/replacing a split invalidates its awaits.
    let lightboxMapSplitGeneration = 0;
    // Pending presentation identity remains active before the pane becomes visible.
    let lightboxMapSplitOpening = false;

    // Maps also run on pages with no photo viewer, so their state must exist before the early return.
    // Runtime-only Leaflet viewport memory. It intentionally dies on page reload.
    const galleryLeafletViewportState = new Map();

    // Runtime-only follow-current-location preference. It starts disabled on every page load.
    const galleryLeafletFollowCurrentLocationState = {enabled: false};
        /**
     * Normalize the browsing mode emitted by PHP before it drives DOM behavior.
     *
     * Older deployments used strip as the stored picture-strip value. The public
     * data attribute now uses picture_strip, but accepting the legacy value keeps
     * cached markup and not-yet-migrated rows from falling back unexpectedly.
     *
     * @param {string} value Raw server-rendered browsing mode value.
     * @return {'single'|'picture_strip'|'3d_carousel'} Supported browser mode.
     */
    function normalizeLightboxBrowsingMode(value) {
        const mode = String(value || '').trim().toLowerCase();
        if (mode === 'strip') {
            return 'picture_strip';
        }
        return ['single', 'picture_strip', '3d_carousel'].includes(mode) ? mode : 'single';
    }

    // lightboxBrowsingMode stores the effective Theme plus gallery override emitted by PHP.
    const lightboxBrowsingMode = normalizeLightboxBrowsingMode(
        (lightboxConfig instanceof HTMLElement ? lightboxConfig.dataset.lightboxBrowsingMode || '' : '') ||
        (overlay instanceof HTMLElement ? overlay.dataset.lightboxBrowsingMode || '' : '') ||
        'single'
    );
    // lightboxPendingWindows stores in-flight async metadata requests keyed by endpoint range.
    const lightboxPendingWindows = new Map();
    // lightboxMetadataAbortController owns lazy metadata requests for the current open viewer lifecycle.
    let lightboxMetadataAbortController = null;
    // lightboxMetadataGeneration prevents an aborted previous viewer lifecycle from merging stale metadata after reopen.
    let lightboxMetadataGeneration = 0;
    // mapPhotoNavigationController owns the latest popup selection, including its deferred click and target fetch.
    // It is separate from shared range fetches so superseding one selection does not cancel ordinary preloads.
    let mapPhotoNavigationController = null;
    // lightboxBenchmarkParams captures benchmark identity before lightbox history replaces the gallery URL with photo URLs.
    const lightboxBenchmarkParams = new URLSearchParams(window.location.search);
    // lightboxBenchmarkToken stores the opaque benchmark id for lazy requests started after photo history changes.
    const lightboxBenchmarkToken = lightboxBenchmarkParams.get('benchmark_token') || '';
    // lightboxBenchmarkRun stores the one-based benchmark run number for auxiliary server profiles.
    const lightboxBenchmarkRun = lightboxBenchmarkParams.get('benchmark_run') || '';
    // lightboxBenchmarkDiagnosticsEnabled keeps deep diagnostics isolated to explicit admin benchmark runs.
    const lightboxBenchmarkDiagnosticsEnabled = lightboxBenchmarkToken !== '';
    // lightboxBenchmarkDiagnosticsState records request/cache lifecycle facts that Resource Timing cannot expose.
    const lightboxBenchmarkDiagnosticsState = {
        startedAt: performance.now(),
        metadataRequestsStarted: 0,
        metadataRequestsReused: 0,
        metadataRequestsSkippedLoaded: 0,
        metadataRequestsCompleted: 0,
        metadataRequestsAborted: 0,
        metadataRequestsFailed: 0,
        metadataItemsMerged: 0,
        metadataCancelCalls: 0,
        metadataPendingAtLastCancel: 0,
        openCalls: 0,
        closeCalls: 0,
        navigationCalls: 0,
        detachedLoadSequence: 0,
        detachedLoadsStarted: 0,
        detachedLoadsCompleted: 0,
        detachedLoadsAborted: 0,
        detachedLoadsFailed: 0,
        detachedLoadsTimedOut: 0,
        decodedCacheInsertions: 0,
        decodedCacheInsertionsAfterClose: 0,
        lastDecodedCacheInsertionReason: '',
        lastCloseEndedAtMs: null,
        events: [],
    };

    /**
     * Record one compact benchmark-only lightbox lifecycle event.
     *
     * @param {string} type Stable event name.
     * @param {Record<string, string|number|boolean|null>} details Small diagnostic values.
     * @returns {void} Appends a compact event only during explicit benchmark diagnostics.
     */
    function recordLightboxBenchmarkEvent(type, details = {}) {
        if (!lightboxBenchmarkDiagnosticsEnabled) {
            return;
        }
        lightboxBenchmarkDiagnosticsState.events.push({
            type,
            at_ms: performance.now() - lightboxBenchmarkDiagnosticsState.startedAt,
            ...details,
        });
        if (lightboxBenchmarkDiagnosticsState.events.length > 160) {
            lightboxBenchmarkDiagnosticsState.events.splice(0, lightboxBenchmarkDiagnosticsState.events.length - 160);
        }
    }

    /**
     * Refresh the viewer order and active index after public result replacement.
     * @return {void} Rebuilds current query order while retaining the active photo when possible.
     */
    function refreshLightboxOrderFromDom() {
        cancelMapPhotoNavigation();
        lightboxOrderRefreshGeneration += 1;
        const refreshGeneration = lightboxOrderRefreshGeneration;
        const nextConfig = document.querySelector('[data-lightbox-config]');
        if (lightboxConfig !== nextConfig) {
            lightboxGalleryMapPayloadPromises.clear();
        }
        lightboxConfig = nextConfig;
        lightboxEndpoint = lightboxConfig instanceof HTMLElement
            ? lightboxConfig.dataset.lightboxEndpoint || ''
            : '';
        lightboxTotal = Math.max(
            0,
            Number.parseInt(lightboxConfig?.dataset.lightboxTotal || '0', 10) || 0,
        );
        const nextVisibleCards = Array.from(document.querySelectorAll('[data-lightbox-image]'));
        const nextSourceCards = Array.from(document.querySelectorAll('[data-lightbox-source]'));
        const nextRecords = nextSourceCards.length > 0 ? nextSourceCards : nextVisibleCards;
        const catalogKey = JSON.stringify([
            lightboxEndpoint, lightboxTotal, lightboxConfig?.dataset.descriptionOverlayDefaults,
            nextRecords.map((card) => [
                card.dataset.imageId, card.dataset.lightboxIndex, card.dataset.sourceGalleryId,
                lightboxCardPageUrl(card), card.dataset.fullSrc, lightboxPreviewSource(card),
            ]),
        ]);
        const sameCatalog = catalogKey === lightboxCatalogKey;
        const replacedCatalog = !sameCatalog && lightboxCatalogKey !== '';
        lightboxCatalogKey = catalogKey;
        if (replacedCatalog && lightboxResources) {
            cancelLightboxMetadataRequests();
            clearLightboxSlideshowTimer();
            lightboxNavigation.invalidate();
            cancelLightboxModePreparation();
            clearPendingLightboxQualityUpgrade();
            removeTransitionImage();
            resetLightboxPreloadQueue();
            lightboxResources.clear();
            updateLightboxResourcePresentation();
        }
        if (lightboxEndpoint && lightboxTotal > nextRecords.length) {
            const sparseCards = sameCatalog && cards.length === lightboxTotal
                ? cards : Array.from({length: lightboxTotal}, () => null);
            nextRecords.forEach((card, fallbackIndex) => {
                const index = lightboxIndexForCard(card, fallbackIndex);
                if (index >= 0 && index < sparseCards.length) {
                    sparseCards[index] = card;
                }
            });
            cards = sparseCards;
        } else {
            cards = nextRecords;
        }
        if (!(overlay instanceof HTMLElement) || overlay.hidden) return;
        const activeId = String(overlay.dataset.currentImageId || '');
        if (cards.length === 0
            && pendingDescriptionMembership?.imageId === activeId
            && pendingDescriptionMembership.sourceGalleryId
                === String(overlay.dataset.currentSourceGalleryId || '')) {
            retainedDescriptionPhoto = pendingDescriptionMembership;
            pendingDescriptionMembership = null;
            updateLightboxDescriptionOverlay();
            return;
        }
        if (cards.length === 0) {
            close();
            return;
        }
        // Deferred activation exposes the loader before this owner is initialized.
        // Its empty identity is not an active viewer navigation to reconcile.
        if (activeId === '' && overlay.classList.contains('is-initial-loading')) {
            return;
        }
        const activeIndex = cards.findIndex((card) => String(card?.dataset?.imageId || '') === activeId);
        if (activeIndex >= 0) {
            pendingDescriptionMembership = null;
            retainedDescriptionPhoto = null;
            updateLightboxCounters(`${activeIndex + 1} / ${cards.length}`);
            if (replacedCatalog || (activeIndex !== lightboxNavigation.index
                && lightboxNavigation.phase === 'displayed')) {
                openAt(activeIndex, {revealHud: false, forceImmediateSwap: true});
            } else {
                updateLightboxDescriptionOverlay();
            }
            return;
        }
        if (pendingDescriptionMembership?.imageId === activeId
            && pendingDescriptionMembership.sourceGalleryId
                === String(overlay.dataset.currentSourceGalleryId || '')) {
            retainedDescriptionPhoto = pendingDescriptionMembership;
            pendingDescriptionMembership = null;
            updateLightboxDescriptionOverlay();
            return;
        }
        const nearestIndex = Math.max(0, Math.min(lightboxNavigation.index, cards.length - 1));
        if (lightboxEndpoint && activeId !== '') {
            fetchLightboxTargetIndex(Number(activeId), controller.signal)
                .then((targetIndex) => {
                    if (
                        refreshGeneration !== lightboxOrderRefreshGeneration
                        || overlay.hidden
                        || String(overlay.dataset.currentImageId || '') !== activeId
                    ) {
                        return;
                    }
                    const safeIndex = targetIndex >= 0 ? targetIndex : nearestIndex;
                    openAt(safeIndex, {revealHud: false, forceImmediateSwap: true});
                })
                .catch(() => {
                    if (
                        refreshGeneration === lightboxOrderRefreshGeneration
                        && !overlay.hidden
                        && String(overlay.dataset.currentImageId || '') === activeId
                    ) {
                        openAt(nearestIndex, {revealHud: false, forceImmediateSwap: true});
                    }
                });
            return;
        }
        openAt(nearestIndex, {revealHud: false, forceImmediateSwap: true});
    }

        /**
     * Return a card's zero-based lightbox index.
     *
     * @param {Element} card Server-rendered or async-created lightbox source element.
     * @param {number} fallbackIndex Position used by legacy markup without explicit indexes.
     * @return {number} Zero-based index, or -1 when no usable index exists.
     */
    function lightboxIndexForCard(card, fallbackIndex = -1) {
        if (!(card instanceof HTMLElement)) {
            return -1;
        }
        const explicitIndex = Number.parseInt(card.dataset.lightboxIndex || '', 10);
        if (Number.isInteger(explicitIndex) && explicitIndex >= 0) {
            return explicitIndex;
        }
        return Number.isInteger(fallbackIndex) && fallbackIndex >= 0 ? fallbackIndex : -1;
    }

        /**
     * Build a detached source element from one lazy lightbox JSON item.
     *
     * @param {Record<string,unknown>} item JSON endpoint object; fields are validated before they are copied into source-card data attributes.
     * @param {number} requestDescriptionEpoch The accepted-save epoch when its metadata request began.
     * @param {{gallery_url?:string,description_overlay_defaults?:Record<string, boolean|number|string>}} context Shared fields in the authorized metadata window.
     * @return {HTMLElement|null} Detached source element, or null when the payload is invalid.
     */
    function createLightboxCardFromItem(item, requestDescriptionEpoch = descriptionMutationEpoch, context = {}) {
        if (!item || typeof item !== 'object') {
            return null;
        }
        const index = Number.parseInt(String(item.index ?? '-1'), 10);
        const imageId = Number.parseInt(String(item.id ?? '0'), 10);
        if (!Number.isInteger(index) || index < 0 || !Number.isInteger(imageId) || imageId <= 0) {
            return null;
        }
        const card = document.createElement('div');
        card.setAttribute('data-lightbox-source', '');
        card.dataset.lightboxIndex = String(index);
        card.dataset.imageId = String(imageId);
        card.dataset.galleryId = String(item.gallery_id ?? '');
        card.dataset.sourceGalleryId = String(item.source_gallery_id ?? item.gallery_id ?? '');
        const smartQueryRoot = lightboxConfig?.closest('[data-smart-gallery-query]');
        if (smartQueryRoot instanceof HTMLElement) {
            card.dataset.smartGalleryId = smartQueryRoot.dataset.smartGalleryId || '';
        }
        card.dataset.quickTagEnabled = item.quick_tag_enabled === true ? '1' : '0';
        card.dataset.quickPhotoTags = JSON.stringify(
            Array.isArray(item.quick_photo_tags) ? item.quick_photo_tags : [],
        );
        card.dataset.fullSrc = String(item.full_src || '');
        if (Number.isSafeInteger(item.full_bytes) && item.full_bytes > 0) {
            card.dataset.fullBytes = String(item.full_bytes);
        }
        if (item.preview_src) {
            card.dataset.previewSrc = String(item.preview_src);
        }
        if (item.quality_dimensions && typeof item.quality_dimensions === 'object') {
            card.dataset.lightboxQualityDimensions = JSON.stringify(item.quality_dimensions);
        } else if (Array.isArray(item.quality_sources)) {
            card.dataset.lightboxQualitySources = JSON.stringify(item.quality_sources);
        }
        card.dataset.pageUrl = String(item.page_url || '');
        card.dataset.galleryUrl = String(item.gallery_url || context.gallery_url || '');
        if (String(item.source_gallery_title || '').trim() !== '' && String(item.source_gallery_url || '').trim() !== '') {
            card.dataset.sourceGalleryTitle = String(item.source_gallery_title || '');
            card.dataset.sourceGalleryBreadcrumb = String(item.source_gallery_breadcrumb || item.source_gallery_title || '');
            card.dataset.sourceGalleryUrl = String(item.source_gallery_url || '');
        }
        card.dataset.title = String(item.title || '');
        card.dataset.description = String(item.description || '');
        card.dataset.descriptionEditEnabled = item.description_edit_enabled === true ? '1' : '0';
        card.dataset.sourceDescription = String(item.source_description ?? item.description ?? '');
        card.dataset.descriptionRevision = String(item.description_revision || '');
        card.dataset.descriptionSource = String(item.description_source || 'source');
        card.dataset.descriptionEditUrl = String(item.description_edit_url || '');
        const descriptionKey = `${card.dataset.sourceGalleryId}:${card.dataset.imageId}`;
        const acceptedDescription = acceptedDescriptions.get(descriptionKey);
        if (acceptedDescription && acceptedDescription.epoch > requestDescriptionEpoch) {
            card.dataset.sourceDescription = acceptedDescription.description;
            card.dataset.descriptionRevision = acceptedDescription.revision;
            if (card.dataset.descriptionSource === 'source') {
                card.dataset.description = acceptedDescription.description;
            }
        } else if (acceptedDescription) {
            acceptedDescriptions.delete(descriptionKey);
        }
        card.dataset.descriptionOverlay = item.description_overlay
            && typeof item.description_overlay === 'object'
            && !Array.isArray(item.description_overlay)
            ? JSON.stringify(item.description_overlay)
            : JSON.stringify({...context.description_overlay_defaults, ...item.description_overlay_override});
        card.dataset.score = String(item.score ?? '0');
        card.dataset.userVote = String(item.user_vote ?? '0');
        if (typeof item.viewer_favourite === 'boolean') {
            card.dataset.viewerFavourite = item.viewer_favourite ? '1' : '0';
        }
        card.dataset.imageWidth = String(item.width ?? '0');
        card.dataset.imageHeight = String(item.height ?? '0');
        if (item.voting_allowed) {
            card.dataset.votingAllowed = '1';
        }
        if (typeof item.vote_form_html === 'string' && item.vote_form_html.trim() !== '') {
            card.dataset.voteFormHtml = item.vote_form_html;
        }
        if (item.map_location && typeof item.map_location === 'object') {
            card.dataset.photoMapLocation = JSON.stringify(item.map_location);
        } else if (item.map_point && typeof item.map_point === 'object') {
            card.dataset.mapPoint = JSON.stringify(item.map_point);
        }
        return card;
    }

        /**
     * Store async lightbox items in the sparse client cache.
     *
     * @param {Array<Object<string, *>>} items JSON items returned by the endpoint.
     * @param {number} requestDescriptionEpoch The accepted-save epoch when the metadata request began.
     * @param {{gallery_url?:string,description_overlay_defaults?:Record<string, boolean|number|string>}} context Shared fields in the authorized metadata window.
     * @returns {void} Adds valid endpoint items to empty positions in the sparse card cache.
     */
    function mergeLightboxItems(items, requestDescriptionEpoch = descriptionMutationEpoch, context = {}) {
        if (!Array.isArray(items)) {
            return;
        }
        let merged = 0;
        items.forEach((item) => {
            const card = createLightboxCardFromItem(item, requestDescriptionEpoch, context);
            if (!card) {
                return;
            }
            const index = lightboxIndexForCard(card);
            if (index >= 0 && index < cards.length && !cards[index]) {
                cards[index] = card;
                merged += 1;
            }
        });
        if (lightboxBenchmarkDiagnosticsEnabled && merged > 0) {
            lightboxBenchmarkDiagnosticsState.metadataItemsMerged += merged;
            recordLightboxBenchmarkEvent('metadata_items_merged', {count: merged});
        }
    }

        /**
     * Return an async metadata window that contains the requested index.
     *
     * @param {number} index Zero-based lightbox index.
     * @return {{offset:number, limit:number} } Endpoint range parameters.
     */
    function lightboxWindowForIndex(index) {
        if (cards.length <= 0) {
            return {offset: 0, limit: lightboxWindowSize};
        }
        const normalizedIndex = Math.max(0, Math.min(cards.length - 1, index));
        const offset = Math.floor(normalizedIndex / lightboxWindowSize) * lightboxWindowSize;
        const limit = Math.min(lightboxWindowSize, cards.length - offset);
        return {offset, limit: Math.max(1, limit)};
    }

        /**
     * Return true when the requested sparse cache range already has metadata.
     *
     * @param {number} offset Zero-based range offset.
     * @param {number} limit Maximum number of positions to inspect.
     * @return {boolean} True when every position in the range has a card.
     */
    function lightboxRangeLoaded(offset, limit) {
        const end = Math.min(cards.length, offset + limit);
        for (let index = offset; index < end; index += 1) {
            if (!cards[index]) {
                return false;
            }
        }
        return true;
    }

        /**
     * Return the AbortSignal that owns lazy metadata work for the current open viewer lifecycle.
     * @return {AbortSignal|null} Active metadata signal, or null after full component teardown.
     */
    function currentLightboxMetadataSignal() {
        if (controller.signal.aborted) {
            return null;
        }
        if (!(lightboxMetadataAbortController instanceof AbortController) || lightboxMetadataAbortController.signal.aborted) {
            lightboxMetadataAbortController = new AbortController();
        }
        return lightboxMetadataAbortController.signal;
    }

    /**
     * Abort and forget lazy metadata work owned by the current viewer lifecycle.
     *
     * Closing a lightbox must cancel the underlying HTTP requests rather than
     * merely dropping their Promise references while PHP continues working.
     * @returns {void} Aborts viewer-owned metadata work and clears pending range ownership.
     */
    function cancelLightboxMetadataRequests() {
        cancelMapPhotoNavigation();
        if (lightboxBenchmarkDiagnosticsEnabled) {
            lightboxBenchmarkDiagnosticsState.metadataCancelCalls += 1;
            lightboxBenchmarkDiagnosticsState.metadataPendingAtLastCancel = lightboxPendingWindows.size;
            recordLightboxBenchmarkEvent('metadata_cancel', {pending: lightboxPendingWindows.size});
        }
        lightboxMetadataGeneration += 1;
        if (lightboxMetadataAbortController instanceof AbortController && !lightboxMetadataAbortController.signal.aborted) {
            lightboxMetadataAbortController.abort();
        }
        lightboxMetadataAbortController = null;
        lightboxPendingWindows.clear();
    }

    /**
     * Fetch one async metadata range unless it is already loaded or in flight.
     *
     * @param {number} offset Zero-based range offset.
     * @param {number} limit Maximum items to request.
     * @return {Promise<boolean>} True when the request completed successfully or was unnecessary.
     */
    function fetchLightboxRange(offset, limit) {
        if (!lightboxEndpoint || cards.length === 0) {
            return Promise.resolve(true);
        }
        if (lightboxRangeLoaded(offset, limit)) {
            if (lightboxBenchmarkDiagnosticsEnabled) {
                lightboxBenchmarkDiagnosticsState.metadataRequestsSkippedLoaded += 1;
                recordLightboxBenchmarkEvent('metadata_skip_loaded', {offset, limit});
            }
            return Promise.resolve(true);
        }
        const key = `${offset}:${limit}`;
        if (lightboxPendingWindows.has(key)) {
            if (lightboxBenchmarkDiagnosticsEnabled) {
                lightboxBenchmarkDiagnosticsState.metadataRequestsReused += 1;
                recordLightboxBenchmarkEvent('metadata_reuse_pending', {offset, limit});
            }
            return lightboxPendingWindows.get(key);
        }
        const metadataSignal = currentLightboxMetadataSignal();
        if (!metadataSignal) {
            return Promise.resolve(false);
        }
        const requestGeneration = lightboxMetadataGeneration;
        const requestDescriptionEpoch = descriptionMutationEpoch;
        const requestController = new AbortController();
        const cancelRequest = () => requestController.abort();
        metadataSignal.addEventListener('abort', cancelRequest, {once: true});
        const deadline = window.setTimeout(cancelRequest, LIGHTBOX_METADATA_DEADLINE_MILLISECONDS);
        const url = new URL(lightboxEndpoint, window.location.href);
        url.searchParams.set('offset', String(offset));
        url.searchParams.set('limit', String(limit));
        if (lightboxBenchmarkDiagnosticsEnabled) {
            if (lightboxBenchmarkToken) {
                url.searchParams.set('benchmark_token', lightboxBenchmarkToken);
            }
            if (lightboxBenchmarkRun) {
                url.searchParams.set('benchmark_run', lightboxBenchmarkRun);
            }
            url.searchParams.set('benchmark_phase', 'lightbox_metadata');
            lightboxBenchmarkDiagnosticsState.metadataRequestsStarted += 1;
            recordLightboxBenchmarkEvent('metadata_start', {offset, limit, generation: requestGeneration});
        }
        const requestStartedAt = performance.now();
        let promise = null;
        promise = fetch(url.toString(), {
            credentials: 'same-origin',
            headers: {'Accept': 'application/json'},
            signal: requestController.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                return response.json();
            })
            .then((payload) => {
                if (requestController.signal.aborted || controller.signal.aborted || requestGeneration !== lightboxMetadataGeneration) {
                    return false;
                }
                mergeLightboxItems(payload?.items || [], requestDescriptionEpoch, payload || {});
                if (lightboxBenchmarkDiagnosticsEnabled) {
                    lightboxBenchmarkDiagnosticsState.metadataRequestsCompleted += 1;
                    recordLightboxBenchmarkEvent('metadata_complete', {
                        offset,
                        limit,
                        count: Array.isArray(payload?.items) ? payload.items.length : 0,
                        duration_ms: performance.now() - requestStartedAt,
                    });
                }
                return true;
            })
            .catch((error) => {
                if (error?.name === 'AbortError' || metadataSignal.aborted || controller.signal.aborted) {
                    if (lightboxBenchmarkDiagnosticsEnabled) {
                        lightboxBenchmarkDiagnosticsState.metadataRequestsAborted += 1;
                        recordLightboxBenchmarkEvent('metadata_abort', {
                            offset,
                            limit,
                            duration_ms: performance.now() - requestStartedAt,
                        });
                    }
                    return false;
                }
                if (lightboxBenchmarkDiagnosticsEnabled) {
                    lightboxBenchmarkDiagnosticsState.metadataRequestsFailed += 1;
                    recordLightboxBenchmarkEvent('metadata_failure', {
                        offset,
                        limit,
                        duration_ms: performance.now() - requestStartedAt,
                    });
                }
                if (window.console && typeof window.console.warn === 'function') {
                    window.console.warn('Lazy lightbox metadata request failed.', {
                        endpoint: url.toString(),
                        offset,
                        limit,
                        error,
                    });
                }
                return false;
            })
            .finally(() => {
                window.clearTimeout(deadline);
                metadataSignal.removeEventListener('abort', cancelRequest);
                if (lightboxPendingWindows.get(key) === promise) {
                    lightboxPendingWindows.delete(key);
                }
            });
        lightboxPendingWindows.set(key, promise);
        return promise;
    }

    /**
     * Fetch the metadata window containing one map-selected image.
     *
     * This avoids a full page navigation when a gallery map points at an
     * image outside the currently loaded pagination window.
     *
     * @param {number} imageId Database image id from the map marker payload.
     * @param {AbortSignal} navigationSignal Cancellation scope of the popup selection.
     * @return {Promise<number>} Loaded lightbox index, or -1 when not in this scope.
     * @throws {DOMException} AbortError on cancellation; transport/JSON failures also reject.
     */
    async function fetchLightboxTargetIndex(imageId, navigationSignal) {
        if (navigationSignal.aborted || controller.signal.aborted) {
            throw new DOMException('Map photo selection cancelled.', 'AbortError');
        }
        if (!lightboxEndpoint || cards.length === 0 || imageId <= 0) {
            return -1;
        }
        const existingIndex = cards.findIndex((candidate) => candidate && String(candidate.dataset.imageId || '') === String(imageId));
        if (existingIndex >= 0) {
            return existingIndex;
        }
        // Only the current selection owns target work; shared nearby ranges retain their own deduplication.
        const requestGeneration = lightboxMetadataGeneration;
        const url = new URL(lightboxEndpoint, window.location.href);
        url.searchParams.set('target_image_id', String(imageId));
        url.searchParams.set('limit', String(lightboxWindowSize));
        const response = await fetch(url.toString(), {
            credentials: 'same-origin',
            headers: {'Accept': 'application/json'},
            signal: navigationSignal,
        });
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        const payload = await response.json();
        if (navigationSignal.aborted || controller.signal.aborted || requestGeneration !== lightboxMetadataGeneration) {
            throw new DOMException('Map photo selection cancelled.', 'AbortError');
        }
        mergeLightboxItems(payload?.items || [], descriptionMutationEpoch, payload || {});
        const targetIndex = Number.parseInt(String(payload?.target_index ?? '-1'), 10);
        if (Number.isInteger(targetIndex) && targetIndex >= 0 && cards[targetIndex]?.dataset.imageId === String(imageId)) {
            return targetIndex;
        }
        return cards.findIndex((candidate) => candidate && String(candidate.dataset.imageId || '') === String(imageId));
    }

        /**
     * Ensure that metadata around one index is available.
     *
     * @param {number} index Zero-based lightbox index.
     * @return {Promise<boolean>} True when the surrounding metadata is available.
     */
    function fetchLightboxWindowAround(index) {
        const range = lightboxWindowForIndex(index);
        return fetchLightboxRange(range.offset, range.limit);
    }

    refreshLightboxOrderFromDom();

    // GPS map buttons can exist on public cards even if the lightbox markup is
    // absent, so this listener is registered before the lightbox early return.
    setupGpsMaps(controller.signal);
    document.addEventListener('php-gallery:image-grid-reconciled', () => {
        lightboxGalleryMapPayloadPromises.clear();
    }, {signal: controller.signal});

    galleryLightboxState.cleanup = () => {
        cancelLightboxMetadataRequests();
        controller.abort();
        lightboxNavigation.dispose();
        lightboxResources?.dispose();
        cards = [];
        disposeLightboxMapSplit();
        if (overlay?.galleryLeafletMap) {
            overlay.galleryLeafletMap.remove();
            overlay.galleryLeafletMap = null;
        }
        const mapOverlay = document.querySelector('[data-map-overlay]');
        if (mapOverlay?.galleryMapOverlayCloseController) {
            mapOverlay.galleryMapOverlayCloseController.abort();
            mapOverlay.galleryMapOverlayCloseController = null;
        }
        if (mapOverlay?.galleryLeafletMap) {
            mapOverlay.galleryLeafletMap.remove();
            mapOverlay.galleryLeafletMap = null;
        }
        if (mapOverlay instanceof HTMLElement) {
            mapOverlay.hidden = true;
            closePublicModal(mapOverlay, false);
        }
        if (overlay instanceof HTMLElement) closePublicModal(overlay, false);
        document.body.classList.remove('has-map-overlay');
    };

    if (!overlay || cards.length === 0) {
        return;
    }

    document.addEventListener('publicGalleryPhotoOrderChanged', () => {
        lightboxGalleryMapPayloadPromises.clear();
        refreshLightboxOrderFromDom();
    }, {signal: controller.signal});

    // Variable `image` stores this steps working value.
    let image = overlay.querySelector('[data-lightbox-img]');
    // zoomSurface is the real fitted photograph frame. It stays centered in the stage and grows symmetrically with zoom.
    const zoomSurface = overlay.querySelector('[data-lightbox-zoom-surface]');
    // stageLink stores state or configuration for the gallery front-end flow.
    const stageLink = image ? image.closest('.lightbox-stage-link') : null;
    // qualityProgress renders real byte-transfer progress while the active photo is promoted in lightbox or fullscreen.
    let qualityProgress = null;
    // qualityProgressFill stores the visual completion fill inside the quality progress bar.
    let qualityProgressFill = null;
    // qualityProgressPercent stores the numeric transfer percentage shown beside the bar.
    let qualityProgressPercent = null;
    // qualityProgressBytes stores the downloaded and total byte counts in one dynamically selected unit.
    let qualityProgressBytes = null;
    const adjacentProgress = [];
    let adjacentProgressStatus = null;
    let currentProgressStatus = null;
    let lightboxProgressIdleTimer = null;
    let lightboxProgressIdleHidden = false;
    if (stageLink instanceof HTMLElement) {
        qualityProgress = document.createElement('span');
        qualityProgress.className = 'lightbox-quality-progress';
        qualityProgress.hidden = true;
        qualityProgress.setAttribute('aria-hidden', 'true');

        const qualityProgressTrack = document.createElement('span');
        qualityProgressTrack.className = 'lightbox-quality-progress-track';
        qualityProgressFill = document.createElement('span');
        qualityProgressFill.className = 'lightbox-quality-progress-fill';
        qualityProgressTrack.append(qualityProgressFill);

        const qualityProgressMetrics = document.createElement('span');
        qualityProgressMetrics.className = 'lightbox-quality-progress-metrics';
        qualityProgressPercent = document.createElement('span');
        qualityProgressPercent.className = 'lightbox-quality-progress-percent';
        qualityProgressBytes = document.createElement('span');
        qualityProgressBytes.className = 'lightbox-quality-progress-bytes';
        qualityProgressBytes.hidden = true;
        qualityProgressMetrics.append(qualityProgressPercent, qualityProgressBytes);
        qualityProgress.append(qualityProgressMetrics, qualityProgressTrack);
        const neighbors = document.createElement('span');
        neighbors.className = 'lightbox-quality-neighbors';
        [-1, 1].forEach((direction) => {
            const item = document.createElement('span');
            item.className = 'lightbox-quality-neighbor';
            const icon = overlay.querySelector(`[data-lightbox-neighbor-icon="${direction}"]`)?.content.cloneNode(true)
                || document.createElement('span');
            const track = qualityProgressTrack.cloneNode(true);
            const fill = track.firstElementChild;
            item.append(...(direction < 0 ? [icon, track] : [track, icon]));
            neighbors.append(item);
            adjacentProgress.push({item, fill, direction});
        });
        qualityProgress.append(neighbors);
        stageLink.append(qualityProgress);
        adjacentProgressStatus = document.createElement('span');
        adjacentProgressStatus.className = 'visually-hidden';
        adjacentProgressStatus.hidden = true;
        currentProgressStatus = document.createElement('span');
        currentProgressStatus.className = 'visually-hidden';
        currentProgressStatus.hidden = true;
        currentProgressStatus.setAttribute('role', 'progressbar');
        currentProgressStatus.setAttribute('aria-label', i18n('lightbox.current_image', 'Current image'));
        stageLink.after(currentProgressStatus, adjacentProgressStatus);
    }
    // zoomStatuses mirror the current scale in the normal toolbar and fullscreen HUD.
    const zoomStatuses = Array.from(overlay.querySelectorAll('[data-lightbox-zoom-status]'));
    // zoomAnnouncement is the single polite screen-reader status for deliberate scale changes.
    const zoomAnnouncement = overlay.querySelector('[data-lightbox-zoom-announcement]');
    // previousButtons keeps every rendered previous-photo control synchronized.
    const previousButtons = Array.from(overlay.querySelectorAll('[data-lightbox-action="previous"]'));
    // nextButtons keeps every rendered next-photo control synchronized.
    const nextButtons = Array.from(overlay.querySelectorAll('[data-lightbox-action="next"]'));
    // initialLoader stores the progress UI shown before the first lazy item is ready.
    const initialLoader = overlay.querySelector('[data-lightbox-initial-loader]');
    // initialLoaderFill stores the visual bar that receives estimated progress.
    const initialLoaderFill = overlay.querySelector('[data-lightbox-initial-loader-fill]');
    // initialLoaderCount stores the optional loaded-range estimate for large galleries.
    const initialLoaderCount = overlay.querySelector('[data-lightbox-initial-loader-count]');
    // lightboxMeta stores state or configuration for the gallery front-end flow.
    const lightboxMeta = overlay.querySelector('.lightbox-meta');
    // Keep the compact meter above the caption even when the HUD is hidden.
    const progressCaptionObserver = qualityProgress && lightboxMeta && typeof ResizeObserver === 'function'
        ? new ResizeObserver(([entry]) => {
            const height = entry.borderBoxSize?.[0]?.blockSize ?? entry.target.offsetHeight;
            qualityProgress.style.setProperty('--lightbox-progress-caption-height', `${height}px`);
        }) : null;
    progressCaptionObserver?.observe(lightboxMeta);
    // lightboxDefaultTransitionDuration stores the quick manual viewer blend duration.
    const lightboxDefaultTransitionDuration = 80;
    const manualLightboxTransition = createLightboxManualTransitionControl(overlay, {
        signal: controller.signal,
        onInteraction: showLightboxHud,
    });
    // lightboxSlideshowVisibleDuration stores how long one slideshow image remains stable before the next blend starts.
    /**
     * Initialize the stable photo interval from the existing rendered timing.
     * Type: number. Units: milliseconds. Scope: this viewer's slideshow.
     * Consumers: scheduleLightboxSlideshowNext and runtime interval presets.
     * Rationale: retain the 2000 ms default and existing 500..600000 ms input bounds.
     */
    let lightboxSlideshowVisibleDuration = readLightboxTimingSetting('lightboxSlideshowVisibleMs', 2000, 500, 600000);
    // lightboxSlideshowTransitionDuration stores the slideshow blend duration for automatic picture changes.
    /**
     * Initialize the blend duration without changing existing slideshow playback.
     * Type: number. Units: milliseconds. Scope: this viewer's slideshow.
     * Consumers: currentLightboxTransitionDuration and runtime transition presets.
     * Rationale: retain the 1000 ms default and existing 0..30000 ms input bounds.
     */
    let lightboxSlideshowTransitionDuration = readLightboxTimingSetting('lightboxSlideshowTransitionMs', 1000, 0, 30000);
    /**
     * Offer slow, medium and fast timings relative to the unchanged rendered defaults.
     * Type: {interval:number[],transition:number[]}.
     * Units: milliseconds, ordered slow/medium/fast from left to right. Scope: this viewer instance.
     * Consumers: updateLightboxSlideshowSpeed and the existing scheduler/blend.
     * Rationale: double/default/half preserves medium playback (2000 ms display,
     * 1000 ms blend by default) while keeping the two runtime controls independent.
     */
    const lightboxSlideshowSpeedPresets = {
        interval: [lightboxSlideshowVisibleDuration * 2, lightboxSlideshowVisibleDuration, lightboxSlideshowVisibleDuration / 2],
        transition: [lightboxSlideshowTransitionDuration * 2, lightboxSlideshowTransitionDuration, lightboxSlideshowTransitionDuration / 2],
    };
    const lightboxSlideshowSpeedControls = overlay.querySelector('[data-lightbox-slideshow-speeds]');
    let lightboxSlideshowSpeedPointerActive = false;
    // lightboxSlideshowEnabled stores whether this rendered gallery permits slideshow activation.
    const lightboxSlideshowEnabled = !(overlay instanceof HTMLElement) || overlay.dataset.lightboxSlideshowEnabled !== '0';
    // Resolve the page-wide owner at activation time: an editor/table may have
    // selected a different gallery since this viewer was initialized.
    const musicPlayer = {
        start: (force = false, silent = false) =>
            getGalleryMusicPlayer()?.start(force, silent)
                || Promise.resolve('silent'),
        stop: () => stopGalleryMusicViewer(),
        closeViewer: () => stopGalleryMusicViewer(true),
        resumeRequested: () => getGalleryMusicPlayer()?.resumeRequested(),
    };
    // lightboxPreviewPreloadRadius limits how many nearby preview images are warmed after a photo opens.
    const lightboxPreviewPreloadRadius = 4;
    /**
     * Keep completed progress visible briefly before clearing the photo surface.
     * Type: number. Units: milliseconds. Scope: idle manual fullscreen progress.
     * Consumers: syncLightboxAdjacentProgress(). Rationale: allow the visitor to
     * see completion without leaving status UI over the photograph.
     */
    const LIGHTBOX_PROGRESS_IDLE_HIDE_MS = 1800;
    /**
     * Warm one neighbor on each side of fullscreen and presentation photos.
     * Type: number. Units: photos per direction. Scope: explicit fullscreen and eligible presentation connections.
     * Consumers: preloadAdjacentImages().
     * Rationale: two nearby originals are useful on steps and reversal without
     * opening a large full-resolution window. The resource owner can narrow it.
     */
    const lightboxFullPreloadRadius = 1;
    /**
     * Rank immediate previews above originals and distant fullscreen previews below them.
     * Type: number. Units: queue rank. Scope: immediate and distant preview neighbors.
     * Consumers: preloadAdjacentImages() queue order and cache retention.
     * Rationale: protect quick steps in either direction under decoded byte pressure.
     */
    const lightboxNearestPreviewPriority = 2;
    /**
     * Coalesce new passive quality requests during rapid navigation or layout changes.
     * Type: number. Units: milliseconds. Scope: the active lightbox photo.
     * Consumers: scheduleLightboxQualityUpgrade().
     * Rationale: avoid repeated passive quality evaluation during layout changes.
     */
    const lightboxQualityUpgradeDelay = 150;
    /**
     * Delay navigation busy UI until a cold image load outlasts a brief cache hit.
     * Type: number
     * Units: Milliseconds.
     * Scope: One lightbox setup instance.
     * Consumers: scheduleLightboxNavigationPending().
     * Rationale: Delay transient busy UI so cache-hot navigation does not flash a spinner.
     * @var {number}
     */
    const lightboxNavigationPendingDelay = 140;
    // transitionImage stores state or configuration for the gallery front-end flow.
    let transitionImage = null;
    let lightboxTransitionCard = null;
    let lightboxTransitionTargetsStage = false;
    let lightboxTransitionRetargeted = false;
    let frozenLightboxStageOpacity = null;
    let lightboxTransitionController = null;
    // activeLightboxTransitionToken stores state or configuration for the gallery front-end flow.
    let activeLightboxTransitionToken = 0;
    // pendingLightboxQualityTimer owns the current debounced source-density evaluation.
    let pendingLightboxQualityTimer = 0;
    // activeLightboxQualityRequestToken invalidates late high-resolution decodes after navigation or close.
    let activeLightboxQualityRequestToken = 0;
    // activeLightboxQualityAbortController cancels the active byte-tracked quality transfer on navigation or close.
    let activeLightboxQualityAbortController = null;
    // activeLightboxQualitySource records the current image source without relying on absolute URL normalization.
    let activeLightboxQualitySource = '';
    // pendingLightboxQualitySource prevents duplicate decodes while one larger source is already in flight.
    let pendingLightboxQualitySource = '';
    /** @type {Promise<boolean|void>|null} Same-photo quality work fullscreen can adopt. */
    let pendingLightboxQualityPresentation = null;
    // failedLightboxQualitySources prevents a broken full source from retrying on every gesture.
    const failedLightboxQualitySources = new Set();
    // pendingLightboxNavigationTimer delays the busy indicator so hot cached images do not flash a spinner.
    let pendingLightboxNavigationTimer = 0;
    // Variable `title` stores this steps working value.
    const title = overlay.querySelector('[data-lightbox-title]');
    // Variable `description` stores this steps working value.
    const descriptionOverlay = overlay.querySelector('[data-lightbox-description-overlay]');
    const descriptionEditDialog = overlay.querySelector('[data-lightbox-description-dialog]');
    const descriptionEditForm = descriptionEditDialog?.querySelector('[data-lightbox-description-form]');
    const descriptionEditField = descriptionEditDialog?.querySelector('[data-lightbox-description-field]');
    const descriptionEditStatus = descriptionEditDialog?.querySelector('[data-lightbox-description-status]');
    const descriptionReceipt = overlay.querySelector('[data-lightbox-description-receipt]');
    const descriptionEditSave = descriptionEditDialog?.querySelector('[data-lightbox-description-save]');
    const descriptionEditSaveLabel = descriptionEditSave?.querySelector('[data-lightbox-description-save-label]');
    const descriptionEditCancel = descriptionEditDialog?.querySelector('[data-lightbox-description-cancel]');
    let descriptionEditIdentity = null;
    let descriptionEditGeneration = 0;
    let descriptionEditPending = false;
    const sourceGallery = overlay.querySelector('[data-lightbox-source-gallery]');
    // lightboxHelpPanel stores the optional keyboard shortcut help panel.
    const lightboxHelpPanel = overlay.querySelector('[data-lightbox-help-panel]');
    const lightboxHelpDescription = overlay.querySelector('[data-lightbox-help-description]');
    const lightboxHelpDescriptionText = overlay.querySelector('[data-lightbox-help-description-text]');
    // lightboxHelpButtons stores every shortcut help toggle button.
    const lightboxHelpButtons = Array.from(overlay.querySelectorAll('[data-lightbox-action="help"]'));
    // counters stores desktop and mobile counter hosts that mirror the same position text.
    const counters = Array.from(overlay.querySelectorAll('[data-lightbox-counter]'));
    // Variable `lightboxVotePanel` stores the host for the shared gallery-card vote widget.
    const lightboxVotePanel = overlay.querySelector('[data-lightbox-vote-panel]');
    // Variable `lightboxMapButton` stores this steps working value.
    const lightboxMapButton = overlay.querySelector('[data-lightbox-map]');
    // lightboxMapButtons stores every toolbar and fullscreen map control that mirrors current map availability.
    const lightboxMapButtons = Array.from(overlay.querySelectorAll('[data-lightbox-map]'));
    // lightboxMapSplit stores state or configuration for the gallery front-end flow.
    const lightboxMapSplit = overlay.querySelector('[data-lightbox-map-split]');
    // lightboxMapSplitClose stores state or configuration for the gallery front-end flow.
    const lightboxMapSplitClose = overlay.querySelector('[data-lightbox-map-split-close]');
    // lightboxMapSplitTitle stores state or configuration for the gallery front-end flow.
    const lightboxMapSplitTitle = overlay.querySelector('[data-lightbox-map-split-title]');
    // lightboxMapSplitCanvas stores state or configuration for the gallery front-end flow.
    const lightboxMapSplitCanvas = overlay.querySelector('[data-lightbox-map-split-canvas]');
    // pictureStrip stores the optional nearby-photo browser container rendered only for enhanced public lightbox modes.
    const pictureStrip = overlay.querySelector('[data-lightbox-strip]');
    // pictureStripTrack stores the animated row or 3D plane whose children are rebuilt when the active index changes.
    const pictureStripTrack = overlay.querySelector('[data-lightbox-strip-track]');
    // pictureStripEnabled stores whether the current gallery wants the flat picture-strip mode and the needed markup exists.
    const pictureStripEnabled = lightboxBrowsingMode === 'picture_strip' && pictureStrip instanceof HTMLElement && pictureStripTrack instanceof HTMLElement;
    // threeDCarouselEnabled stores whether the current gallery wants layered neighboring cards behind the main image.
    const threeDCarouselEnabled = lightboxBrowsingMode === '3d_carousel' && pictureStrip instanceof HTMLElement && pictureStripTrack instanceof HTMLElement;
    // lightboxNeighborBrowserEnabled means either enhanced nearby-photo mode owns the shared strip container.
    const lightboxNeighborBrowserEnabled = pictureStripEnabled || threeDCarouselEnabled;
    // pictureStripAnimationToken prevents late animation cleanup from a previous navigation from touching the current strip state.
    let pictureStripAnimationToken = 0;
    let pictureStripAnimationTimer = null;
    // pictureStripLastIndex stores the last rendered center index so the animation direction can be inferred.
    let pictureStripLastIndex = -1;
    // lightboxReturnUrl stores state or configuration for the gallery front-end flow.
    let lightboxReturnUrl = window.location.href;
    // lightboxHistoryActive stores state or configuration for the gallery front-end flow.
    let lightboxHistoryActive = false;
    // initialLightboxLoadActive is true only before the first requested photo is displayed.
    let initialLightboxLoadActive = false;
    // preloadedSources is bounded diagnostic bookkeeping for the current nearby window.
    const preloadedSources = new Set();
    // Rebase keeps the relevant work on a step or direction change.
    const lightboxPreloads = createLightboxPreloadLifecycle({
        signal: controller.signal,
        scheduler: window,
        concurrency: lightboxPreloadConcurrency,
        onSettled: syncLightboxAdjacentProgress,
        canStartOriginal: () => !lightboxNeedsFullSource() || lightboxSlideshowActive
            || (lightboxNavigation.phase === 'displayed' && !lightboxModePreparation
                && !pendingLightboxQualitySource && !lightboxResources?.hasFinishingOriginal()),
        preload: (src, options, reason) => preloadDecodedLightboxImage(src, {...options, reason}),
        onError: (error, src) => {
            if (galleryDevModeEnabled) {
                const errorName = error instanceof Error ? error.name : 'Error';
                devLog(`preload:sync-error:${errorName}:${shortenDevUrl(src)}`);
            }
        },
    });
    let lightboxPreloadDirection = 1;
    // fullscreenHideTimer stores state or configuration for the gallery front-end flow.
    let fullscreenHideTimer = null;
    // lightboxSlideshowTimer stores the automatic advance timer while slideshow mode is active.
    let lightboxSlideshowTimer = null;
    // Reset after each actual commit or presentation intro reveal, never at request time.
    let lightboxStableSince = 0;
    let lightboxAutomaticNavigationToken = null;
    let lightboxSlideshowPendingGeneration = null;
    /** @type {LightboxPreparedPhoto|null} Ready lookahead retained until the stable hold ends. */
    let lightboxSlideshowPreparedPhoto = null;
    let lightboxNavigationRequiresFull = false;
    // The display query guides source selection. Readiness still comes from the resource owner.
    const lightboxHdrOutput = window.matchMedia('(dynamic-range: high)');
    /** @type {LightboxModePreparation|null} Current original preparation or installation. */
    let lightboxModePreparation = null;
    /**
     * Hold black for at least one second while the first authorized image loads.
     * Type: number. Units: milliseconds. Scope: each explicit presentation launch.
     * Consumers: presentGalleryFromStart and scheduleLightboxPresentationIntro.
     * Rationale: 1000 ms gives a calm opening; decoding may extend the hold.
     */
    const LIGHTBOX_PRESENTATION_INTRO_MS = 1000;
    /** @type {{readyAt:number,music:boolean,autoplay:boolean,
     *     fullscreen:Promise<boolean>,
     *     phase:'preparing'|'checking'|'consent'|'revealing',
     *     animation:Animation|null,cover:HTMLElement|null}|null} One cancellable launch, never a slide. */
    let lightboxPresentationIntro = null;
    // lightboxSlideshowScheduleToken invalidates an automatic cycle when slideshow stops or navigation changes.
    let lightboxSlideshowScheduleToken = 0;
    // lightboxSlideshowPreloadController owns one consumer of the shared next-image preparation.
    let lightboxSlideshowPreloadController = null;
    // lightboxSlideshowActive stores whether slideshow mode owns automatic fullscreen advancing.
    let lightboxSlideshowActive = false;
    // touchGesture stores the active mobile stage swipe, when one is in progress.
    let touchGesture = null;
    // mobileSwipeVisualTimer clears temporary swipe animation classes after they settle.
    let mobileSwipeVisualTimer = 0;
    // suppressNextStageClick prevents a completed swipe from also toggling controls through a synthetic tap.
    let suppressNextStageClick = false;
    // lightboxZoomState is presentation-only state for the current decoded image.
    let lightboxZoomState = createLightboxZoomState();
    // Session-only presentation rectangles; never retain pixels or source files.
    const lightboxContentCache = new Map();
    let lightboxContentBounds = null;
    let lightboxContentEnabled = true;
    const lightboxContentButtons = [];
    overlay.querySelectorAll('[data-lightbox-zoom-controls]').forEach((group) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.lightboxAction = 'content-fit';
        button.textContent = '▣';
        group.append(button);
        lightboxContentButtons.push(button);
    });
    controller.signal.addEventListener('abort', () => {
        lightboxContentButtons.forEach((button) => button.remove());
        lightboxContentCache.clear();
    }, {once: true});
    // lightboxZoomAnimationTimer removes the short transform transition after button or keyboard zooming.
    let lightboxZoomAnimationTimer = 0;
    // lightboxZoomPan owns one captured pointer while a zoomed image is dragged.
    let lightboxZoomPan = null;
    // lightboxZoomPointerPosition remembers the latest desktop pointer position over the photo stage.
    let lightboxZoomPointerPosition = null;
    // lightboxZoomPointers tracks only touch pointers that may form a two-pointer pinch.
    const lightboxZoomPointers = new Map();
    // lightboxZoomPinch stores the immutable start geometry for the active pinch.
    let lightboxZoomPinch = null;
    let lightboxWebkitGesture = null;
    // lightboxZoomReclampFrame waits for fullscreen and responsive layout changes before measuring again.
    let lightboxZoomReclampFrame = 0;
    // isMobileTouchDevice stores state or configuration for the gallery front-end flow.
    const isMobileTouchDevice = detectMobileTouchDevice();
    // The automatic mobile lightbox shell fills the viewport without selecting fullscreen mode.
    let mobileFullscreenRequested = false;
    // galleryDevModeEnabled stores state or configuration for the gallery front-end flow.
    const galleryDevModeEnabled = Boolean(document.body?.dataset.devMode === '1' || window.PHPGalleryDevMode?.enabled);
    // galleryDevModeState stores state or configuration for the gallery front-end flow.
    const galleryDevModeState = {
        overlay: null,
        dashboard: null,
        startedAt: performance.now(),
        lastRenderAt: 0,
        currentSource: '',
        currentSourceKind: '',
        sourceStats: new Map(),
        eventLog: [],
        samples: [],
        preloadStarted: 0,
        loadStarted: 0,
        cacheHits: 0,
        cacheMisses: 0,
        decodeErrors: 0,
        evictions: 0,
        frameMs: 0,
        lastFrameAt: 0,
        frameId: 0,
        intervalId: 0,
    };
    lightboxResources = createLightboxResourceLifecycle({
        signal: controller.signal,
        scheduler: window,
        mobile: isMobileTouchDevice,
        deviceMemory: navigator.deviceMemory,
        createImage: () => new Image(),
        fetchImpl: (...args) => fetch(...args),
        onCacheEvent: (event) => {
            if (event.name === 'settled' || event.name === 'evicted') {
                syncLightboxAdjacentProgress();
            }
            if (event.name === 'settled') lightboxPreloads.resume();
            if (event.name === 'deferred' && lightboxBenchmarkDiagnosticsEnabled) {
                recordLightboxBenchmarkEvent('preload_deferred', {
                    source: benchmarkSourceLabel(event.src), reason: event.reason,
                });
            }
            if (event.name === 'inserted' && lightboxBenchmarkDiagnosticsEnabled) {
                lightboxBenchmarkDiagnosticsState.decodedCacheInsertions += 1;
                lightboxBenchmarkDiagnosticsState.lastDecodedCacheInsertionReason = String(event.reason || 'unknown');
                const afterClose = typeof lightboxBenchmarkDiagnosticsState.lastCloseEndedAtMs === 'number' && overlay.hidden;
                if (afterClose) {
                    lightboxBenchmarkDiagnosticsState.decodedCacheInsertionsAfterClose += 1;
                }
                recordLightboxBenchmarkEvent(afterClose ? 'decoded_cache_insert_after_close' : 'decoded_cache_insert', {
                    source: benchmarkSourceLabel(event.src),
                    reason: String(event.reason || 'unknown'),
                    cache_size: lightboxResources.snapshot().entries,
                    since_close_ms: afterClose ? Math.max(0, performance.now() - lightboxBenchmarkDiagnosticsState.lastCloseEndedAtMs) : null,
                    preload_generation: lightboxPreloads.generation,
                });
            }
            if (event.name !== 'evicted') {
                return;
            }
            const telemetryIndex = devFindSourceIndex(event.src);
            if (telemetryIndex >= 0) {
                telemetryLightboxCacheEvent('cache.lightbox.evicted', telemetryIndex);
            }
            if (galleryDevModeEnabled) {
                galleryDevModeState.evictions += 1;
                devLog(`evict:${event.reason}:${shortenDevUrl(event.src)}`);
            }
        },
        onLoadEvent: (event) => {
            if (event.name === 'started') {
                galleryDevModeState.loadStarted += galleryDevModeEnabled ? 1 : 0;
                devMarkSource(event.src, 'loading', 'fresh');
                if (lightboxBenchmarkDiagnosticsEnabled) {
                    lightboxBenchmarkDiagnosticsState.detachedLoadsStarted += 1;
                    lightboxBenchmarkDiagnosticsState.detachedLoadSequence += 1;
                    recordLightboxBenchmarkEvent('image_load_start', {
                        load_id: lightboxBenchmarkDiagnosticsState.detachedLoadSequence,
                        source: benchmarkSourceLabel(event.src),
                        priority: event.priority,
                        preload_generation: lightboxPreloads.generation,
                    });
                }
                return;
            }
            if (event.name === 'completed') {
                devMarkSource(event.src, 'ready', 'decoded');
                if (galleryDevModeEnabled) {
                    const sourceStat = galleryDevModeState.sourceStats.get(event.src);
                    if (sourceStat?.startedAt) {
                        sourceStat.decodeMs = Math.max(0, performance.now() - sourceStat.startedAt);
                    }
                }
                if (lightboxBenchmarkDiagnosticsEnabled) {
                    lightboxBenchmarkDiagnosticsState.detachedLoadsCompleted += 1;
                    recordLightboxBenchmarkEvent('image_load_complete', {
                        source: benchmarkSourceLabel(event.src),
                        width: event.width,
                        height: event.height,
                        preload_generation: lightboxPreloads.generation,
                    });
                }
                return;
            }
            if (event.name === 'aborted') {
                devMarkSource(event.src, 'cancelled', 'abort');
                if (lightboxBenchmarkDiagnosticsEnabled) {
                    lightboxBenchmarkDiagnosticsState.detachedLoadsAborted += 1;
                    recordLightboxBenchmarkEvent('image_load_abort', {
                        source: benchmarkSourceLabel(event.src),
                        preload_generation: lightboxPreloads.generation,
                    });
                }
                return;
            }
            if (event.name === 'timed-out') {
                devMarkSource(event.src, 'error', 'deadline');
                if (lightboxBenchmarkDiagnosticsEnabled) {
                    lightboxBenchmarkDiagnosticsState.detachedLoadsTimedOut += 1;
                    recordLightboxBenchmarkEvent('image_load_timeout', {
                        source: benchmarkSourceLabel(event.src),
                        preload_generation: lightboxPreloads.generation,
                    });
                }
                return;
            }
            if (event.name === 'failed') {
                galleryDevModeState.decodeErrors += galleryDevModeEnabled ? 1 : 0;
                devMarkSource(event.src, 'error', 'load');
                if (lightboxBenchmarkDiagnosticsEnabled) {
                    lightboxBenchmarkDiagnosticsState.detachedLoadsFailed += 1;
                    recordLightboxBenchmarkEvent('image_load_error', {
                        source: benchmarkSourceLabel(event.src),
                        preload_generation: lightboxPreloads.generation,
                    });
                }
            }
        },
    });
    lightboxResources.setHidden(document.hidden, !overlay.hidden);
    setupGalleryDevModeOverlay();
    // supportsPointerGestures stores state or configuration for the gallery front-end flow.
    const supportsPointerGestures = Boolean(window.PointerEvent);
    // Touch events are the most reliable mobile signal for swipes in iOS Safari and Chrome mobile.
    const supportsTouchGestures = Boolean('ontouchstart' in window || navigator.maxTouchPoints > 0);
    // isLightboxDebugEnabled stores state or configuration for the gallery front-end flow.
    const isLightboxDebugEnabled = detectLightboxDebugFlag();
    overlay.classList.toggle('is-mobile-device', isMobileTouchDevice);
    overlay.classList.toggle('is-picture-strip-mode', pictureStripEnabled);
    overlay.classList.toggle('is-3d-carousel-mode', threeDCarouselEnabled);
    if (pictureStrip instanceof HTMLElement) {
        pictureStrip.hidden = !lightboxNeighborBrowserEnabled;
        pictureStrip.setAttribute('aria-label', threeDCarouselEnabled ? i18n('lightbox.3d_carousel_label', '3D carousel nearby photos') : i18n('lightbox.picture_strip_label', 'Nearby photos'));
    }
    prepareMobileLightboxOverlay();
    updateMobileLightboxViewport();
    window.__LIGHTBOX_DEBUG__ = isLightboxDebugEnabled;

    /**
     * Return benchmark-only lightbox internals that are otherwise invisible to Resource Timing.
     * @return {Record<string, unknown>} Serializable viewer lifecycle snapshot.
     */
    function lightboxBenchmarkSnapshot() {
        const currentImage = image instanceof HTMLImageElement ? image : null;
        const memory = performance && performance.memory ? performance.memory : null;
        const preloads = lightboxPreloads.snapshot();
        const resources = lightboxResources.snapshot();
        return {
            recorded_at_ms: performance.now(),
            overlay_hidden: Boolean(overlay.hidden),
            overlay_classes: Array.from(overlay.classList),
            current_index: lightboxNavigation.index,
            displayed_index: displayedLightboxPhoto?.index ?? null,
            displayed_image_id: displayedLightboxPhoto?.card.dataset.imageId || '',
            cards_total: cards.length,
            cards_loaded: cards.reduce((count, card) => count + (card ? 1 : 0), 0),
            pending_metadata_windows: lightboxPendingWindows.size,
            pending_metadata_keys: Array.from(lightboxPendingWindows.keys()).slice(0, 20),
            metadata_generation: lightboxMetadataGeneration,
            metadata_abort_controller_active: Boolean(lightboxMetadataAbortController && !lightboxMetadataAbortController.signal.aborted),
            decoded_image_cache_size: resources.entries,
            estimated_retained_bytes: resources.estimatedBytes,
            estimated_decoded_bytes: resources.estimatedDecodedBytes,
            estimated_presentation_bytes: resources.estimatedPresentationBytes,
            preloaded_encoded_bytes: resources.preloadedEncodedBytes,
            reusable_response_bytes: resources.reusableResponseBytes,
            decoded_budget_bytes: resources.budgetBytes,
            resource_budget_ceiling_bytes: resources.budgetCeilingBytes,
            transfer_buffer_bytes: resources.bufferedBytes,
            peak_estimated_retained_bytes: resources.peakEstimatedBytes,
            peak_active_resource_operations: resources.peakActiveOperations,
            peak_pending_resources: resources.peakPending,
            presentation_lease_sources: resources.presentationLeaseSources,
            presentation_surfaces: resources.presentationSurfaces,
            idle_cleanup_scheduled: resources.idleCleanupScheduled,
            hidden_cleanup_scheduled: resources.hiddenCleanupScheduled,
            cache_hits: resources.cacheHits,
            cache_misses: resources.cacheMisses,
            shared_pending_flights: resources.sharedFlights,
            resource_retries: resources.retries,
            resource_pressure: resources.memoryPressure,
            preloaded_sources_size: preloadedSources.size,
            preload_queue_length: preloads.queued,
            queued_sources_size: preloads.queuedSources,
            active_preloads: preloads.active,
            detached_image_loads: resources.activeDetachedImageLoads,
            tracked_loads: resources.activeTrackedLoads,
            fetch_transfers: resources.activeFetchTransfers,
            preload_generation: lightboxPreloads.generation,
            slideshow_active: lightboxSlideshowActive,
            fullscreen_active: isLightboxFullscreen(),
            image: currentImage ? {
                src_present: currentImage.hasAttribute('src'),
                complete: currentImage.complete,
                natural_width: currentImage.naturalWidth,
                natural_height: currentImage.naturalHeight,
                current_src: currentImage.currentSrc ? currentImage.currentSrc.slice(0, 700) : '',
            } : null,
            js_heap: memory ? {
                used_js_heap_size: Number(memory.usedJSHeapSize || 0),
                total_js_heap_size: Number(memory.totalJSHeapSize || 0),
                js_heap_size_limit: Number(memory.jsHeapSizeLimit || 0),
            } : null,
            counters: {
                metadata_requests_started: lightboxBenchmarkDiagnosticsState.metadataRequestsStarted,
                metadata_requests_reused: lightboxBenchmarkDiagnosticsState.metadataRequestsReused,
                metadata_requests_skipped_loaded: lightboxBenchmarkDiagnosticsState.metadataRequestsSkippedLoaded,
                metadata_requests_completed: lightboxBenchmarkDiagnosticsState.metadataRequestsCompleted,
                metadata_requests_aborted: lightboxBenchmarkDiagnosticsState.metadataRequestsAborted,
                metadata_requests_failed: lightboxBenchmarkDiagnosticsState.metadataRequestsFailed,
                metadata_items_merged: lightboxBenchmarkDiagnosticsState.metadataItemsMerged,
                metadata_cancel_calls: lightboxBenchmarkDiagnosticsState.metadataCancelCalls,
                metadata_pending_at_last_cancel: lightboxBenchmarkDiagnosticsState.metadataPendingAtLastCancel,
                open_calls: lightboxBenchmarkDiagnosticsState.openCalls,
                close_calls: lightboxBenchmarkDiagnosticsState.closeCalls,
                navigation_calls: lightboxBenchmarkDiagnosticsState.navigationCalls,
                detached_loads_started: lightboxBenchmarkDiagnosticsState.detachedLoadsStarted,
                detached_loads_completed: lightboxBenchmarkDiagnosticsState.detachedLoadsCompleted,
                detached_loads_aborted: lightboxBenchmarkDiagnosticsState.detachedLoadsAborted,
                detached_loads_failed: lightboxBenchmarkDiagnosticsState.detachedLoadsFailed,
                detached_loads_timed_out: lightboxBenchmarkDiagnosticsState.detachedLoadsTimedOut,
                decoded_cache_insertions: lightboxBenchmarkDiagnosticsState.decodedCacheInsertions,
                decoded_cache_insertions_after_close: lightboxBenchmarkDiagnosticsState.decodedCacheInsertionsAfterClose,
                last_decoded_cache_insertion_reason: lightboxBenchmarkDiagnosticsState.lastDecodedCacheInsertionReason,
                last_close_ended_at_ms: lightboxBenchmarkDiagnosticsState.lastCloseEndedAtMs,
            },
            events: lightboxBenchmarkDiagnosticsState.events.slice(-100),
        };
    }

    // benchmarkSnapshotFunction is kept so teardown removes only the API installed by this lightbox instance.
    const benchmarkSnapshotFunction = lightboxBenchmarkDiagnosticsEnabled ? lightboxBenchmarkSnapshot : null;
    if (benchmarkSnapshotFunction) {
        window.PHPGalleryBenchmarkDiagnostics = window.PHPGalleryBenchmarkDiagnostics || {};
        window.PHPGalleryBenchmarkDiagnostics.lightboxSnapshot = benchmarkSnapshotFunction;
        recordLightboxBenchmarkEvent('diagnostics_ready', {
            cards_total: cards.length,
            cards_loaded: cards.reduce((count, card) => count + (card ? 1 : 0), 0),
        });
    }

    galleryLightboxState.cleanup = () => {
        musicPlayer.closeViewer();
        cancelLightboxMetadataRequests();
        controller.abort();
        lightboxNavigation.dispose();
        displayedLightboxPhoto = null;
        updateLightboxDescriptionOverlay();
        lightboxResources?.dispose();
        cards = [];
        clearPendingLightboxQualityUpgrade();
        if (lightboxModePreparation) cancelLightboxModePreparation();
        progressCaptionObserver?.disconnect();
        qualityProgress?.remove();
        adjacentProgressStatus?.remove();
        currentProgressStatus?.remove();
        clearLightboxProgressIdleTimer();
        clearLightboxNavigationPending();
        clearLightboxHudTimer();
        activeLightboxTransitionToken += 1;
        clearLightboxNavigationPending();
        clearLightboxNavigationFailure();
        resetMobileSwipeVisuals(false);
        stopLightboxSlideshow(false);
        removeTransitionImage();
        preloadedSources.clear();
        resetLightboxPreloadQueue();
        lightboxGalleryMapPayloadPromises.clear();
        failedLightboxQualitySources.clear();
        stopGalleryDevModeMonitoring();
        if (galleryDevModeState.overlay) {
            galleryDevModeState.overlay.remove();
            galleryDevModeState.overlay = null;
            galleryDevModeState.text = null;
            galleryDevModeState.canvas = null;
            galleryDevModeState.canvasContext = null;
        }
        closeLightboxMapSplit();
        if (overlay?.galleryLeafletMap) {
            overlay.galleryLeafletMap.remove();
            overlay.galleryLeafletMap = null;
        }
        const mapOverlay = document.querySelector('[data-map-overlay]');
        if (mapOverlay?.galleryMapOverlayCloseController) {
            mapOverlay.galleryMapOverlayCloseController.abort();
            mapOverlay.galleryMapOverlayCloseController = null;
        }
        if (mapOverlay?.galleryLeafletMap) {
            mapOverlay.galleryLeafletMap.remove();
            mapOverlay.galleryLeafletMap = null;
        }
        if (mapOverlay instanceof HTMLElement) {
            mapOverlay.hidden = true;
        }
        if (document.fullscreenElement === overlay && document.exitFullscreen) {
            document.exitFullscreen().catch(() => undefined);
        }
        overlay.hidden = true;
        overlay.classList.remove('is-css-fullscreen');
        closePublicModal(overlay, false);
        if (mapOverlay instanceof HTMLElement) closePublicModal(mapOverlay, false);
        overlay.classList.remove('is-fullscreen', 'is-mobile-fullscreen', 'is-ui-visible', 'is-map-split', 'is-map-split-disabled', 'is-slideshow', 'is-picture-strip-animating', 'is-3d-carousel-mode');
        overlay.classList.toggle('is-picture-strip-mode', pictureStripEnabled);
        overlay.classList.toggle('is-3d-carousel-mode', threeDCarouselEnabled);
        replacePictureStripItems();
        if (pictureStrip instanceof HTMLElement) {
            pictureStrip.hidden = !lightboxNeighborBrowserEnabled;
        }
        overlay.removeAttribute('data-current-image-id');
        overlay.removeAttribute('data-current-title');
        if (image) {
            image.removeAttribute('src');
        }
        if (benchmarkSnapshotFunction && window.PHPGalleryBenchmarkDiagnostics?.lightboxSnapshot === benchmarkSnapshotFunction) {
            delete window.PHPGalleryBenchmarkDiagnostics.lightboxSnapshot;
        }
        document.documentElement.classList.remove('has-lightbox', 'has-mobile-lightbox');
        document.body.classList.remove('has-lightbox', 'has-mobile-lightbox', 'has-map-overlay');
    };

        /**
     * Move the mobile overlay to the body root so fixed positioning is not affected by page layout wrappers.
         * @returns {void} Moves the mobile overlay under the body so fixed positioning uses the viewport.
     */
    function prepareMobileLightboxOverlay() {
        if (!isMobileTouchDevice || overlay.parentElement === document.body) {
            return;
        }
        document.body.append(overlay);
    }

        /**
     * Keep the CSS fullscreen shell aligned with the currently visible mobile viewport.
         * @returns {void} Writes current visual viewport offsets and dimensions to CSS variables.
     */
    function updateMobileLightboxViewport() {
        if (!isMobileTouchDevice) {
            positionLightboxDescriptionDialog();
            return;
        }
        const viewport = window.visualViewport;
        const viewportTop = Math.max(0, Math.round(viewport?.offsetTop || 0));
        const viewportWidth = Math.max(1, Math.round(viewport?.width || window.innerWidth || document.documentElement.clientWidth || 1));
        const viewportHeight = Math.max(1, Math.round(viewport?.height || window.innerHeight || document.documentElement.clientHeight || 1));
        overlay.style.setProperty('--lightbox-mobile-viewport-top', `${viewportTop}px`);
        overlay.style.setProperty('--lightbox-mobile-viewport-width', `${viewportWidth}px`);
        overlay.style.setProperty('--lightbox-mobile-viewport-height', `${viewportHeight}px`);
        positionLightboxDescriptionDialog();
    }

        /**
     * Handles clear lightbox stage focus behavior for the gallery UI.
         * @returns {void} Blurs the stage link only when it currently owns focus.
     */
    function clearLightboxStageFocus() {
        if (stageLink && document.activeElement === stageLink) {
            stageLink.blur();
        }
    }

    /**
     * Cancel pending quality evaluation and invalidate any background decode.
     * @returns {void} Cancels quality work and clears the active quality request state.
     */
    function clearPendingLightboxQualityUpgrade() {
        if (pendingLightboxQualityTimer) {
            window.clearTimeout(pendingLightboxQualityTimer);
            pendingLightboxQualityTimer = 0;
        }
        if (activeLightboxQualityAbortController) {
            activeLightboxQualityAbortController.abort();
            activeLightboxQualityAbortController = null;
        }
        const hadPendingSource = Boolean(pendingLightboxQualitySource);
        activeLightboxQualityRequestToken += 1;
        pendingLightboxQualitySource = '';
        pendingLightboxQualityPresentation = null;
        setLightboxQualityLoading(false);
        if (hadPendingSource && !overlay.hidden) lightboxPreloads.resume();
    }


    /**
     * Report whether a quality request still owns the shared quality-loading state.
     *
     * @param {number} qualityToken Quality generation captured when the request started.
     * @param {AbortController} qualityAbortController Controller created for the request.
     * @param {string} source Expected pending quality source.
     * @return {boolean} True only while this request owns shared quality state.
     */
    function ownsLightboxQualityRequest(qualityToken, qualityAbortController, source) {
        return qualityToken === activeLightboxQualityRequestToken
            && activeLightboxQualityAbortController === qualityAbortController
            && pendingLightboxQualitySource === source;
    }

    /**
     * Finalize quality-loading state only when the completing request still owns it.
     *
     * @param {number} qualityToken Quality generation captured when the request started.
     * @param {AbortController} qualityAbortController Controller created for the request.
     * @param {string} source Expected pending quality source.
     * @return {boolean} True when the current quality owner was finalized.
     */
    function finalizeLightboxQualityRequest(qualityToken, qualityAbortController, source) {
        if (!ownsLightboxQualityRequest(qualityToken, qualityAbortController, source)) {
            return false;
        }
        pendingLightboxQualitySource = '';
        activeLightboxQualityAbortController = null;
        setLightboxQualityLoading(false);
        if (!overlay.hidden) lightboxPreloads.resume();
        return true;
    }

    /**
     * Update byte progress only while the tracked request still owns the active photo quality state.
     *
     * @param {LightboxDisplayedPhoto|null} photo Captured committed identity for this quality request.
     * @param {number} qualityToken Quality generation captured when the request started.
     * @param {AbortController} qualityAbortController Controller created for the request.
     * @param {string} source Expected pending quality source.
     * @param {number} loadedBytes Number of response bytes received so far.
     * @param {number} totalBytes Total response size when known.
     * @returns {void} Forwards byte progress only while the matching image and quality requests own state.
     */
    function setOwnedLightboxQualityProgress(photo, qualityToken, qualityAbortController, source, loadedBytes, totalBytes) {
        if (
            !ownsDisplayedLightboxPhoto(photo)
            || !ownsLightboxQualityRequest(qualityToken, qualityAbortController, source)
        ) {
            return;
        }
        setLightboxQualityProgress(loadedBytes, totalBytes);
    }

    /**
     * Format a byte-transfer pair with one shared dynamically selected unit.
     *
     * Using the total size to choose the unit keeps values such as
     * `8.4 MB / 22.7 MB` directly comparable throughout the transfer.
     *
     * @param {number} loadedBytes Number of response bytes received so far.
     * @param {number} totalBytes Total response size from Content-Length, when known.
     * @return {string} Human-readable transfer amount.
     */
    function formatLightboxQualityTransfer(loadedBytes, totalBytes) {
        const loaded = Math.max(0, Number(loadedBytes) || 0);
        const total = Math.max(0, Number(totalBytes) || 0);
        const reference = Math.max(loaded, total);
        const units = ['B', 'KB', 'MB', 'GB'];
        let divisor = 1;
        let unitIndex = 0;
        while (reference / divisor >= 1024 && unitIndex < units.length - 1) {
            divisor *= 1024;
            unitIndex += 1;
        }
        const digits = unitIndex === 0 ? 0 : 1;
        const loadedText = (loaded / divisor).toFixed(digits);
        if (total <= 0) {
            return `${loadedText} ${units[unitIndex]}`;
        }
        return `${loadedText} ${units[unitIndex]} / ${(total / divisor).toFixed(digits)} ${units[unitIndex]}`;
    }

    /**
     * Update the visible lightbox/fullscreen quality-transfer metrics from real response bytes.
     *
     * @param {number} loadedBytes Number of response bytes received so far.
     * @param {number} totalBytes Total response size from Content-Length, when known.
     * @returns {void} Renders byte and percentage progress for the active quality request.
     */
    function setLightboxQualityProgress(loadedBytes, totalBytes) {
        const loaded = Math.max(0, Number(loadedBytes) || 0);
        const total = Math.max(0, Number(totalBytes) || 0);
        const percent = total > 0 ? Math.max(0, Math.min(100, (loaded / total) * 100)) : 0;
        if (qualityProgressFill instanceof HTMLElement) {
            // Transforming a full-width fill is both layout-cheap and exact for rapidly arriving
            // stream chunks. A CSS width transition causes repeated progress updates to retarget
            // the same in-flight animation, which makes the visual bar lag far behind its metrics.
            qualityProgressFill.classList.toggle('is-indeterminate', total === 0);
            qualityProgressFill.style.transform = total > 0 ? `scaleX(${(percent / 100).toFixed(4)})` : '';
        }
        if (qualityProgressPercent instanceof HTMLElement) {
            qualityProgressPercent.textContent = total > 0 ? `${Math.floor(percent)}%` : '…';
        }
        if (total > 0) currentProgressStatus?.setAttribute('aria-valuenow', String(Math.floor(percent)));
        else currentProgressStatus?.removeAttribute('aria-valuenow');
        if (qualityProgressBytes instanceof HTMLElement) {
            qualityProgressBytes.textContent = formatLightboxQualityTransfer(loaded, total);
        }
    }

    /**
     * Synchronize the visible quality indicator and accessible full-quality loading status.
     *
     * Both normal lightbox and fullscreen use the same progress bar for tracked
     * transfers and foreground original preparation.
     *
     * @param {boolean} loading Whether tracked quality work is in progress, defaulting to the current request.
     * @returns {void} Updates quality-loading classes, progress visibility, and accessible status.
     */
    function setLightboxQualityLoading(loading = Boolean(pendingLightboxQualitySource)) {
        const isLoading = Boolean((loading || lightboxModePreparation?.showProgress) && !overlay.hidden);
        const navigationLoading = overlay.classList.contains('is-navigation-loading');
        const navigationError = overlay.classList.contains('is-navigation-error');
        overlay.classList.toggle('is-quality-loading', isLoading);
        if (qualityProgress instanceof HTMLElement) {
            qualityProgress.hidden = !(isLoading || navigationLoading || navigationError);
            if (!isLoading && !navigationLoading && !navigationError) {
                setLightboxQualityProgress(0, 0);
            }
        }
        syncLightboxAdjacentProgress();
        if (stageLink instanceof HTMLElement) {
            if (isLoading) {
                const label = i18n('lightbox.quality_loading', 'Loading full-quality image...');
                stageLink.setAttribute('aria-busy', 'true');
                stageLink.dataset.qualityLoadingLabel = label;
                if (zoomAnnouncement instanceof HTMLElement) {
                    zoomAnnouncement.textContent = label;
                }
            } else if (!navigationLoading && !navigationError) {
                stageLink.removeAttribute('aria-busy');
                delete stageLink.dataset.qualityLoadingLabel;
                delete stageLink.dataset.navigationLoadingLabel;
                if (zoomAnnouncement instanceof HTMLElement) {
                    zoomAnnouncement.textContent = '';
                }
            }
        }
    }

    /**
     * Reuse the shared progress bar as an indeterminate navigation indicator.
     *
     * Preview images are loaded through HTMLImageElement, which does not expose
     * response byte counts. The bar therefore stays explicitly indeterminate until
     * the decoded preview is ready, instead of falling back to the legacy spinner.
     *
     * @param {boolean} loading Whether navigation is waiting for the target preview.
     * @returns {void} Updates the navigation loading indicator and accessible status.
     */
    function setLightboxNavigationLoading(loading) {
        const isLoading = Boolean(loading && !overlay.hidden);
        const qualityLoading = overlay.classList.contains('is-quality-loading');
        const navigationError = overlay.classList.contains('is-navigation-error');
        overlay.classList.toggle('is-navigation-loading', isLoading);
        if (qualityProgress instanceof HTMLElement) {
            qualityProgress.hidden = !(isLoading || qualityLoading || navigationError);
        }
        if (isLoading && !qualityLoading) {
            if (qualityProgressPercent instanceof HTMLElement) {
                qualityProgressPercent.textContent = '…';
            }
            if (qualityProgressBytes instanceof HTMLElement) {
                qualityProgressBytes.textContent = i18n('lightbox.image_loading', 'Loading image...');
            }
        } else if (!isLoading && !qualityLoading && !navigationError) {
            setLightboxQualityProgress(0, 0);
        }
        syncLightboxAdjacentProgress();
        if (!(stageLink instanceof HTMLElement)) {
            return;
        }
        if (isLoading && !qualityLoading) {
            const label = i18n('lightbox.image_loading', 'Loading image...');
            stageLink.setAttribute('aria-busy', 'true');
            stageLink.dataset.navigationLoadingLabel = label;
            if (zoomAnnouncement instanceof HTMLElement) {
                zoomAnnouncement.textContent = label;
            }
            return;
        }
        if (!isLoading && !qualityLoading && !navigationError) {
            stageLink.removeAttribute('aria-busy');
            delete stageLink.dataset.navigationLoadingLabel;
            delete stageLink.dataset.qualityLoadingLabel;
            if (zoomAnnouncement instanceof HTMLElement) {
                zoomAnnouncement.textContent = '';
            }
        }
    }

        /**
     * Report whether an async lightbox image request still belongs to the active photo.
     *
     * @param {number} index Requested lightbox index.
     * @param {number} token Generation captured when the navigation started.
     * @return {boolean} True when the request may still update the visible image.
     */
    function isCurrentLightboxImageRequest(index, token) {
        return !controller.signal.aborted && lightboxNavigation.isCurrent(index, token);
    }

    /**
     * Verify the current display owns an action independently of pending navigation.
     * @param {LightboxDisplayedPhoto|null} photo Identity captured from the committed stage.
     * @returns {boolean} True while this photo still owns visible actions.
     */
    function ownsDisplayedLightboxPhoto(photo) {
        return photo !== null && displayedLightboxPhoto === photo && !overlay.hidden
            && !controller.signal.aborted
            && image.dataset.lightboxImageId === String(photo.card.dataset.imageId || photo.index);
    }

    /**
     * Match an already displayed photo to the active navigation intent.
     * @param {LightboxDisplayedPhoto} photo Committed photo that owns the current stage.
     * @returns {boolean} True when navigation and the committed photo share the same target.
     */
    function ownsDisplayedLightboxNavigation(photo) {
        return isCurrentLightboxImageRequest(photo.index, lightboxNavigation.generation)
            && lightboxNavigation.imageId === String(photo.card.dataset.imageId || '');
    }

        /**
     * Clear the delayed busy state used while a fast navigation waits for decoding.
     *
     * @param {number|null} token Optional navigation generation that must still be current.
     * @return {void} Clears the owned navigation timer and busy state.
     */
    function clearLightboxNavigationPending(token = null) {
        if (token !== null && lightboxNavigation.generation !== token) {
            return;
        }
        if (pendingLightboxNavigationTimer) {
            window.clearTimeout(pendingLightboxNavigationTimer);
            pendingLightboxNavigationTimer = 0;
        }
        setLightboxNavigationLoading(false);
    }

        /**
     * Show a subtle busy state only when a requested image is not ready quickly.
     *
     * @param {number} index Requested lightbox index.
     * @param {number} token Navigation generation captured when the request started.
     * @param {string} targetSrc Image URL expected to appear first.
     * @return {void} Schedules the owner-checked delayed busy state.
     */
    function scheduleLightboxNavigationPending(index, token, targetSrc) {
        clearLightboxNavigationPending();
        if (targetSrc && lightboxResources.sourceFor(image) === targetSrc) {
            return;
        }
        const timer = window.setTimeout(() => {
            if (pendingLightboxNavigationTimer !== timer) {
                return;
            }
            pendingLightboxNavigationTimer = 0;
            if (
                isCurrentLightboxImageRequest(index, token)
                && (!targetSrc || lightboxResources.sourceFor(image) !== targetSrc)
            ) {
                setLightboxNavigationLoading(true);
            }
        }, lightboxNavigationPendingDelay);
        pendingLightboxNavigationTimer = timer;
    }

    /**
     * Clear a recoverable navigation failure only when the caller owns it.
     *
     * @param {number|null} token Optional navigation generation that must still be current.
     * @return {void} Clears recoverable failure presentation for the current generation.
     */
    function clearLightboxNavigationFailure(token = null) {
        if (token !== null && lightboxNavigation.generation !== token) {
            return;
        }
        overlay.classList.remove('is-navigation-error');
        if (!overlay.classList.contains('is-navigation-loading') && !overlay.classList.contains('is-quality-loading')) {
            if (qualityProgress instanceof HTMLElement) {
                qualityProgress.hidden = true;
            }
            setLightboxQualityProgress(0, 0);
        }
    }

    /**
     * Expose a terminal image-presentation failure without blocking later navigation.
     *
     * @param {number} index Requested lightbox index.
     * @param {number} token Navigation generation that owns the failure.
     * @param {string} reason Bounded diagnostic reason.
     * @return {void} Shows failure only while the captured navigation remains current.
     */
    function showLightboxNavigationFailure(index, token, reason) {
        if (!isCurrentLightboxImageRequest(index, token)) {
            return;
        }
        overlay.classList.add('is-navigation-error');
        const label = i18n('lightbox.image_load_failed', 'Lightbox image load failed.');
        if (qualityProgress instanceof HTMLElement) {
            qualityProgress.hidden = false;
        }
        if (qualityProgressPercent instanceof HTMLElement) {
            qualityProgressPercent.textContent = '!';
        }
        if (qualityProgressBytes instanceof HTMLElement) {
            qualityProgressBytes.textContent = label;
        }
        if (stageLink instanceof HTMLElement) {
            stageLink.removeAttribute('aria-busy');
            delete stageLink.dataset.navigationLoadingLabel;
            delete stageLink.dataset.qualityLoadingLabel;
        }
        if (zoomAnnouncement instanceof HTMLElement) {
            zoomAnnouncement.textContent = label;
        }
        markLightboxNavigationDiagnostic(index, token, 'failed', reason);
    }

    /**
     * Record compact ownership state for the DEV overlay without treating historical source readiness as current presentation success.
     *
     * @param {number} index Requested lightbox index.
     * @param {number} token Navigation generation returned by the lifecycle owner.
     * @param {string} stage Current navigation stage.
     * @param {string} reason Optional terminal or wait reason.
     * @return {void} Updates the canonical phase and bounded optional diagnostic log.
     */
    function markLightboxNavigationDiagnostic(index, token, stage, reason = '') {
        const isTerminal = stage === 'displayed' || stage === 'failed';
        const snapshot = isTerminal ? lightboxNavigation.snapshot() : null;
        const accepted = isTerminal
            ? lightboxNavigation.isCurrent(index, token) && snapshot.phase === stage
            : lightboxNavigation.setPhase(index, token, stage, reason);
        if (!accepted) {
            return;
        }
        devLog(`nav:t${token}:#${index + 1}:${stage}`);
    }

    /**
     * Return one bounded diagnostic label for a synchronous/asynchronous navigation exception.
     *
     * @param {string} phase Navigation phase that raised the exception.
     * @param {Error|string|null|undefined} error Thrown or rejected value used only for its safe error class.
     * @return {string} Bounded diagnostic reason safe for the development overlay.
     */
    function lightboxNavigationExceptionReason(phase, error) {
        const errorName = error instanceof Error && error.name ? error.name : 'Error';
        return `${phase}:${errorName}`.replace(/\s+/g, ' ').slice(0, 64);
    }

    /**
     * Start one navigation transaction before metadata, image, transition, or quality work can become stale.
     *
     * @param {number} index Requested lightbox index.
     * @param {string} imageId Known card identity, or the ID at the requested index.
     * @param {boolean} [retargetFade=false] Whether manual input can carry a partially visible blend.
     * @return {number} Navigation generation owned by this intent, or -1 after disposal.
     */
    function beginLightboxNavigationTransaction(index, imageId = String(cards[index]?.dataset.imageId || ''), retargetFade = false) {
        const transaction = lightboxNavigation.begin(index, imageId);
        if (!transaction) {
            return -1;
        }
        updateLightboxDescriptionOverlay();
        activeLightboxTransitionToken += 1;
        clearLightboxNavigationPending();
        clearLightboxNavigationFailure();
        clearPendingLightboxQualityUpgrade();
        cancelLightboxModePreparation();
        if (!retargetFade || !freezeLightboxUnderlay()) removeTransitionImage();
        lightboxResources.sweep();
        markLightboxNavigationDiagnostic(index, transaction.generation, 'intent');
        return transaction.generation;
    }

    /**
     * Terminate the current preview/main transaction on every settled outcome.
     *
     * @param {number} index Requested lightbox index.
     * @param {number} token Navigation generation owned by the lifecycle owner.
     * @param {boolean} wasDisplayed Whether target pixels became the live image.
     * @param {string} failureReason Diagnostic reason used only when presentation failed.
     * @return {boolean} True when the current transaction displayed successfully.
     */
    function finalizeLightboxNavigationTransaction(index, token, wasDisplayed, failureReason = 'presentation') {
        if (!isCurrentLightboxImageRequest(index, token)) {
            return false;
        }
        lightboxNavigation.settle(index, token, wasDisplayed ? 'displayed' : 'failed', wasDisplayed ? '' : failureReason);
        clearLightboxNavigationPending(token);
        setLightboxQualityLoading();
        hideInitialLightboxLoader();
        if (!wasDisplayed) {
            cancelLightboxModePreparation();
            if (lightboxSlideshowActive) stopLightboxSlideshow();
            cancelLightboxPresentationIntro();
            activeLightboxTransitionToken += 1;
            removeTransitionImage();
            showLightboxNavigationFailure(index, token, failureReason);
            return false;
        }
        clearLightboxNavigationFailure(token);
        markLightboxNavigationDiagnostic(index, token, 'displayed');
        updateLightboxDescriptionOverlay();
        if (!lightboxPresentationIntro) reportDisplayedLightboxPhotoOpened();
        lightboxStableSince = performance.now();
        preloadAdjacentImages(index);
        if (!lightboxNeedsFullSource()) {
            scheduleLightboxQualityUpgrade();
        } else if (!lightboxPresentationIntro && !lightboxNavigationRequiresFull) {
            void ensureCurrentLightboxFullSource();
        }
        scheduleLightboxSlideshowNext();
        return true;
    }

        /**
     * Read one numeric lightbox timing setting from the server-rendered overlay.
     *
     * The current markup only exposes defaults. Keeping the values in data
     * attributes makes future admin settings possible without changing the
     * slideshow scheduler again.
     *
     * @param {string} datasetKey Overlay dataset key to read.
     * @param {number} fallbackMs Fallback duration in milliseconds.
     * @param {number} minimumMs Lowest accepted duration in milliseconds.
     * @param {number} maximumMs Highest accepted duration in milliseconds.
     * @return {number} Safe duration in milliseconds.
     */
    function readLightboxTimingSetting(datasetKey, fallbackMs, minimumMs, maximumMs) {
        const rawValue = Number.parseInt(overlay.dataset[datasetKey] || '', 10);
        if (!Number.isFinite(rawValue)) {
            return fallbackMs;
        }
        return Math.max(minimumMs, Math.min(maximumMs, rawValue));
    }

    /**
     * Read the independent transition duration for a captured navigation intent.
     *
     * @param {boolean} automatic Whether the slideshow timer triggered this navigation.
     * @return {number} Transition duration in milliseconds.
     */
    function currentLightboxTransitionDuration(automatic = lightboxSlideshowActive) {
        if (automatic) return lightboxSlideshowTransitionDuration;
        return isManualLightboxFullscreen() || lightboxHdrOutput.matches
            ? manualLightboxTransition.duration : lightboxDefaultTransitionDuration;
    }

        /**
     * Load the presentation module only for the existing administrator development mode.
     * @return {void} Starts guarded optional dashboard setup.
     */
    function setupGalleryDevModeOverlay() {
        if (!galleryDevModeEnabled) return;
        // JavaScript assets are immutable: this dependency must follow the same
        // content revision as its parent so a cached intermediate dashboard retires.
        const moduleUrl = new URL('./lightbox-dev-dashboard.js', import.meta.url);
        const entrypointRevision = String(document.querySelector('script[data-gallery-asset-revision]')?.dataset.galleryAssetRevision || '').trim();
        const parentRevision = new URL(import.meta.url).searchParams.get('v') || '';
        moduleUrl.searchParams.set('v', entrypointRevision || parentRevision || '20261005-dev-dashboard-v2');
        import(moduleUrl.href).then(({createLightboxDevDashboard}) => {
            if (controller.signal.aborted) return;
            const dashboard = createLightboxDevDashboard(overlay, controller.signal, renderGalleryDevModeOverlay);
            galleryDevModeState.dashboard = dashboard;
            galleryDevModeState.overlay = dashboard.element;
            if (!overlay.hidden) startGalleryDevModeMonitoring();
        }).catch(() => {
            // Diagnostics are optional; a failed asset must never interrupt photo presentation.
        });
    }

    /**
     * Start development-only lightbox diagnostics while the viewer is active.
     * @return {void} Updates optional diagnostic state.
     */
    function startGalleryDevModeMonitoring() {
        if (!galleryDevModeEnabled || controller.signal.aborted || !galleryDevModeState.dashboard) {
            return;
        }
        if (!galleryDevModeState.frameId) {
            galleryDevModeState.lastFrameAt = 0;
            galleryDevModeState.frameId = requestAnimationFrame(devFrameTick);
        }
        if (!galleryDevModeState.intervalId) {
            galleryDevModeState.intervalId = window.setInterval(
                renderGalleryDevModeOverlay,
                LIGHTBOX_DEV_DIAGNOSTICS_INTERVAL_MILLISECONDS,
            );
        }
        renderGalleryDevModeOverlay();
    }

    /**
     * Stop development-only diagnostics when the lightbox is not visible.
     * @return {void} Updates optional diagnostic state.
     */
    function stopGalleryDevModeMonitoring() {
        if (galleryDevModeState.frameId) {
            window.cancelAnimationFrame(galleryDevModeState.frameId);
            galleryDevModeState.frameId = 0;
        }
        if (galleryDevModeState.intervalId) {
            window.clearInterval(galleryDevModeState.intervalId);
            galleryDevModeState.intervalId = 0;
        }
        galleryDevModeState.lastFrameAt = 0;
    }

        /**
     * Handles dev frame tick behavior for the gallery UI.
     *
     * @param {number} timestamp Animation callback timestamp in milliseconds.
     * @return {void} Updates optional diagnostic state.
     */
    function devFrameTick(timestamp) {
        if (!galleryDevModeEnabled || controller.signal.aborted) {
            return;
        }
        if (galleryDevModeState.lastFrameAt > 0 && !document.hidden) {
            galleryDevModeState.frameMs = timestamp - galleryDevModeState.lastFrameAt;
        }
        galleryDevModeState.lastFrameAt = timestamp;
        galleryDevModeState.frameId = requestAnimationFrame(devFrameTick);
    }

        /**
     * Handles dev register source behavior for the gallery UI.
     *
     * @param {string} src Authorized source URL.
     * @param {string} kind Source quality tier.
     * @param {number} index Zero-based card index.
     * @param {string} status Latest diagnostic lifecycle state.
     * @return {Record<string, string|number>|null} Source observations when development mode is enabled.
     */
    function devRegisterSource(src, kind, index, status) {
        if (!galleryDevModeEnabled || !src) {
            return null;
        }
        // existing stores state or configuration for the gallery front-end flow.
        const existing = galleryDevModeState.sourceStats.get(src) || {};
        // card stores state or configuration for the gallery front-end flow.
        const card = cards[index] || null;
        // width stores state or configuration for the gallery front-end flow.
        const width = Number.parseInt(card?.dataset.imageWidth || '0', 10) || existing.width || 0;
        // height stores state or configuration for the gallery front-end flow.
        const height = Number.parseInt(card?.dataset.imageHeight || '0', 10) || existing.height || 0;
        // stat stores state or configuration for the gallery front-end flow.
        const stat = {
            src,
            kind: existing.kind || kind,
            index: Number.isInteger(existing.index) ? existing.index : index,
            status: status || existing.status || 'idle',
            width,
            height,
            naturalWidth: existing.naturalWidth || 0,
            naturalHeight: existing.naturalHeight || 0,
            startedAt: existing.startedAt || 0,
            finishedAt: existing.finishedAt || 0,
            lastUsedAt: performance.now(),
            lastReason: existing.lastReason || '',
            decodeMs: existing.decodeMs || 0,
        };
        if (existing.kind && existing.kind !== kind) {
            stat.kind = 'shared';
        }
        galleryDevModeState.sourceStats.set(src, stat);
        if (galleryDevModeState.sourceStats.size > 256) {
            const oldest = Array.from(galleryDevModeState.sourceStats.keys()).find((key) => lightboxResources.cacheStatus(key) === null && key !== src);
            if (oldest) galleryDevModeState.sourceStats.delete(oldest);
        }
        return stat;
    }

        /**
     * Handles dev find source kind behavior for the gallery UI.
     *
     * @param {string} src Authorized source URL to locate or classify in the card cache.
     * @returns {string} `preview+full`, `preview`, `full`, or `unknown` source class.
     */
    function devFindSourceKind(src) {
        if (!src) {
            return '';
        }
        for (const card of cards) {
            if (!card) {
                continue;
            }
            if (lightboxPreviewSource(card) === src && card.dataset.fullSrc === src) {
                return 'preview+full';
            }
            if (lightboxPreviewSource(card) === src) {
                return 'preview';
            }
            if (card.dataset.fullSrc === src) {
                return 'full';
            }
        }
        return 'unknown';
    }

        /**
     * Handles dev find source index behavior for the gallery UI.
     *
     * @param {string} src Authorized source URL to locate or classify in the card cache.
     * @returns {number} Zero-based source index, or -1 when no card matches.
     */
    function devFindSourceIndex(src) {
        if (!src) {
            return -1;
        }
        return cards.findIndex((card) => card && (lightboxPreviewSource(card) === src || card.dataset.fullSrc === src));
    }

        /**
     * Handles dev mark source behavior for the gallery UI.
     *
     * @param {string} src Authorized source URL.
     * @param {string} status Latest lifecycle state.
     * @param {string} reason Bounded lifecycle reason.
     * @param {HTMLImageElement|null} imageNode Optional decoded image supplying actual dimensions.
     * @return {void} Updates optional diagnostic state.
     */
    function devMarkSource(src, status, reason, imageNode = null) {
        if (!galleryDevModeEnabled || !src) {
            return;
        }
        // index stores state or configuration for the gallery front-end flow.
        const index = devFindSourceIndex(src);
        // kind stores state or configuration for the gallery front-end flow.
        const kind = devFindSourceKind(src);
        // stat stores state or configuration for the gallery front-end flow.
        const stat = devRegisterSource(src, kind, index, status);
        if (!stat) {
            return;
        }
        if (reason.endsWith('-hit') && lightboxResources.cacheStatus(src) === 'cached') status = 'ready';
        stat.status = status;
        stat.lastReason = reason || '';
        stat.lastUsedAt = performance.now();
        if (status === 'loading' || status === 'preloading') {
            if (stat.finishedAt || !stat.startedAt) {
                stat.startedAt = performance.now();
                stat.finishedAt = 0;
            }
        }
        if ((status === 'ready' || status === 'error' || status === 'cancelled') && !stat.finishedAt) {
            stat.finishedAt = performance.now();
        }
        if (imageNode) {
            stat.naturalWidth = imageNode.naturalWidth || stat.naturalWidth || 0;
            stat.naturalHeight = imageNode.naturalHeight || stat.naturalHeight || 0;
        }
        galleryDevModeState.sourceStats.set(src, stat);
        const elapsed = stat.finishedAt && stat.startedAt ? `:${Math.round(stat.finishedAt - stat.startedAt)}ms` : '';
        devLog(`#${index + 1}:${kind}:${status}:${reason || 'state'}${elapsed}`);
    }

        /**
     * Handles dev log behavior for the gallery UI.
     *
     * @param {string} message Bounded non-secret diagnostic event.
     * @return {void} Updates optional diagnostic state.
     */
    function devLog(message) {
        if (!galleryDevModeEnabled) {
            return;
        }
        galleryDevModeState.eventLog.unshift(`${formatDevTime(performance.now() - galleryDevModeState.startedAt)} ${message}`);
        galleryDevModeState.eventLog = galleryDevModeState.eventLog.slice(0, 20);
    }

        /**
     * Handles dev decoded memory bytes behavior for the gallery UI.
     * @return {number} Estimated bytes of retained decoded pixels, excluding other browser allocations.
     */
    function devDecodedMemoryBytes() {
        // total stores state or configuration for the gallery front-end flow.
        let total = 0;
        galleryDevModeState.sourceStats.forEach((stat, src) => {
            if (lightboxResources.cacheStatus(src) !== 'cached') {
                return;
            }
            // width stores state or configuration for the gallery front-end flow.
            const width = stat.naturalWidth || 0;
            // height stores state or configuration for the gallery front-end flow.
            const height = stat.naturalHeight || 0;
            if (width > 0 && height > 0) {
                total += width * height * 4;
            }
        });
        return total;
    }

        /**
     * Resolve current retained/prepared source state without confusing historical success with cache ownership.
     * @param {string} src Protected source belonging to a nearby card.
     * @return {string} Canonical diagnostic status.
     */
    function devSourceState(src) {
        if (!src) return 'unknown';
        const cacheStatus = lightboxResources.cacheStatus(src);
        if (cacheStatus !== null) return cacheStatus;
        const stat = galleryDevModeState.sourceStats.get(src);
        if (!stat) return 'idle';
        if (stat.status === 'ready') return 'ready';
        return stat.status;
    }

    /**
     * Render a read-only snapshot of the actual viewer, keeping live media separate from navigation intent.
     * @return {void} Refreshes optional diagnostic presentation only.
     */
    function renderGalleryDevModeOverlay() {
        const dashboard = galleryDevModeState.dashboard;
        if (!galleryDevModeEnabled || !dashboard || dashboard.isPaused() || overlay.hidden) return;
        const liveId = String(image?.dataset.lightboxImageId || '');
        const navigationSnapshot = lightboxNavigation.snapshot();
        const resourceSnapshot = lightboxResources.snapshot();
        const liveIndex = liveId ? cards.findIndex((card) => String(card?.dataset.imageId || '') === liveId) : -1;
        const liveCard = cards[liveIndex] || null;
        const src = lightboxResources.sourceFor(image) || '';
        const candidates = lightboxQualityCandidatesForCard(liveCard);
        const liveCandidate = candidates.find((candidate) => urlsMatch(candidate.src, src));
        const pendingCandidate = candidates.find((candidate) => candidate.src === pendingLightboxQualitySource);
        const sourceStat = galleryDevModeState.sourceStats.get(liveCandidate?.src || src);
        const timing = sourceStat?.finishedAt && sourceStat.startedAt ? {loadMs: sourceStat.finishedAt - sourceStat.startedAt, decodeMs: sourceStat.decodeMs} : null;
        const stage = stageLink?.getBoundingClientRect();
        const metrics = measureLightboxZoomMetrics();
        const fittedWidth = (metrics.imageWidth || 0)
            / (lightboxContentEnabled && lightboxContentBounds
                ? lightboxContentBounds.right - lightboxContentBounds.left : 1);
        const fittedHeight = metrics.imageHeight || 0;
        const requiredWidth = lightboxZoomRequiredSourceWidth(fittedWidth, lightboxZoomState.scale, lightboxQualityDevicePixelRatio());
        const neighbors = [];
        for (let offset = -3; offset <= 3; offset += 1) {
            const index = (lightboxNavigation.index + offset + cards.length) % cards.length;
            const card = cards[index];
            // Do not duplicate a tiny gallery across the neighbor table.
            if (Math.abs(offset) > Math.floor(cards.length / 2) || (cards.length % 2 === 0 && offset === -cards.length / 2)) {
                neighbors.push(null);
                continue;
            }
            neighbors.push({offset, position: index + 1, preview: devSourceState(lightboxPreviewSource(card)), full: devSourceState(card?.dataset.fullSrc || '')});
        }
        const pending = [];
        if (pendingLightboxQualityTimer) pending.push('quality debounce');
        if (pendingLightboxQualitySource) pending.push('quality transfer / decode');
        if (transitionImage?.isConnected) pending.push('cross-fade');
        if (pendingLightboxNavigationTimer) pending.push('navigation indicator timer');
        if (lightboxPendingWindows.size) pending.push(`metadata ×${lightboxPendingWindows.size}`);
        const memory = performance.memory;
        const connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
        const network = connection ? [connection.effectiveType, Number.isFinite(connection.downlink) ? `${connection.downlink} Mbps` : '', Number.isFinite(connection.rtt) ? `${connection.rtt} ms RTT` : '', connection.saveData ? 'Save-Data' : ''].filter(Boolean).join(' · ') : '';
        dashboard.render({
            time: performance.now(), total: cards.length,
            media: {
                id: liveId, position: liveIndex + 1, galleryId: liveCard?.dataset.galleryId || '',
                name: liveCard?.dataset.title || image?.alt || '', src, timing,
                kind: liveCandidate?.kind || devFindSourceKind(src),
                loaded: Boolean(image?.complete && image.naturalWidth > 0),
                width: image?.naturalWidth || 0, height: image?.naturalHeight || 0,
                originalWidth: Number(liveCard?.dataset.imageWidth) || 0, originalHeight: Number(liveCard?.dataset.imageHeight) || 0,
            },
            quality: {
                src: pendingLightboxQualitySource, kind: pendingCandidate?.kind || devFindSourceKind(pendingLightboxQualitySource),
                token: activeLightboxQualityRequestToken,
                progress: pendingLightboxQualitySource ? qualityProgressBytes?.textContent || '' : '',
                failed: Array.from(failedLightboxQualitySources).some((key) => key.startsWith(`${liveId}:`)),
            },
            zoom: {scale: lightboxZoomState.scale, x: lightboxZoomState.translateX, y: lightboxZoomState.translateY,
                stageWidth: stage?.width || 0, stageHeight: stage?.height || 0, fittedWidth, fittedHeight,
                dpr: lightboxQualityDevicePixelRatio(), requiredWidth},
            preload: {...lightboxPreloads.snapshot(), limit: lightboxPreloadConcurrency(),
                previewRadius: lightboxActivePreviewPreloadRadius(), fullRadius: lightboxActiveFullPreloadRadius()},
            cache: {entries: resourceSnapshot.entries, limit: resourceSnapshot.limit, bytes: devDecodedMemoryBytes(),
                hits: galleryDevModeState.cacheHits, misses: galleryDevModeState.cacheMisses, evictions: galleryDevModeState.evictions},
            neighbors, loads: resourceSnapshot.activeDetachedImageLoads,
            trackedLoads: resourceSnapshot.activeTrackedLoads,
            fetchTransfers: resourceSnapshot.activeFetchTransfers,
            frame: galleryDevModeState.frameMs,
            mode: isLightboxFullscreen() ? 'fullscreen' : 'lightbox', visibility: document.visibilityState,
            heap: memory ? {used: memory.usedJSHeapSize, limit: memory.jsHeapSizeLimit} : null, network,
            navigation: {position: navigationSnapshot.index + 1, id: navigationSnapshot.imageId || '—',
                token: navigationSnapshot.generation, stage: navigationSnapshot.phase,
                failed: navigationSnapshot.phase === 'failed'},
            pending, slideshow: lightboxSlideshowActive, slideDuration: lightboxSlideshowVisibleDuration,
            errors: galleryDevModeState.decodeErrors, events: galleryDevModeState.eventLog,
        });
    }

/**
     * Handles format dev time behavior for the gallery UI.
     *
     * @param {number} ms Elapsed duration in milliseconds.
     * @returns {string} Duration rounded to one decimal second.
     */
    function formatDevTime(ms) {
        return `${(ms / 1000).toFixed(1)}s`;
    }

        /**
     * Handles shorten dev url behavior for the gallery UI.
     *
     * @param {string} src Authorized media URL.
     * @return {string} Bounded filename label without URL query, credentials or inline payload.
     */
    function shortenDevUrl(src) {
        if (!src) {
            return 'none';
        }
        try {
            // url stores state or configuration for the gallery front-end flow.
            const url = new URL(src, window.location.href);
            // last stores state or configuration for the gallery front-end flow.
            if (!['http:', 'https:'].includes(url.protocol)) return 'inline-media';
            const last = url.pathname.split('/').filter(Boolean).pop() || url.pathname;
            return decodeURIComponent(last).slice(0, 46);
        } catch {
            return 'unavailable';
        }
    }

    /**
     * Return a bounded non-secret source label for benchmark image lifecycle events.
     *
     * @param {string} src Image source URL.
     * @return {string} Bounded path-only diagnostic label.
     */
    function benchmarkSourceLabel(src) {
        if (!src) {
            return 'none';
        }
        try {
            const url = new URL(src, window.location.href);
            return decodeURIComponent(url.pathname).slice(-220);
        } catch {
            return String(src).split('?')[0].slice(-220);
        }
    }

    /**
     * Load one active-photo quality source through the resource owner's tracked transfer.
     *
     * @param {string} src Authorized image source URL.
     * @param {LightboxDecodedLoadOptions} options Quality cancellation, priority, and byte-progress controls.
     * @return {Promise<HTMLImageElement>} Fully decoded image node.
     */
    function loadTrackedDecodedLightboxImage(src, options = {}) {
        return lightboxResources.loadDecoded(src, {
            ...options,
            priority: options.priority || 'high',
        });
    }

    /**
     * Warm one authorized nearby image through the resource owner's shared cache.
     *
     * @param {string} src Authorized image source URL.
     * @param {LightboxPreloadOptions} options Queue-owned cancellation, priority, and diagnostic reason.
     * @return {Promise<HTMLImageElement|null>} Reusable decoded image or null when preview loading fails.
     */
    function preloadDecodedLightboxImage(src, options = {}) {
        if (!src || !lightboxResources) {
            return Promise.resolve(null);
        }
        const cached = lightboxResources.cacheStatus(src) !== null;
        if (cached) {
            galleryDevModeState.cacheHits += galleryDevModeEnabled ? 1 : 0;
            devMarkSource(src, 'preloading', 'preload-hit');
        } else {
            galleryDevModeState.cacheMisses += galleryDevModeEnabled ? 1 : 0;
            galleryDevModeState.preloadStarted += galleryDevModeEnabled ? 1 : 0;
            devMarkSource(src, 'preloading', 'preload-miss');
        }
        return lightboxResources.preload(src, {
            allowHttpWarm: options.kind === 'full' && (isManualLightboxFullscreen() || lightboxHdrOutput.matches)
                && !lightboxSlideshowActive && !lightboxPresentationIntro,
            onProgress: options.kind === 'full' && isManualLightboxFullscreen()
                ? () => syncLightboxAdjacentProgress()
                : undefined,
            priority: options.priority || 'low',
            signal: options.signal || null,
            reason: options.reason || 'preload',
            kind: options.kind,
            width: options.width,
            height: options.height,
        });
    }

    /**
     * Load one authorized source through the shared decoded cache.
     *
     * @param {string} src Authorized source URL selected by the active card.
     * @param {{signal?:AbortSignal|null,priority?:string,onProgress?:function(number,number):void,kind?:'full'|'preview',width?:number,height?:number,telemetryIndex?:number,telemetryToken?:number}} options Consumer ownership, estimates and optional navigation telemetry.
     * @return {Promise<HTMLImageElement>} Decoded image or a rejected foreground load.
     */
    function loadDecodedLightboxImage(src, options = {}) {
        if (!src) {
            return Promise.reject(new Error(i18n('lightbox.missing_image_source', 'Missing lightbox image source.')));
        }
        if (!lightboxResources) {
            return Promise.reject(new Error(i18n('lightbox.image_load_failed', 'Lightbox image load failed.')));
        }
        const telemetryOwned = Number.isInteger(options.telemetryIndex) && Number.isInteger(options.telemetryToken);
        const startedAt = performance.now();
        return lightboxResources.loadDecoded(src, {
            priority: options.priority || 'high',
            signal: options.signal || null,
            kind: options.kind,
            width: options.width,
            height: options.height,
            onProgress: options.onProgress,
            onCacheResult: (result) => {
                if (result === 'hit') {
                    galleryDevModeState.cacheHits += galleryDevModeEnabled ? 1 : 0;
                } else {
                    galleryDevModeState.cacheMisses += galleryDevModeEnabled ? 1 : 0;
                }
                if (telemetryOwned && isCurrentLightboxImageRequest(options.telemetryIndex, options.telemetryToken)) {
                    telemetryLightboxCacheEvent(`cache.lightbox.${result}`, options.telemetryIndex, src);
                }
            },
        }).then((loadedImage) => {
            devMarkSource(src, 'ready', 'decoded', loadedImage);
            if (telemetryOwned && isCurrentLightboxImageRequest(options.telemetryIndex, options.telemetryToken)) {
                const cacheResult = lightboxResources.cacheResultFor(loadedImage);
                telemetryVisibleImageDecoded(
                    options.telemetryIndex,
                    options.telemetryToken,
                    src,
                    loadedImage,
                    Math.max(0, performance.now() - startedAt),
                    cacheResult
                );
            }
            return loadedImage;
        });
    }

    /**
     * Prepare the same exact authorized source for navigation and slideshow lookahead.
     *
     * The selected primary owns the transition. A manual step can recover from
     * a terminal source failure with the other authorized representation.
     *
     * @param {HTMLElement} card Authorized metadata for the target photo.
     * @param {boolean} preferFull Whether this mode aims to display the original.
     * @param {LightboxPreparationOptions} options Cancellation and optional active-navigation telemetry identity.
     * @param {LightboxPreparedPhoto|null} preparedPhoto Previously prepared candidate from automatic lookahead.
     * @returns {Promise<LightboxPreparedPhoto|null>} Guardable decoded target or null when no source exists.
     */
    function prepareLightboxTarget(card, preferFull, options, preparedPhoto = null) {
        const preview = lightboxPreviewSource(card);
        const {primary, fallback} = selectLightboxSources({
            previewSrc: preview, fullSrc: card.dataset.fullSrc, preferFull,
        });
        if (primary && !options.signal?.aborted && preparedPhoto?.src === primary
            && lightboxResources.sourceFor(preparedPhoto.image) === primary) {
            return Promise.resolve(preparedPhoto);
        }
        preparedPhoto?.release();
        if (!primary || options.signal?.aborted) return Promise.resolve(null);
        return prepareLightboxSource(card, primary, options).catch((error) => {
            if (options.signal?.aborted || error?.name === 'AbortError') throw error;
            const recoverySource = options.recoverWithPreview && !lightboxSlideshowActive && preview !== primary
                ? preview : fallback;
            if (recoverySource) {
                return prepareLightboxSource(card, recoverySource, {...options, onProgress: undefined});
            }
            throw error;
        });
    }

    /**
     * Verify that the canonical live node already owns decoded pixels for a URL.
     * @param {string} src Exact source URL supplied by the current card.
     * @returns {boolean} True for an installed source that is ready to reuse.
     */
    function lightboxHasReadySource(src) {
        return image.complete && image.naturalWidth > 0 && lightboxResources.sourceFor(image) === src
            && pendingLightboxQualitySource !== src;
    }

    /**
     * Check whether the live stage or shared cache owns decoded pixels for a URL.
     * @param {string} src Exact source URL supplied by the target card.
     * @returns {boolean} True for an installed source or a reusable decoded cache entry.
     */
    function isLightboxSourceDecoded(src) {
        return lightboxHasReadySource(src) || lightboxResources.cacheStatus(src) === 'cached';
    }

    /**
     * Acquire one authorized representation with a lease through presentation handoff.
     * @param {HTMLElement} card Authorized metadata supplying source identity and dimensions.
     * @param {string} src Exact source on the authorized card.
     * @param {LightboxPreparationOptions} options Cancellation and optional navigation telemetry.
     * @returns {Promise<LightboxPreparedPhoto>} Decoded source or a rejected load.
     */
    async function prepareLightboxSource(card, src, options) {
        if (options.signal?.aborted) {
            throw new DOMException('Lightbox source preparation cancelled.', 'AbortError');
        }
        const fullSource = src === card.dataset.fullSrc;
        if (lightboxHasReadySource(src)) {
            return {image, src, fullSource, release: () => {}};
        }
        const candidate = lightboxQualityCandidatesForCard(card).find((item) => item.src === src);
        const release = lightboxResources.retainForPresentation(src, options.signal);
        try {
            const decodedImage = await loadDecodedLightboxImage(src, {
                ...options, kind: fullSource ? 'full' : 'preview',
                width: candidate?.width, height: candidate?.height,
            });
            return {image: decodedImage, src, fullSource, release};
        } catch (error) {
            release();
            throw error;
        }
    }

    /**
     * Present a prepared photo and release the preparation lease after handoff or cancellation.
     * @param {number} index Zero-based requested card index.
     * @param {number} token Current navigation generation.
     * @param {LightboxPreparedPhoto} prepared Target and its detachable cache lease.
     * @param {string} altText Accessible target text.
     * @param {LightboxPresentationOptions} options Transition and guarded metadata commit.
     * @returns {Promise<boolean>} True when the current photo is displayed.
     */
    async function presentLightboxPreparedTarget(index, token, prepared, altText, options) {
        try {
            if (!isCurrentLightboxImageRequest(index, token)) return false;
            const authorized = cards[index]?.dataset;
            // Play can start while a failed manual original's fallback decodes.
            if (lightboxSlideshowActive && authorized?.fullSrc && !prepared.fullSource) return false;
            if (options.originalHandoff && isLightboxSourceDecoded(authorized?.fullSrc || '')) return false;
            if (prepared.src !== (prepared.fullSource ? authorized?.fullSrc : authorized?.previewSrc)) {
                return false;
            }
            return await showLightboxImageSource(
                index, token, prepared.src, altText, prepared.image, {...options, fullSource: prepared.fullSource},
            );
        } finally {
            prepared.release();
        }
    }

    /**
     * Present a ready preview while the same navigation prepares its original.
     * Manual fullscreen can adopt that original in a provisional cover.
     * @param {number} index Zero-based requested card index.
     * @param {number} token Current navigation generation.
     * @param {string} previewSrc Exact decoded preview URL selected for the target.
     * @param {string} fullSrc Exact authorized original URL selected for the target.
     * @param {string} altText Accessible target text.
     * @param {LightboxPreparationOptions} preparation Original ownership and progress options.
     * @param {LightboxPresentationOptions} presentation Transition and metadata options.
     * @returns {Promise<boolean>} True when a representation of the current target was displayed.
     */
    async function presentLightboxPreviewAndOriginal(index, token, previewSrc, fullSrc, altText, preparation, presentation) {
        const previewSource = prepareLightboxSource(presentation.card, previewSrc, {...preparation, onProgress: undefined});
        const original = prepareLightboxSource(presentation.card, fullSrc, preparation);
        const originalHandoff = isManualLightboxFullscreen()
            ? {ready: original.catch(() => null), adopted: null}
            : null;
        const previewPresentation = originalHandoff ? {...presentation, originalHandoff} : presentation;
        const preview = previewSource
            .then(prepared => presentLightboxPreparedTarget(index, token, prepared, altText, previewPresentation))
            .then((displayed) => {
                if (displayed && isCurrentLightboxImageRequest(index, token)) reportDisplayedLightboxPhotoOpened();
                return displayed;
            });
        const [previewResult, originalResult] = await Promise.allSettled([preview, original]);
        const previewDisplayed = previewResult.status === 'fulfilled' && previewResult.value;
        if (originalResult.status === 'rejected') {
            if (!previewDisplayed || lightboxSlideshowActive) throw originalResult.reason;
            if (isCurrentLightboxImageRequest(index, token)) {
                const reason = lightboxNavigationExceptionReason('full-source', originalResult.reason);
                recordLightboxBenchmarkEvent('quality_failed', {index, reason});
            }
            return true;
        }
        if (previewDisplayed && originalHandoff?.adopted?.photo === originalResult.value) {
            originalResult.value.release();
            return true;
        }
        const displayed = await presentLightboxPreparedTarget(
            index, token, originalResult.value, altText,
            previewDisplayed ? {
                ...presentation,
                // Explicit zoom uses the existing in-place quality handoff geometry.
                immediate: lightboxZoomState.scale > LIGHTBOX_ZOOM_MIN_SCALE,
                onCommit: undefined,
            } : presentation,
        );
        return displayed || previewDisplayed;
    }

    /**
     * Publish actual visible and transition surfaces to the resource owner.
     * @returns {void} Updates the compositor reserve for current DOM layers.
     */
    function updateLightboxResourcePresentation() {
        if (controller.signal.aborted) return;
        const sources = [{node: image, full: image.dataset.lightboxFullSource === '1'}];
        if (transitionImage && transitionImage !== image) {
            sources.push({node: transitionImage, full: transitionImage.dataset.lightboxFullSource === '1'});
        }
        lightboxResources.setPresentationSources(sources.flatMap(({node, full}) => {
            const src = lightboxResources.sourceFor(node);
            return src ? [{
                src, kind: full ? 'full' : 'preview', width: node.naturalWidth, height: node.naturalHeight,
            }] : [];
        }));
    }

    /**
     * Check whether a prepared native layer can enter or replace part of the current blend.
     * @param {HTMLImageElement} node Exact prepared image.
     * @param {boolean} full Whether the image is the Full/HDR representation.
     * @param {HTMLImageElement|null} [replacing=null] Existing layer removed in the same task.
     * @param {boolean} [alone=false] Whether only this image remains after the swap.
     * @returns {boolean} Whether the resulting composition fits the absolute resource ceiling.
     */
    function canComposeLightboxImage(node, full, replacing = null, alone = false) {
        const target = {
            src: lightboxResources.sourceFor(node), kind: full ? 'full' : 'preview',
            width: node.naturalWidth, height: node.naturalHeight,
        };
        return alone ? lightboxResources.canPresentAlone(target)
            : lightboxResources.canCompose(target, lightboxResources.sourceFor(replacing));
    }
    /**
     * Bound nearby-preview concurrency by touch and connection policy.
     * @return {number} One slot for constrained clients, otherwise two slots.
     */
    function lightboxPreloadConcurrency() {
        if (shouldLimitLightboxPreloading()) {
            return 1;
        }
        const connection = currentLightboxConnection();
        if (isMobileTouchDevice || connection?.effectiveType === '3g') {
            return 1;
        }
        return 2;
    }

        /**
     * Cancel queued nearby-image preload work that has not started yet.
         * @param {{abortActive?: boolean}} options Queue reset behavior; active requests are aborted by default.
         * @returns {void} Clears queued preload sources and applies the supplied queue reset policy.
     */
    function resetLightboxPreloadQueue(options = {}) {
        preloadedSources.clear();
        lightboxPreloads.reset(options);
        lightboxResources?.prioritizeManualOriginal('');
        lightboxResources?.setWorkload([]);
        lightboxResources?.setPreloadWindow([]);
        syncLightboxAdjacentProgress();
    }

    /**
     * Apply hidden-page retention policy while leaving queue cancellation with its owner.
     * @return {void} Rebases or releases nearby work and the automatic lookahead for this tab.
     */
    function handleLightboxVisibilityChange() {
        const hidden = document.hidden;
        lightboxResources?.setHidden(hidden, !overlay.hidden);
        if (hidden) {
            resetLightboxPreloadQueue();
            clearLightboxSlideshowTimer();
            return;
        }
        if (!overlay.hidden && lightboxNavigation.phase === 'displayed') {
            lightboxStableSince = performance.now();
            if (!lightboxPresentationIntro) reportDisplayedLightboxPhotoOpened();
            preloadAdjacentImages(lightboxNavigation.index);
            scheduleLightboxSlideshowNext();
        }
    }
    /**
     * Carry the current native composition across a manual navigation intent.
     * @returns {boolean} Whether a partially visible underlay still occupies the two presentation slots.
     */
    function freezeLightboxUnderlay() {
        if (!isManualLightboxFullscreen() || lightboxSlideshowActive || document.hidden
            || currentLightboxTransitionDuration(false) <= 0
            || window.matchMedia('(prefers-reduced-motion: reduce)').matches
            || !transitionImage?.isConnected || !stageLink.classList.contains('is-underlay-outgoing')) {
            return false;
        }
        const opacity = Number(getComputedStyle(stageLink).opacity);
        if (opacity >= 1) return false;
        stageLink.style.transition = 'none';
        stageLink.style.opacity = String(opacity);
        frozenLightboxStageOpacity = opacity;
        return true;
    }

    /**
     * Remove a fade cover and restore the live surface only for its current owner.
     * @param {HTMLImageElement|null} node Specific cover, or null for the active transition.
     * @returns {void} Releases owned fade styles without disturbing a newer transition.
     */
    function removeTransitionImage(node = null) {
        // imageToRemove stores state or configuration for the gallery front-end flow.
        const imageToRemove = node || transitionImage;
        if (imageToRemove && imageToRemove !== image) imageToRemove.remove();
        if (!node || transitionImage === node) {
            lightboxTransitionController?.abort();
            lightboxTransitionController = null;
            transitionImage = null;
            lightboxTransitionCard = null;
            lightboxTransitionTargetsStage = false;
            lightboxTransitionRetargeted = false;
            frozenLightboxStageOpacity = null;
            overlay.classList.remove('is-fullscreen-original-fade');
            if (stageLink?.classList.contains('is-underlay-outgoing')) {
                stageLink.closest('figure')?.classList.remove('is-underlay-transition');
                stageLink.classList.remove('is-underlay-outgoing');
                stageLink.style.removeProperty('transition');
                stageLink.style.removeProperty('opacity');
            }
            if (zoomSurface instanceof HTMLElement) {
                zoomSurface.style.removeProperty('transition');
                zoomSurface.style.removeProperty('opacity');
            }
            if (imageToRemove) updateLightboxResourcePresentation();
        }
    }

    /**
     * Fit the normal stage to the active card's visible content dimensions.
     * @param {HTMLElement|null} card Authorized source card, or null before metadata.
     * @returns {void} Updates the existing stage sizing variables.
     */
    function updateNormalLightboxStageSize(card) {
        if (!card) {
            return;
        }
        if (!overlay.hidden && lightboxResources.sourceFor(image)
            && image.dataset.lightboxImageId !== String(card.dataset.imageId || '')) {
            return;
        }
        // naturalWidth stores state or configuration for the gallery front-end flow.
        const naturalWidth = Number.parseInt(card.dataset.imageWidth || '0', 10);
        // naturalHeight stores state or configuration for the gallery front-end flow.
        const naturalHeight = Number.parseInt(card.dataset.imageHeight || '0', 10);
        const bounds = lightboxContentEnabled ? lightboxContentBounds : null;
        updateNormalLightboxStageSizeFromDimensions(
            naturalWidth * (bounds ? bounds.right - bounds.left : 1),
            naturalHeight * (bounds ? bounds.bottom - bounds.top : 1),
        );
    }

        /**
     * Resize the normal lightbox stage from trusted intrinsic dimensions.
     *
     * Database dimensions can be wrong for EXIF-oriented JPEGs until the
     * browser decodes the actual display image. This shared helper lets the
     * normal card metadata path and the decoded-image correction path use the
     * same viewport fitting math.
     *
     * @param {number} naturalWidth Intrinsic browser display width.
     * @param {number} naturalHeight Intrinsic browser display height.
     * @returns {void} Fits the stage inside the current viewport and HUD reserve.
     */
    function updateNormalLightboxStageSizeFromDimensions(naturalWidth, naturalHeight) {
        if (!stageLink || overlay.classList.contains('is-fullscreen') || overlay.classList.contains('is-mobile-fullscreen')) {
            return;
        }
        if (!naturalWidth || !naturalHeight) {
            stageLink.style.removeProperty('--lightbox-stage-width');
            stageLink.style.removeProperty('--lightbox-stage-height');
            return;
        }
        // rootFontSize stores state or configuration for the gallery front-end flow.
        const rootFontSize = Number.parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16;
        // availableWidth stores state or configuration for the gallery front-end flow.
        const inlineReserve = Number.parseFloat(getComputedStyle(overlay)
            .getPropertyValue('--lightbox-inline-reserve')) || 0;
        // One CSS pixel is the structural nonzero bound for degenerate viewports.
        const availableWidth = Math.max(1,
            window.innerWidth - (inlineReserve * rootFontSize));
        // measuredMetaHeight stores state or configuration for the gallery front-end flow.
        const measuredMetaHeight = lightboxMeta && !overlay.hidden ? lightboxMeta.getBoundingClientRect().height : 0;
        // verticalReserve stores state or configuration for the gallery front-end flow.
        const verticalReserve = Math.max(5 * rootFontSize, measuredMetaHeight + (3 * rootFontSize));
        // availableHeight stores state or configuration for the gallery front-end flow.
        const availableHeight = Math.max(180, Math.min(window.innerHeight * 0.70, window.innerHeight - verticalReserve));
        // imageRatio stores state or configuration for the gallery front-end flow.
        const imageRatio = naturalWidth / naturalHeight;
        // stageWidth stores state or configuration for the gallery front-end flow.
        let stageWidth = availableWidth;
        // stageHeight stores state or configuration for the gallery front-end flow.
        let stageHeight = stageWidth / imageRatio;
        if (stageHeight > availableHeight) {
            stageHeight = availableHeight;
            stageWidth = stageHeight * imageRatio;
        }
        stageLink.style.setProperty('--lightbox-stage-width', `${Math.round(stageWidth)}px`);
        stageLink.style.setProperty('--lightbox-stage-height', `${Math.round(stageHeight)}px`);
    }

        /**
     * Correct the normal stage size after the browser has decoded an image.
     *
     * This prevents a temporary white letterbox caused by stale scan dimensions
     * or EXIF orientation differences between PHP metadata and browser display.
     *
     * @param {HTMLImageElement|null} loadedImage Decoded image used by the lightbox.
     * @param {boolean} scheduleReclamp Whether to queue post-layout zoom fitting.
     * @returns {void} Fits the visible content and optionally schedules zoom fitting.
     */
    function updateNormalLightboxStageSizeFromLoadedImage(loadedImage, scheduleReclamp = true) {
        if (!(loadedImage instanceof HTMLImageElement)) {
            return;
        }
        const bounds = lightboxContentEnabled ? lightboxContentBounds : null;
        updateNormalLightboxStageSizeFromDimensions(
            loadedImage.naturalWidth * (bounds ? bounds.right - bounds.left : 1),
            loadedImage.naturalHeight * (bounds ? bounds.bottom - bounds.top : 1),
        );
        if (scheduleReclamp) {
            scheduleLightboxZoomReclamp();
        }
    }

    /**
     * Synchronize the session content-fit toggle in both existing zoom toolbars.
     * @returns {void} Updates accessible names and the pressed state.
     */
    function syncLightboxContentControls() {
        const label = lightboxContentEnabled
            ? i18n('lightbox.original_frame', 'Show original frame')
            : i18n('lightbox.fit_content', 'Fit by content');
        lightboxContentButtons.forEach((button) => {
            button.title = label;
            button.setAttribute('aria-label', label);
            button.setAttribute('aria-pressed', String(lightboxContentEnabled));
        });
        overlay.dataset.lightboxContentFit = lightboxContentEnabled
            && lightboxContentBounds ? 'cropped' : 'original';
    }

    /**
     * Sample only the active decoded source once per photo/version in this viewer.
     *
     * This synchronous bounded step runs inside the navigation owner's guarded
     * presentation task, before geometry/transition pixels commit. It creates
     * no asynchronous work that can outlive navigation and requests no images.
     * Canvas refusal or missing capabilities permanently retain the full frame
     * for this cached version; browser capability support has no retirement date.
     *
     * @param {HTMLImageElement} loadedImage Already authorized and decoded target.
     * @param {HTMLElement|null} card Exact target metadata that owns its crop cache key.
     * @returns {{left:number,top:number,right:number,bottom:number}|null} Cached normalized bounds, or the original-frame fallback; visible state is unchanged.
     */
    function selectLightboxContentBounds(loadedImage, card) {
        const key = JSON.stringify([LIGHTBOX_CONTENT_POLICY.version,
            card?.dataset.imageId, card?.dataset.fullSrc,
            lightboxPreviewSource(card), card?.dataset.imageWidth,
            card?.dataset.imageHeight]);
        if (!lightboxContentCache.has(key)) {
            let bounds = null;
            let canvas = null;
            const started = performance.now();
            try {
                canvas = document.createElement('canvas');
                const scale = Math.min(1, LIGHTBOX_CONTENT_POLICY.sampleEdge
                    / Math.max(loadedImage.naturalWidth, loadedImage.naturalHeight));
                canvas.width = Math.max(1, Math.round(loadedImage.naturalWidth * scale));
                canvas.height = Math.max(1, Math.round(loadedImage.naturalHeight * scale));
                const context = canvas.getContext('2d', {willReadFrequently: true});
                if (context) {
                    context.drawImage(loadedImage, 0, 0, canvas.width, canvas.height);
                    bounds = detectLightboxContentBounds(context.getImageData(
                        0, 0, canvas.width, canvas.height));
                }
            } catch {
                // Canvas/CORS/privacy refusal must never change access or block viewing.
            } finally {
                // Release sampled pixels even when the browser refuses readback.
                if (canvas) {
                    canvas.width = 0;
                    canvas.height = 0;
                }
            }
            overlay.dataset.lightboxContentAnalysisMs = String(performance.now() - started);
            lightboxContentCache.set(key, {bounds,
                aspect: loadedImage.naturalWidth / loadedImage.naturalHeight});
            if (lightboxContentCache.size > LIGHTBOX_CONTENT_POLICY.cacheEntries) {
                lightboxContentCache.delete(lightboxContentCache.keys().next().value);
            }
        }
        const cached = lightboxContentCache.get(key);
        const aspect = loadedImage.naturalWidth / loadedImage.naturalHeight;
        // Derivatives with different framing cannot safely share normalized bounds.
        return Math.abs(aspect / cached.aspect - 1)
            <= LIGHTBOX_CONTENT_POLICY.aspectTolerance ? cached.bounds : null;
    }

    /**
     * Resolve the final 100% presentation geometry for an already-decoded target image.
     *
     * Temporarily measure the target's normal-stage fit, then restore its current
     * size before the browser can paint. The outgoing photograph keeps its crop,
     * stage and pan until the decoded replacement is installed in one task.
     * Fullscreen/mobile stages retain their viewport-sized geometry.
     *
     * @param {HTMLImageElement} loadedImage Decoded image that is about to be displayed.
     * @param {HTMLElement|null} card Exact source card for the target crop.
     * @return {LightboxPreparedGeometry|null} Final target geometry, or null for an undecoded source.
     */
    function prepareDecodedLightboxGeometry(loadedImage, card) {
        if (!(loadedImage instanceof HTMLImageElement)
            || !(stageLink instanceof HTMLElement)
            || !loadedImage.naturalWidth || !loadedImage.naturalHeight) {
            return null;
        }
        const contentBounds = selectLightboxContentBounds(loadedImage, card);
        const bounds = lightboxContentEnabled ? contentBounds : null;
        const previousSize = [
            ['--lightbox-stage-width', stageLink.style.getPropertyValue('--lightbox-stage-width')],
            ['--lightbox-stage-height', stageLink.style.getPropertyValue('--lightbox-stage-height')],
        ];
        try {
            updateNormalLightboxStageSizeFromDimensions(
                loadedImage.naturalWidth * (bounds ? bounds.right - bounds.left : 1),
                loadedImage.naturalHeight * (bounds ? bounds.bottom - bounds.top : 1),
            );
            const targetRect = stageLink.getBoundingClientRect();
            return {
                ...measureLightboxZoomMetricsForDimensions(
                    loadedImage.naturalWidth, loadedImage.naturalHeight, bounds),
                stageLeft: targetRect.left,
                stageTop: targetRect.top,
                stageWidth: stageLink.style.getPropertyValue('--lightbox-stage-width'),
                stageHeight: stageLink.style.getPropertyValue('--lightbox-stage-height'),
                contentBounds,
            };
        } finally {
            previousSize.forEach(([name, value]) => {
                if (value) stageLink.style.setProperty(name, value);
                else stageLink.style.removeProperty(name);
            });
        }
    }

    /**
     * Commit prepared stage and crop state in the same task as the live image.
     * @param {LightboxPreparedGeometry} metrics Guarded decoded target geometry.
     * @returns {void} Updates presentation state without starting media requests.
     */
    function activateDecodedLightboxGeometry(metrics) {
        lightboxContentBounds = metrics.contentBounds;
        [['--lightbox-stage-width', metrics.stageWidth],
            ['--lightbox-stage-height', metrics.stageHeight]]
            .forEach(([name, value]) => {
                if (value) stageLink.style.setProperty(name, value);
                else stageLink.style.removeProperty(name);
            });
        syncLightboxContentControls();
    }

        /**
     * Handles apply lightbox image source behavior for the gallery UI.
     *
     * @param {string} src Authorized source URL.
     * @param {string} altText Accessible photo description.
     * @param {string} imageId Stable active-photo identifier.
     * @return {void} Updates the live image source and optional diagnostics.
     */
    function applyLightboxImageSource(src, altText, imageId) {
        image.dataset.lightboxImageId = imageId;
        delete image.dataset.lightboxExplicitZoomQuality;
        if (!src) {
            image.alt = altText;
            return;
        }
        activeLightboxQualitySource = src;
        galleryDevModeState.currentSource = src;
        if (galleryDevModeEnabled) galleryDevModeState.currentSourceKind = devFindSourceKind(src);
        devMarkSource(src, 'ready', 'display');
        if (lightboxResources.sourceFor(image) === src) {
            image.alt = altText;
            return;
        }
        lightboxResources.forget(lightboxResources.sourceFor(image), image);
        image.src = src;
        image.alt = altText;
    }

    /**
     * Install an already-decoded quality image inside the stable zoom surface.
     *
     * Passive 100% quality promotion may still decode off-DOM before installation.
     * The replacement inherits the current image layout, then the shared zoom model
     * reapplies real enlarged CSS dimensions and translation-only pan when zoomed.
     * This avoids compositor scale magnification of a preview raster.
     *
     * Loader callbacks are cleared before installation so later navigation on the
     * same node cannot re-enter an earlier decode promise. Completion is reported
     * after the next animation frame confirms that the decoded child still owns
     * the active lightbox image.
     *
     * @param {HTMLImageElement} loadedImage Detached decoded full-quality image.
     * @param {string} src Authorized source URL represented by the decoded node.
     * @param {string} altText Accessible image alternative text.
     * @param {string} imageId Stable active-photo identifier.
     * @param {HTMLElement} card Committed photo metadata for the exact source and crop.
     * @param {AbortSignal} signal Lifetime of the quality installation.
     * @return {Promise<boolean>} True when the decoded child remains installed after the paint boundary.
     */
    function installDecodedLightboxQualityImage(loadedImage, src, altText, imageId, card, signal) {
        if (
            signal.aborted
            || !(loadedImage instanceof HTMLImageElement)
            || !(image instanceof HTMLImageElement)
            || !(zoomSurface instanceof HTMLElement)
            || !src || !loadedImage.complete || lightboxResources.sourceFor(loadedImage) !== src
        ) {
            return Promise.resolve(false);
        }
        const targetMetrics = prepareDecodedLightboxGeometry(loadedImage, card);
        if (!targetMetrics || !canComposeLightboxImage(loadedImage, src === card.dataset.fullSrc,
            image, transitionImage === null)) {
            return Promise.resolve(false);
        }
        const previousImage = image;
        loadedImage.onload = null;
        loadedImage.onerror = null;
        loadedImage.removeAttribute('loading');
        loadedImage.removeAttribute('fetchpriority');
        loadedImage.setAttribute('data-lightbox-img', '');
        loadedImage.dataset.lightboxImageId = imageId;
        loadedImage.className = previousImage.className;
        loadedImage.alt = altText;
        loadedImage.decoding = 'async';
        loadedImage.style.cssText = previousImage.style.cssText;

        // Discard any stale pan transform copied from the previous node. The shared
        // zoom renderer immediately reapplies enlarged dimensions and current pan.
        loadedImage.style.removeProperty('transform');
        loadedImage.style.removeProperty('will-change');
        activateDecodedLightboxGeometry(targetMetrics);
        previousImage.replaceWith(loadedImage);
        image = loadedImage;
        activeLightboxQualitySource = src;
        image.dataset.lightboxFullSource = src === card.dataset.fullSrc ? '1' : '0';
        galleryDevModeState.currentSource = src;
        if (galleryDevModeEnabled) galleryDevModeState.currentSourceKind = devFindSourceKind(src);
        devMarkSource(src, 'ready', 'quality-display');
        applyLightboxZoomState(false, targetMetrics);
        updateLightboxResourcePresentation();
        recordLightboxBenchmarkEvent('quality_commit', {index: displayedLightboxPhoto?.index ?? -1,
            full_source: image.dataset.lightboxFullSource === '1'});
        loadedImage.getBoundingClientRect();

        return waitForLightboxPresentation(signal).then((painted) => painted
            && image === loadedImage && loadedImage.isConnected
            && lightboxResources.sourceFor(loadedImage) === src && loadedImage.dataset.lightboxImageId === imageId);
    }

    /**
     * Wait for the staged layer's two paint opportunities or for the fade to end.
     *
     * Hidden documents may suspend animation frames. Release the wait on visibility
     * change or navigation cancellation so a superseded transition cannot strand work.
     *
     * @param {AbortSignal} signal Current navigation's cancellation signal.
     * @param {number|null} duration Fade time in milliseconds, or null to wait for frames.
     * @param {HTMLElement|null} fadingLayer Opacity transition owner, if waiting for a fade.
     * @returns {Promise<boolean>} True when the current request may continue.
     */
    function waitForLightboxPresentation(signal, duration = null, fadingLayer = null) {
        return new Promise((resolve) => {
            let frame = null;
            let timer = null;
            const finish = () => {
                if (frame !== null) window.cancelAnimationFrame(frame);
                if (timer !== null) window.clearTimeout(timer);
                signal.removeEventListener('abort', finish);
                document.removeEventListener('visibilitychange', finishWhenHidden);
                fadingLayer?.removeEventListener('transitionend', finishWhenFaded);
                resolve(!signal.aborted);
            };
            const finishWhenHidden = () => {
                if (document.hidden) finish();
            };
            const finishWhenFaded = (event) => {
                if (event.target === fadingLayer && event.propertyName === 'opacity') finish();
            };
            if (signal.aborted || document.hidden) {
                finish();
                return;
            }
            signal.addEventListener('abort', finish, {once: true});
            document.addEventListener('visibilitychange', finishWhenHidden);
            if (duration !== null) {
                fadingLayer?.addEventListener('transitionend', finishWhenFaded);
                timer = window.setTimeout(finish, duration + LIGHTBOX_TRANSITION_END_GRACE_MILLISECONDS);
            } else {
                frame = window.requestAnimationFrame(() => {
                    frame = window.requestAnimationFrame(finish);
                });
            }
        });
    }

    /**
     * Install the prepared target itself into the canonical zoom surface.
     *
     * Remove cover styles, apply committed geometry, and restore surface opacity
     * in the same task. The node and authorized source are stable through the
     * handoff. A same-photo mode upgrade keeps the zoom state chosen by the visitor.
     *
     * @param {number} index Zero-based image index.
     * @param {number} token Active lightbox navigation token.
     * @param {HTMLImageElement} loadedImage Exact decoded target node.
     * @param {string} src Authorized target source URL.
     * @param {string} altText Accessible image alternative text.
     * @param {LightboxPreparedGeometry} targetMetrics Prepared image geometry.
     * @param {LightboxPresentationOptions} options Presentation and optional metadata commit.
     * @returns {Promise<boolean>} True after the installed target survives the paint boundary.
     */
    function commitPreparedLightboxImage(index, token, loadedImage, src, altText, targetMetrics, options) {
        if (!isCurrentLightboxImageRequest(index, token)
            || (lightboxSlideshowActive && options.card.dataset.fullSrc && !options.fullSource)
            || !(image instanceof HTMLImageElement)
            || !(zoomSurface instanceof HTMLElement)
            || !loadedImage.complete
            || lightboxResources.sourceFor(loadedImage) !== src
            || !canComposeLightboxImage(loadedImage, options.fullSource, image,
                transitionImage === null || transitionImage === loadedImage)) {
            return Promise.resolve(false);
        }
        const signal = lightboxNavigation.signal;
        const previousImage = image;
        const imageId = String(options.card.dataset.imageId || index);
        const changesPhoto = previousImage.dataset.lightboxImageId !== imageId;
        const fromTransition = transitionImage === loadedImage;
        if (changesPhoto && (pendingLightboxQualityTimer || activeLightboxQualityAbortController)) {
            clearPendingLightboxQualityUpgrade();
        }
        if (previousImage !== loadedImage) {
            loadedImage.onload = null;
            loadedImage.onerror = null;
            loadedImage.removeAttribute('loading');
            loadedImage.removeAttribute('fetchpriority');
            loadedImage.removeAttribute('aria-hidden');
            loadedImage.style.cssText = '';
            loadedImage.className = previousImage.className;
            loadedImage.setAttribute('data-lightbox-img', '');
            previousImage.replaceWith(loadedImage);
            image = loadedImage;
        }
        image.dataset.lightboxFullSource = options.fullSource ? '1' : '0';
        if (changesPhoto) resetLightboxZoom(false, true);
        applyLightboxImageSource(src, altText, imageId);
        activateDecodedLightboxGeometry(targetMetrics);
        applyLightboxZoomState(false, targetMetrics);
        if (fromTransition) removeTransitionImage();
        updateLightboxResourcePresentation();
        options.onCommit?.();
        if (lightboxBenchmarkDiagnosticsEnabled) {
            recordLightboxBenchmarkEvent('presentation_commit', {
                index, full_source: options.fullSource, animated: fromTransition || options.animated === true,
                estimated_bytes: lightboxResources.snapshot().estimatedBytes,
            });
        }
        image.getBoundingClientRect();
        return waitForLightboxPresentation(signal).then((painted) => {
            const stillCurrent = painted && isCurrentLightboxImageRequest(index, token)
                && image === loadedImage && loadedImage.isConnected
                && lightboxResources.sourceFor(loadedImage) === src
                && loadedImage.dataset.lightboxImageId === imageId;
            if (stillCurrent) clearLightboxNavigationPending(token);
            return stillCurrent;
        });
    }

    /**
     * Position one full-source fade cover using the target's visible rectangle.
     * @param {HTMLImageElement} node Incoming decoded cover inside the overlay.
     * @param {LightboxPreparedGeometry} metrics Target geometry for the current viewport.
     * @returns {void} Applies proportional dimensions and presentation-only clipping.
     */
    function positionLightboxTransitionImage(node, metrics) {
        const bounds = lightboxContentEnabled ? metrics.contentBounds : null;
        const fullWidth = metrics.imageWidth
            / (bounds ? bounds.right - bounds.left : 1);
        const fullHeight = metrics.imageHeight
            / (bounds ? bounds.bottom - bounds.top : 1);
        // Keep the incoming cover independent of the outgoing stage and of
        // fullscreen/global image maxima. Its full-source box stays proportional.
        node.style.position = 'fixed';
        node.style.inset = 'auto';
        node.style.left = `${metrics.stageLeft
            + (metrics.viewportWidth - metrics.imageWidth) / 2
            - (bounds ? bounds.left * fullWidth : 0)}px`;
        node.style.top = `${metrics.stageTop
            + (metrics.viewportHeight - metrics.imageHeight) / 2
            - (bounds ? bounds.top * fullHeight : 0)}px`;
        node.style.width = `${fullWidth}px`;
        node.style.height = `${fullHeight}px`;
        node.style.maxWidth = 'none';
        node.style.maxHeight = 'none';
        node.style.objectFit = 'fill';
        node.style.removeProperty('clip-path');
        if (bounds) {
            // CSS inset order is top, right, bottom, left in the full image box.
            const inset = [bounds.top, 1 - bounds.right,
                1 - bounds.bottom, bounds.left]
                .map((fraction) => `${fraction * 100}%`).join(' ');
            node.style.clipPath = `inset(${inset})`;
        }
    }

    /**
     * Refit an in-flight cover after a viewport, fullscreen or map-pane change.
     * @returns {void} Updates the current target without exposing an uncropped frame.
     */
    function refreshLightboxTransitionGeometry() {
        const card = lightboxTransitionCard;
        if (!card || !(transitionImage instanceof HTMLImageElement) || !transitionImage.complete) return;
        const metrics = prepareDecodedLightboxGeometry(transitionImage, card);
        if (metrics) positionLightboxTransitionImage(transitionImage, metrics);
    }

    /**
     * Position a decoded image in the owned transition cover slot.
     * @param {HTMLImageElement} node Exact prepared image node.
     * @param {string} imageId Photo identity for the cover.
     * @param {boolean} fullSource Whether the node carries the original source.
     * @param {LightboxPreparedGeometry} metrics Prepared dimensions and clipping.
     * @param {number} duration Requested fade duration in milliseconds.
     * @param {boolean} underlay Whether the opaque cover sits below the live stage.
     * @returns {void} Installs presentation-only attributes on the detached node.
     */
    function prepareLightboxTransitionCover(node, imageId, fullSource, metrics, duration, underlay) {
        node.removeAttribute('loading');
        node.removeAttribute('fetchpriority');
        node.removeAttribute('data-lightbox-img');
        node.setAttribute('aria-hidden', 'true');
        node.dataset.lightboxImageId = imageId;
        node.dataset.lightboxFullSource = fullSource ? '1' : '0';
        node.alt = '';
        node.className = 'lightbox-transition-image';
        node.classList.toggle('is-underlay', underlay);
        node.style.cssText = '';
        positionLightboxTransitionImage(node, metrics);
        node.style.setProperty('--lightbox-transition-duration', `${duration}ms`);
    }

    /**
     * Give an interrupted fullscreen blend to the newest presentation owner.
     * @param {number} index Zero-based requested card index.
     * @param {number} token Active navigation generation.
     * @param {HTMLImageElement} loadedImage Exact decoded target node.
     * @param {string} src Authorized target source URL.
     * @param {string} altText Accessible target description.
     * @param {number} duration Effective fade duration in milliseconds.
     * @param {LightboxPresentationOptions} options Source and metadata commit ownership.
     * @returns {Promise<boolean>} True when the retargeted image survives the paint boundary.
     */
    async function retargetLightboxUnderlay(index, token, loadedImage, src, altText, duration, options) {
        let backing = transitionImage;
        const opacity = frozenLightboxStageOpacity;
        const originalHandoff = options.originalHandoff;
        const fullSrc = options.card.dataset.fullSrc || '';
        // Let the already decoded original claim a still-frozen blend directly.
        if (originalHandoff && isLightboxSourceDecoded(fullSrc)) return false;

        const signal = lightboxNavigation.signal;
        const transitionController = new AbortController();
        const cancel = () => transitionController.abort();
        lightboxTransitionController = transitionController;
        const transitionToken = ++activeLightboxTransitionToken;
        const ownsTransition = () => isCurrentLightboxImageRequest(index, token)
            && activeLightboxTransitionToken === transitionToken && transitionImage === backing;
        signal.addEventListener('abort', cancel, {once: true});
        frozenLightboxStageOpacity = null;
        lightboxTransitionRetargeted = true;
        const animateStage = (targetOpacity, milliseconds) => {
            // Resolve the sampled opacity before starting the new CSS transition.
            stageLink.getBoundingClientRect();
            stageLink.style.transition = milliseconds > 0 ? `opacity ${milliseconds}ms ease` : 'none';
            stageLink.style.opacity = String(targetOpacity);
            return milliseconds > 0
                ? waitForLightboxPresentation(transitionController.signal, milliseconds, stageLink)
                : Promise.resolve(!transitionController.signal.aborted);
        };

        try {
            if (loadedImage === backing) {
                lightboxTransitionTargetsStage = false;
                overlay.classList.toggle('is-fullscreen-original-fade',
                    options.fullSource && image.dataset.lightboxFullSource === '1');
                const remainingDuration = duration * opacity;
                recordLightboxBenchmarkEvent('transition_start', {
                    index, duration_ms: remainingDuration, opaque_incoming: true, retargeted: true,
                });
                const faded = animateStage(0, remainingDuration);
                if (originalHandoff) {
                    const prepared = await Promise.race([originalHandoff.ready, faded.then(() => null)]);
                    if (prepared && ownsTransition() && prepared.src === fullSrc) {
                        const geometry = prepareDecodedLightboxGeometry(prepared.image, options.card);
                        if (geometry && canComposeLightboxImage(prepared.image, true, backing)) {
                            prepareLightboxTransitionCover(prepared.image, backing.dataset.lightboxImageId,
                                true, geometry, duration, true);
                            prepared.image.classList.add('is-visible');
                            backing.replaceWith(prepared.image);
                            backing = prepared.image;
                            transitionImage = backing;
                            originalHandoff.adopted = {photo: prepared, startedAt: performance.now()};
                            overlay.classList.toggle('is-fullscreen-original-fade', image.dataset.lightboxFullSource === '1');
                            updateLightboxResourcePresentation();
                        }
                    }
                }
                if (!await faded || !ownsTransition()) return false;
                const adopted = originalHandoff?.adopted?.photo;
                const finalGeometry = prepareDecodedLightboxGeometry(backing, options.card);
                return Boolean(finalGeometry && await commitPreparedLightboxImage(
                    index, token, backing, adopted?.src || src, altText, finalGeometry,
                    adopted ? {...options, fullSource: true} : options,
                ));
            }

            // A third photo needs the upper slot. Fade its old contribution
            // almost away, then install the target over the unchanged backing.
            // Source preparation already started on the new navigation intent.
            if (loadedImage !== image && opacity > LIGHTBOX_RETARGET_SWAP_OPACITY) {
                const remaining = opacity - LIGHTBOX_RETARGET_SWAP_OPACITY;
                if (!await animateStage(LIGHTBOX_RETARGET_SWAP_OPACITY,
                    Math.min(duration, LIGHTBOX_RETARGET_CLEAR_MILLISECONDS) * remaining) || !ownsTransition()) return false;
            }
            if (!ownsTransition()) return false;
            const startOpacity = Number(getComputedStyle(stageLink).opacity);
            const stagedDuration = duration * (1 - startOpacity);
            const original = originalHandoff && isLightboxSourceDecoded(fullSrc)
                ? await originalHandoff.ready : null;
            if (!ownsTransition()) return false;
            const geometry = original && canComposeLightboxImage(original.image, true, image)
                ? prepareDecodedLightboxGeometry(original.image, options.card) : null;
            if (geometry) originalHandoff.adopted = {photo: original, startedAt: performance.now()};
            const topImage = geometry ? original.image : loadedImage;
            const stageGeometry = geometry || prepareDecodedLightboxGeometry(topImage, options.card);
            if (!stageGeometry) return false;
            if (topImage !== image && !canComposeLightboxImage(topImage, Boolean(geometry) || options.fullSource, image)) {
                if (!canComposeLightboxImage(topImage, Boolean(geometry) || options.fullSource, null, true)) return false;
                removeTransitionImage();
                return commitPreparedLightboxImage(index, token, topImage, geometry ? original.src : src,
                    altText, stageGeometry, {...options, fullSource: Boolean(geometry) || options.fullSource});
            }
            lightboxTransitionTargetsStage = true;
            const syncMeter = fullSource => overlay.classList.toggle(
                'is-fullscreen-original-fade', fullSource && backing.dataset.lightboxFullSource === '1',
            );
            syncMeter(Boolean(geometry) || options.fullSource);
            const installed = commitPreparedLightboxImage(index, token, topImage,
                geometry ? original.src : src, altText, stageGeometry,
                {...options, fullSource: Boolean(geometry) || options.fullSource, animated: true});
            recordLightboxBenchmarkEvent('transition_start', {
                index, duration_ms: stagedDuration, opaque_incoming: false, retargeted: true,
            });
            const faded = animateStage(1, stagedDuration);

            let adoptedPaint = null;
            if (originalHandoff && !geometry) {
                const prepared = await Promise.race([originalHandoff.ready, faded.then(() => null)]);
                if (prepared && ownsTransition() && prepared.src === fullSrc) {
                    const fullGeometry = prepareDecodedLightboxGeometry(prepared.image, options.card);
                    if (fullGeometry && canComposeLightboxImage(prepared.image, true, image)) {
                        originalHandoff.adopted = {photo: prepared, startedAt: performance.now()};
                        syncMeter(true);
                        adoptedPaint = commitPreparedLightboxImage(
                            index, token, prepared.image, prepared.src, altText, fullGeometry,
                            {...options, fullSource: true, animated: true, onCommit: undefined},
                        );
                    }
                }
            }
            return Boolean(await faded && await (adoptedPaint || installed) && ownsTransition());
        } finally {
            signal.removeEventListener('abort', cancel);
            if (ownsTransition()) removeTransitionImage(backing);
        }
    }

    /**
     * Blend an already-decoded target at its prepared frame using the actual target node.
     *
     * The fullscreen photo pane is opaque and covers its complete prepared
     * geometry. Keep the incoming photo fully opaque beneath that pane and fade
     * only the outgoing stage. A windowed original uses the same underlay on
     * an HDR-capable output. Windowed previews keep the existing additive blend.
     * Manual fullscreen keeps transfer meters out of an original-to-original
     * fade, matching the slideshow photo stage. A provisional preview can
     * hand its incoming layer to the decoded original during the same fade.
     * Cancellation clears only this generation's owned layers.
     *
     * @param {number} index Zero-based image index.
     * @param {number} token Active lightbox navigation token.
     * @param {HTMLImageElement} loadedImage Decoded target node.
     * @param {string} src Authorized target source URL.
     * @param {string} altText Accessible image alternative text.
     * @param {LightboxPreparedGeometry} targetMetrics Prepared crop and stage geometry.
     * @param {number} duration Effective fade duration in milliseconds.
     * @param {LightboxPresentationOptions} options Presentation and optional metadata commit.
     * @returns {Promise<boolean>} True when the owned target becomes the live image.
     */
    async function showPreparedLightboxTransitionImage(index, token, loadedImage, src, altText,
        targetMetrics, duration, options) {
        const figure = stageLink.closest('figure');
        const usesUnderlay = stageLink.parentElement === figure
            && (isLightboxFullscreen() || (!threeDCarouselEnabled && lightboxHdrOutput.matches
                && (options.fullSource || image.dataset.lightboxFullSource === '1')));
        const transitionHost = !usesUnderlay && threeDCarouselEnabled && !lightboxSlideshowActive
            ? overlay : figure;
        if (!(transitionHost instanceof HTMLElement)) {
            return commitPreparedLightboxImage(index, token, loadedImage, src, altText, targetMetrics, options);
        }
        const signal = lightboxNavigation.signal;
        const transitionController = new AbortController();
        const cancel = () => transitionController.abort();
        activeLightboxTransitionToken += 1;
        const transitionToken = activeLightboxTransitionToken;
        removeTransitionImage();
        let transitionNode = loadedImage;
        const coverImageId = String(options.card.dataset.imageId || index);
        prepareLightboxTransitionCover(transitionNode, coverImageId, options.fullSource, targetMetrics, duration, usesUnderlay);
        const fadingLayer = usesUnderlay ? stageLink : zoomSurface;
        const fadeFromFullscreenOriginal = isManualLightboxFullscreen()
            && !lightboxSlideshowActive && image.dataset.lightboxFullSource === '1';
        if (usesUnderlay) {
            figure.classList.add('is-underlay-transition');
            stageLink.classList.add('is-underlay-outgoing');
            overlay.classList.toggle('is-fullscreen-original-fade', fadeFromFullscreenOriginal && options.fullSource);
        }
        transitionImage = transitionNode;
        lightboxTransitionCard = options.card;
        lightboxTransitionController = transitionController;
        signal.addEventListener('abort', cancel, {once: true});
        transitionHost.append(transitionNode);
        updateLightboxResourcePresentation();
        const ownsTransition = () => isCurrentLightboxImageRequest(index, token)
            && activeLightboxTransitionToken === transitionToken
            && transitionImage === transitionNode && transitionNode.isConnected;

        try {
            transitionNode.getBoundingClientRect();
            if (!await waitForLightboxPresentation(transitionController.signal) || !ownsTransition()) return false;
            const originalHandoff = options.originalHandoff;
            if (originalHandoff && isLightboxSourceDecoded(options.card.dataset.fullSrc || '')) return false;
            if (!document.hidden) {
                transitionNode.classList.add('is-visible');
                fadingLayer.style.transition = `opacity ${duration}ms ease`;
                fadingLayer.style.opacity = '0';
                recordLightboxBenchmarkEvent('transition_start', {
                    index, duration_ms: duration, opaque_incoming: usesUnderlay,
                });
                const faded = waitForLightboxPresentation(transitionController.signal, duration, fadingLayer);
                if (originalHandoff && usesUnderlay) {
                    const prepared = await Promise.race([originalHandoff.ready, faded.then(() => null)]);
                    if (prepared && ownsTransition() && prepared.src === cards[index]?.dataset.fullSrc) {
                        const geometry = prepareDecodedLightboxGeometry(prepared.image, options.card);
                        if (geometry && canComposeLightboxImage(prepared.image, true, transitionNode)) {
                            // Keep the outgoing opacity animation while replacing its incoming cover.
                            prepareLightboxTransitionCover(prepared.image, coverImageId,
                                true, geometry, duration, usesUnderlay);
                            prepared.image.classList.add('is-visible');
                            transitionNode.replaceWith(prepared.image);
                            transitionNode = prepared.image;
                            transitionImage = transitionNode;
                            originalHandoff.adopted = {photo: prepared, startedAt: performance.now()};
                            overlay.classList.toggle('is-fullscreen-original-fade', fadeFromFullscreenOriginal);
                            updateLightboxResourcePresentation();
                        }
                    }
                }
                if (!await faded || !ownsTransition()) return false;
            }
            const adopted = originalHandoff?.adopted?.photo;
            const finalMetrics = prepareDecodedLightboxGeometry(transitionNode, options.card);
            return finalMetrics ? await commitPreparedLightboxImage(
                index, token, transitionNode, adopted?.src || src, altText, finalMetrics,
                adopted ? {...options, fullSource: true} : options,
            ) : false;
        } finally {
            signal.removeEventListener('abort', cancel);
            if (ownsTransition()) removeTransitionImage(transitionNode);
        }
    }

    /**
     * Present one exact prepared source for an active manual or automatic target.
     *
     * @param {number} index Zero-based requested card index.
     * @param {number} token Current navigation generation.
     * @param {string} src Already authorized target source URL.
     * @param {string} altText Accessible target description.
     * @param {HTMLImageElement} decodedImage Decoded target owned by preparation.
     * @param {LightboxPresentationOptions} options Transition and guarded metadata commit.
     * @returns {Promise<boolean>} Whether the guarded target was displayed.
     */
    function showLightboxImageSource(index, token, src, altText, decodedImage, options) {
        if (!isCurrentLightboxImageRequest(index, token)) {
            return Promise.resolve(false);
        }
        if (!(decodedImage instanceof HTMLImageElement) || lightboxResources.sourceFor(decodedImage) !== src) {
            return Promise.resolve(false);
        }
        markLightboxNavigationDiagnostic(index, token, 'presenting');
        const targetMetrics = prepareDecodedLightboxGeometry(decodedImage, options.card);
        if (!targetMetrics || !targetMetrics.imageWidth || !targetMetrics.imageHeight) {
            return Promise.resolve(false);
        }
        clearLightboxNavigationPending(token);
        const displayStartedAt = performance.now();
        const swapPreviews = !options.automatic && !options.fullSource
            && (image.dataset.lightboxFullSource !== '1' || options.interruptsPreviewFade);
        const retainUnderlay = frozenLightboxStageOpacity !== null;
        const retainsLayer = decodedImage === image || decodedImage === transitionImage;
        const {duration, reason} = selectLightboxTransition({
            duration: currentLightboxTransitionDuration(options.automatic),
            immediate: options.immediate || swapPreviews || document.hidden || !lightboxResources.sourceFor(image)
                || (!retainUnderlay && lightboxResources.sourceFor(image) === src)
                || (!retainsLayer && !canComposeLightboxImage(decodedImage, options.fullSource,
                    retainUnderlay ? image : null)),
            reducedMotion: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        });
        recordLightboxBenchmarkEvent('presentation_prepared', {
            index, full_source: options.fullSource, duration_ms: duration, reason,
        });
        let display;
        if (duration <= 0) {
            if (!canComposeLightboxImage(decodedImage, options.fullSource, null, true)) return Promise.resolve(false);
            if (retainUnderlay) removeTransitionImage();
            display = commitPreparedLightboxImage(index, token, decodedImage, src, altText, targetMetrics, options);
        } else if (retainUnderlay) {
            display = retargetLightboxUnderlay(index, token, decodedImage, src, altText, duration, options);
        } else {
            display = showPreparedLightboxTransitionImage(
                index, token, decodedImage, src, altText, targetMetrics, duration, options,
            );
        }
        return display.then((wasDisplayed) => {
            if (wasDisplayed && isCurrentLightboxImageRequest(index, token)) {
                const adopted = options.originalHandoff?.adopted;
                telemetryVisibleImageDisplayed(
                    index, token, options.card, adopted?.photo.src || src, adopted?.photo.image || decodedImage,
                    performance.now() - (adopted?.startedAt ?? displayStartedAt),
                );
            }
            return wasDisplayed;
        });
    }

    /**
     * Parse the server-authorized quality candidates attached to one lightbox card.
     *
     * Legacy cached markup receives a conservative preview/full fallback derived
     * only from its existing protected URLs and known display dimensions.
     *
     * @param {HTMLElement|null} card Active server-rendered or lazy lightbox card.
     * @return {Array<{src:string,width:number,height:number,kind:string}>} Normalized candidates.
     */
    function lightboxQualityCandidatesForCard(card) {
        if (!(card instanceof HTMLElement)) {
            return [];
        }
        let candidates = [];
        const previewSrc = lightboxPreviewSource(card);
        const fullSrc = card.dataset.fullSrc || previewSrc;
        try {
            if (card.dataset.lightboxQualityDimensions) {
                const dimensions = JSON.parse(card.dataset.lightboxQualityDimensions);
                candidates = [['preview', previewSrc], ['full', fullSrc]]
                    .flatMap(([kind, src]) => {
                        if (!src || !Array.isArray(dimensions?.[kind])) {
                            return [];
                        }
                        const [width, height] = dimensions[kind];
                        return [{src, width, height, kind}];
                    });
            } else {
                candidates = JSON.parse(card.dataset.lightboxQualitySources || '[]');
            }
        } catch {
            candidates = [];
        }
        const normalized = normalizeLightboxZoomQualityCandidates(candidates);
        if (normalized.length > 0) {
            return normalized;
        }
        const sourceWidth = Math.max(0, Number.parseInt(card.dataset.imageWidth || '0', 10) || 0);
        const sourceHeight = Math.max(0, Number.parseInt(card.dataset.imageHeight || '0', 10) || 0);
        if (!sourceWidth || !sourceHeight) {
            return [];
        }
        const previewScale = Math.min(1, 1600 / Math.max(sourceWidth, sourceHeight));
        return normalizeLightboxZoomQualityCandidates([
            previewSrc ? {
                src: previewSrc,
                width: Math.max(1, Math.round(sourceWidth * previewScale)),
                height: Math.max(1, Math.round(sourceHeight * previewScale)),
                kind: 'preview',
            } : null,
            fullSrc ? {src: fullSrc, width: sourceWidth, height: sourceHeight, kind: 'full'} : null,
        ]);
    }

    /**
     * Return the bounded display density used for active-photo quality selection.
     *
     * Data-saving mode avoids multiplying the initial demand by high-DPI density,
     * while deeper zoom can still request the full source when it is necessary.
     * @return {number} Browser density supplied to the pure quality model.
     */
    function lightboxQualityDevicePixelRatio() {
        if (window.navigator?.connection?.saveData) {
            return 1;
        }
        return Math.max(1, Number(window.devicePixelRatio) || 1);
    }

    /**
     * Decode and promote the active photograph when its current source is undersized.
     *
     * @param {number} index Active lightbox index.
     * @param {number} imageToken Navigation generation captured by openAt().
     * @return {Promise<boolean>} True only when a larger source became visible.
     */
    function promoteLightboxQualityIfNeeded(index, imageToken) {
        if (!isCurrentLightboxImageRequest(index, imageToken) || overlay.hidden
            || lightboxNeedsFullSource() || lightboxNavigation.phase !== 'displayed') {
            return Promise.resolve(false);
        }
        const photo = displayedLightboxPhoto;
        const card = photo?.card;
        const imageId = String(card?.dataset.imageId || index);
        if (!ownsDisplayedLightboxPhoto(photo) || photo.index !== index) {
            return Promise.resolve(false);
        }
        const metrics = measureLightboxZoomMetrics();
        const candidates = lightboxQualityCandidatesForCard(card);
        const requiredWidth = lightboxZoomRequiredSourceWidth(
            metrics.imageWidth / (lightboxContentEnabled && lightboxContentBounds
                ? lightboxContentBounds.right - lightboxContentBounds.left : 1),
            lightboxZoomState.scale,
            lightboxQualityDevicePixelRatio(),
        );
        const fullCandidate = lightboxZoomState.scale > LIGHTBOX_ZOOM_MIN_SCALE
            ? (candidates.find((candidate) => candidate.kind === 'full') || candidates[candidates.length - 1] || null)
            : null;
        const desired = fullCandidate || selectLightboxZoomQualityCandidate(candidates, requiredWidth, activeLightboxQualitySource);
        if (!desired || desired.src === activeLightboxQualitySource || desired.src === pendingLightboxQualitySource) {
            return Promise.resolve(false);
        }
        const current = candidates.find((candidate) => candidate.src === activeLightboxQualitySource) || null;
        if (current && desired.width <= current.width) {
            return Promise.resolve(false);
        }
        const failureKey = `${card?.dataset.imageId || index}:${desired.src}`;
        if (failedLightboxQualitySources.has(failureKey)) {
            return Promise.resolve(false);
        }

        activeLightboxQualityRequestToken += 1;
        const qualityToken = activeLightboxQualityRequestToken;
        if (activeLightboxQualityAbortController) {
            activeLightboxQualityAbortController.abort();
        }
        const qualityAbortController = new AbortController();
        activeLightboxQualityAbortController = qualityAbortController;
        pendingLightboxQualitySource = desired.src;
        setLightboxQualityLoading(true);
        setLightboxQualityProgress(0, 0);
        const releaseSource = lightboxResources.retainForPresentation(desired.src, qualityAbortController.signal);
        const presentation = loadTrackedDecodedLightboxImage(desired.src, {
            priority: 'high',
            kind: desired.kind === 'full' ? 'full' : 'preview',
            width: desired.width,
            height: desired.height,
            signal: qualityAbortController.signal,
            onProgress: (loadedBytes, totalBytes) => setOwnedLightboxQualityProgress(
                photo,
                qualityToken,
                qualityAbortController,
                desired.src,
                loadedBytes,
                totalBytes,
            ),
        }).then((loadedImage) => {
            if (
                !isCurrentLightboxImageRequest(index, imageToken)
                || !ownsLightboxQualityRequest(qualityToken, qualityAbortController, desired.src)
            ) {
                finalizeLightboxQualityRequest(qualityToken, qualityAbortController, desired.src);
                return false;
            }
            return installDecodedLightboxQualityImage(loadedImage, desired.src,
                card.dataset.title || '', imageId, card, qualityAbortController.signal).then((installed) => {
                if (
                    !installed
                    || !isCurrentLightboxImageRequest(index, imageToken)
                    || !ownsLightboxQualityRequest(qualityToken, qualityAbortController, desired.src)
                    || image.dataset.lightboxImageId !== imageId
                ) {
                    finalizeLightboxQualityRequest(qualityToken, qualityAbortController, desired.src);
                    return false;
                }
                updateNormalLightboxStageSizeFromLoadedImage(loadedImage);
                applyLightboxZoomState(false);
                finalizeLightboxQualityRequest(qualityToken, qualityAbortController, desired.src);
                return true;
            });
        }).catch((error) => {
            if (ownsLightboxQualityRequest(qualityToken, qualityAbortController, desired.src)) {
                if (error?.name !== 'AbortError') {
                    failedLightboxQualitySources.add(failureKey);
                }
                finalizeLightboxQualityRequest(qualityToken, qualityAbortController, desired.src);
            }
            return false;
        });
        return trackLightboxQualityPresentation(presentation.finally(releaseSource));
    }

    /**
     * Expose an already-active quality operation to same-photo fullscreen entry.
     * @param {Promise<boolean|void>} presentation Current guarded quality installation.
     * @returns {Promise<boolean|void>} The same operation, with identity-checked cleanup.
     */
    function trackLightboxQualityPresentation(presentation) {
        pendingLightboxQualityPresentation = presentation;
        const release = () => {
            if (pendingLightboxQualityPresentation === presentation) pendingLightboxQualityPresentation = null;
        };
        presentation.then(release, release);
        return presentation;
    }

    /**
     * Debounce passive active-photo quality evaluation after open or viewport changes.
     *
     * @param {number} delay Delay in milliseconds; zero schedules after the current task.
     * @return {void} Schedules quality evaluation for the canonical current target/generation.
     */
    function scheduleLightboxQualityUpgrade(delay = lightboxQualityUpgradeDelay) {
        if (pendingLightboxQualityTimer) {
            window.clearTimeout(pendingLightboxQualityTimer);
        }
        const index = lightboxNavigation.index;
        const imageToken = lightboxNavigation.generation;
        pendingLightboxQualityTimer = window.setTimeout(() => {
            pendingLightboxQualityTimer = 0;
            promoteLightboxQualityIfNeeded(index, imageToken);
        }, Math.max(0, delay));
    }

    /**
     * Switch the active lightbox image to the protected original on deliberate zoom.
     *
     * The original request starts immediately through Fetch so fullscreen can expose
     * real Content-Length based progress while the already-visible preview remains in
     * place. After the response body is cached and decoded, the same stable zoom-surface
     * installation path promotes it without a second visible layout transition.
     *
     * A failed transfer or native decode leaves the protected preview installed.
     * Navigation and close abort the transfer and invalidate its token so late
     * completion cannot alter the next photograph. A same-photo original already
     * owned by navigation keeps its installer while the preview can zoom immediately.
     * @return {boolean} True when a current original-quality request was started.
     */
    function requestLightboxQualityUpgradeNow() {
        const photo = displayedLightboxPhoto;
        if (lightboxZoomState.scale <= LIGHTBOX_ZOOM_MIN_SCALE || !ownsDisplayedLightboxPhoto(photo)) {
            return false;
        }
        const card = photo.card;
        const imageId = String(card.dataset.imageId || photo.index);
        const fullSrc = String(card?.dataset.fullSrc || '').trim();
        if (!fullSrc) return false;

        const liveSrc = lightboxResources.sourceFor(image) || '';
        const alreadyShowingDecodedOriginal = activeLightboxQualitySource === fullSrc && liveSrc === fullSrc;
        if (alreadyShowingDecodedOriginal) {
            return false;
        }
        if (lightboxNavigationRequiresFull && lightboxNavigation.phase === 'presenting'
            && ownsDisplayedLightboxNavigation(photo)) return false;
        if (transitionImage) restoreDisplayedLightboxNavigation();
        if (lightboxModePreparation) {
            // The original already has an owner. Zoom the decoded preview
            // while that request prepares its replacement inside the same surface.
            void ensureCurrentLightboxFullSource();
            return false;
        }
        activeLightboxTransitionToken += 1;
        removeTransitionImage();
        image.dataset.lightboxImageId = imageId;

        if (pendingLightboxQualityTimer) {
            window.clearTimeout(pendingLightboxQualityTimer);
            pendingLightboxQualityTimer = 0;
        }

        if (pendingLightboxQualitySource === fullSrc
            && image.dataset.lightboxExplicitZoomQuality === imageId) {
            return false;
        }
        const previousQuality = activeLightboxQualityAbortController;
        const failureKey = `${imageId}:${fullSrc}`;
        activeLightboxQualityRequestToken += 1;
        const qualityToken = activeLightboxQualityRequestToken;
        const requestImage = image;
        const qualityAbortController = new AbortController();
        activeLightboxQualityAbortController = qualityAbortController;

        pendingLightboxQualitySource = fullSrc;
        requestImage.dataset.lightboxExplicitZoomQuality = imageId;
        // Keep the decoded preview until the shared transfer and native decode
        // supply a replacement. Join before releasing any previous consumer.
        setLightboxQualityLoading(true);
        setLightboxQualityProgress(0, 0);
        devMarkSource(fullSrc, 'loading', 'zoom-tracked-original');

        const releaseSource = lightboxResources.retainForPresentation(fullSrc, qualityAbortController.signal);
        const presentation = loadTrackedDecodedLightboxImage(fullSrc, {
            priority: 'high',
            kind: 'full',
            signal: qualityAbortController.signal,
            onProgress: (loadedBytes, totalBytes) => setOwnedLightboxQualityProgress(
                photo,
                qualityToken,
                qualityAbortController,
                fullSrc,
                loadedBytes,
                totalBytes,
            ),
        }).then((loadedImage) => {
            if (
                !ownsDisplayedLightboxPhoto(photo)
                || !ownsLightboxQualityRequest(qualityToken, qualityAbortController, fullSrc)
                || image !== requestImage
                || requestImage.dataset.lightboxImageId !== imageId
            ) {
                finalizeLightboxQualityRequest(qualityToken, qualityAbortController, fullSrc);
                return false;
            }
            return installDecodedLightboxQualityImage(loadedImage, fullSrc,
                card.dataset.title || '', imageId, card, qualityAbortController.signal).then((installed) => {
                if (
                    !installed
                    || !ownsDisplayedLightboxPhoto(photo)
                    || !ownsLightboxQualityRequest(qualityToken, qualityAbortController, fullSrc)
                    || requestImage.dataset.lightboxImageId !== imageId
                ) {
                    finalizeLightboxQualityRequest(qualityToken, qualityAbortController, fullSrc);
                    return false;
                }
                image.dataset.lightboxExplicitZoomQuality = imageId;
                updateNormalLightboxStageSizeFromLoadedImage(loadedImage);
                applyLightboxZoomState(false);
                devMarkSource(fullSrc, 'ready', 'zoom-tracked-original', image);
                finalizeLightboxQualityRequest(qualityToken, qualityAbortController, fullSrc);
                return true;
            });
        }).catch((error) => {
            if (!ownsLightboxQualityRequest(qualityToken, qualityAbortController, fullSrc)) {
                return;
            }
            delete requestImage.dataset.lightboxExplicitZoomQuality;
            if (error?.name !== 'AbortError') {
                failedLightboxQualitySources.add(failureKey);
            }
            finalizeLightboxQualityRequest(qualityToken, qualityAbortController, fullSrc);
        });
        previousQuality?.abort();
        trackLightboxQualityPresentation(presentation.finally(releaseSource));
        return true;
    }

        /**
     * Return the nearby-photo radius that is usable for the current viewport and mode.
     *
     * Picture-strip mode shows the same nearby-photo radius in a flat rail.
     * The 3D carousel uses up to three neighbors per side on desktop, then
     * reduces the radius on cramped or touch-first screens so navigation remains
     * usable and the central image stays dominant.
     * @return {number} Number of neighbors to attempt on each side.
     */
    function pictureStripRadius() {
        const viewportWidth = window.visualViewport?.width || window.innerWidth || document.documentElement.clientWidth || 0;
        if (isMobileTouchDevice || viewportWidth <= 520) {
            return 1;
        }
        if (threeDCarouselEnabled) {
            if (viewportWidth <= 900) {
                return 2;
            }
            return 3;
        }
        if (viewportWidth <= 820) {
            return 2;
        }
        return 3;
    }

        /**
     * Return a normalized neighbor index when the gallery can be navigated in a loop.
     *
     * @param {number} index Candidate gallery index.
     * @return {number} Index wrapped into the known card range.
     */
    function normalizeLightboxIndex(index) {
        if (cards.length <= 0) {
            return -1;
        }
        return ((index % cards.length) + cards.length) % cards.length;
    }

        /**
     * Return a small signed offset from the active image to a rendered neighbor.
     *
     * Wrapped galleries need this helper so the last image can appear as the
     * previous neighbor of the first image instead of looking many positions away.
     * CSS uses this value to place carousel cards to the left or right and to scale
     * deeper cards down predictably.
     *
     * @param {number} itemIndex Candidate gallery index.
     * @param {number} centerIndex Active lightbox index.
     * @return {number} Signed relative offset near the active image.
     */
    function lightboxRelativeOffset(itemIndex, centerIndex) {
        if (cards.length <= 0) {
            return itemIndex - centerIndex;
        }
        let offset = itemIndex - centerIndex;
        const half = cards.length / 2;
        if (offset > half) {
            offset -= cards.length;
        } else if (offset < -half) {
            offset += cards.length;
        }
        return offset;
    }


        /**
     * Return presentation variables for one 3D carousel neighbor.
     *
     * CSS receives explicit distance, scale, depth, and blur values instead of
     * deriving every layer from one linear offset. That keeps the inner cards
     * large and readable, while the outer cards stay smaller and farther back.
     * The center image is rendered by the real lightbox stage, so offset zero
     * remains intentionally neutral here.
     *
     * @param {number} relativeOffset Signed distance from the active image.
     * @return {{x: string, scale: string, hoverScale: string, rotate: string, opacity: string, blur: string, brightness: string, depth: string, hoverDepth: string, zIndex: number} }.
     */
    function threeDCarouselPresentation(relativeOffset) {
        const absoluteOffset = Math.min(3, Math.abs(relativeOffset));
        const direction = relativeOffset < 0 ? -1 : 1;
        const layers = {
            0: {x: '0px', scale: '1', hoverScale: '1', rotate: '0deg', opacity: '0', blur: '0px', brightness: '1', depth: '0rem', hoverDepth: '0rem', zIndex: 1},
            1: {x: 'clamp(21rem, 31vw, 36rem)', scale: '1.08', hoverScale: '1.12', rotate: '-7deg', opacity: '0.94', blur: '0.08px', brightness: '0.84', depth: '-2rem', hoverDepth: '-1.25rem', zIndex: 14},
            2: {x: 'clamp(31rem, 43vw, 50rem)', scale: '0.88', hoverScale: '0.925', rotate: '-12deg', opacity: '0.74', blur: '0.55px', brightness: '0.66', depth: '-6rem', hoverDepth: '-4.75rem', zIndex: 9},
            3: {x: 'clamp(40rem, 53vw, 62rem)', scale: '0.68', hoverScale: '0.725', rotate: '-16deg', opacity: '0.52', blur: '1.1px', brightness: '0.5', depth: '-11rem', hoverDepth: '-9rem', zIndex: 5},
        };
        const layer = layers[absoluteOffset] || layers[3];
        const signedX = direction < 0 ? `calc(0px - ${layer.x})` : layer.x;
        const signedRotation = direction < 0 ? layer.rotate.replace('-', '') : layer.rotate;

        return {
            x: signedX,
            scale: layer.scale,
            hoverScale: layer.hoverScale,
            rotate: signedRotation,
            opacity: layer.opacity,
            blur: layer.blur,
            brightness: layer.brightness,
            depth: layer.depth,
            hoverDepth: layer.hoverDepth,
            zIndex: layer.zIndex,
        };
    }

        /**
     * Ensure lazy metadata for the strip neighborhood is available.
     *
     * The strip is visual navigation, so it must tolerate paginated galleries and
     * sparse client caches. Missing neighbors trigger the same lazy JSON endpoint
     * as keyboard and next/previous navigation, then the strip is rebuilt when
     * those items arrive. The function never changes the authoritative order.
     *
     * @param {number} centerIndex Active lightbox index.
     * @return {void} Requests missing nearby metadata and refreshes the strip while this center remains active.
     */
    function fetchPictureStripNeighbors(centerIndex) {
        if (!lightboxNeighborBrowserEnabled || cards.length <= 0) {
            return;
        }
        const radius = pictureStripRadius();
        for (let offset = -radius; offset <= radius; offset += 1) {
            const neighborIndex = normalizeLightboxIndex(centerIndex + offset);
            if (neighborIndex >= 0 && !cards[neighborIndex]) {
                fetchLightboxWindowAround(neighborIndex).then((loaded) => {
                    if (loaded && !controller.signal.aborted && displayedLightboxPhoto?.index === centerIndex) {
                        renderPictureStrip(centerIndex, false);
                    }
                });
            }
        }
    }

        /**
     * Build one accessible strip thumbnail button for an already loaded card.
     *
     * @param {HTMLElement} card Lightbox metadata source for the thumbnail.
     * @param {number} itemIndex Zero-based lightbox index represented by the button.
     * @param {number} centerIndex Zero-based active lightbox index.
     * @return {HTMLButtonElement} Thumbnail button ready to append into the strip.
     */
    function createPictureStripButton(card, itemIndex, centerIndex) {
        const button = document.createElement('button');
        const relativeOffset = lightboxRelativeOffset(itemIndex, centerIndex);
        const absoluteOffset = Math.abs(relativeOffset);
        button.type = 'button';
        button.className = 'lightbox-strip-item';
        button.dataset.lightboxStripIndex = String(itemIndex);
        button.dataset.stripOffset = String(relativeOffset);
        button.style.setProperty('--lightbox-carousel-offset', String(relativeOffset));
        button.style.setProperty('--lightbox-carousel-abs', String(absoluteOffset));
        if (threeDCarouselEnabled) {
            const presentation = threeDCarouselPresentation(relativeOffset);
            button.style.setProperty('--lightbox-carousel-x', presentation.x);
            button.style.setProperty('--lightbox-carousel-scale', presentation.scale);
            button.style.setProperty('--lightbox-carousel-hover-scale', presentation.hoverScale);
            button.style.setProperty('--lightbox-carousel-rotate', presentation.rotate);
            button.style.setProperty('--lightbox-carousel-opacity', presentation.opacity);
            button.style.setProperty('--lightbox-carousel-blur', presentation.blur);
            button.style.setProperty('--lightbox-carousel-brightness', presentation.brightness);
            button.style.setProperty('--lightbox-carousel-depth', presentation.depth);
            button.style.setProperty('--lightbox-carousel-hover-depth', presentation.hoverDepth);
            button.style.zIndex = String(presentation.zIndex);
        } else {
            button.style.zIndex = String(Math.max(1, 8 - absoluteOffset));
        }
        button.setAttribute('aria-label', i18n(threeDCarouselEnabled ? 'lightbox.3d_carousel_open' : 'lightbox.picture_strip_open', 'Open photo {current} of {total}', {current: itemIndex + 1, total: cards.length}));
        if (itemIndex === centerIndex) {
            button.classList.add('is-active');
            button.setAttribute('aria-current', 'true');
        }
        const img = document.createElement('img');
        img.decoding = 'async';
        img.loading = 'eager';
        img.alt = '';
        const previewSrc = lightboxPreviewSource(card);
        if (previewSrc && previewSrc !== card.dataset.fullSrc) img.src = previewSrc;
        button.append(img);
        return button;
    }

    /**
     * Replace the strip and release browser-owned preview work for departed items.
     * @param {DocumentFragment|null} items Next rendered strip, or null to empty it.
     * @returns {void} Clears outgoing image sources and their animation cleanup timer.
     */
    function replacePictureStripItems(items = null) {
        if (!(pictureStripTrack instanceof HTMLElement)) return;
        if (pictureStripAnimationTimer !== null) {
            window.clearTimeout(pictureStripAnimationTimer);
            pictureStripAnimationTimer = null;
        }
        overlay.classList.remove('is-picture-strip-animating');
        pictureStripTrack.querySelectorAll('img[src]').forEach((preview) => preview.removeAttribute('src'));
        if (items) pictureStripTrack.replaceChildren(items);
        else pictureStripTrack.replaceChildren();
    }

    /**
     * Render or rerender the picture strip centered on the active image.
     *
     * The strip intentionally rebuilds a small fixed window rather than moving
     * long DOM lists around. Animation state is kept by the last center index and
     * a short-lived class. This preserves keyboard and button navigation behavior
     * while giving visual continuity when the active image changes.
     *
     * @param {number} centerIndex Active zero-based lightbox index.
     * @param {boolean} animate Whether to run the short slide/fade animation.
         * @returns {void} Rebuilds thumbnail buttons and accessible strip state for the active index.
     */
    function renderPictureStrip(centerIndex, animate = true) {
        if (!lightboxNeighborBrowserEnabled || cards.length <= 1 || lightboxSlideshowActive
            || overlay.classList.contains('is-fullscreen') || overlay.classList.contains('is-map-split')) {
            replacePictureStripItems();
            if (pictureStrip instanceof HTMLElement) {
                pictureStrip.hidden = true;
            }
            return;
        }
        const radius = pictureStripRadius();
        const fragment = document.createDocumentFragment();
        const usedIndexes = new Set();
        for (let offset = -radius; offset <= radius; offset += 1) {
            if (threeDCarouselEnabled && offset === 0) {
                continue;
            }
            const itemIndex = normalizeLightboxIndex(centerIndex + offset);
            if (itemIndex < 0 || usedIndexes.has(itemIndex)) {
                continue;
            }
            usedIndexes.add(itemIndex);
            const card = cards[itemIndex];
            if (!card) {
                const placeholder = document.createElement('span');
                const relativeOffset = lightboxRelativeOffset(itemIndex, centerIndex);
                const absoluteOffset = Math.abs(relativeOffset);
                placeholder.className = 'lightbox-strip-item lightbox-strip-placeholder';
                placeholder.dataset.stripOffset = String(relativeOffset);
                placeholder.style.setProperty('--lightbox-carousel-offset', String(relativeOffset));
                placeholder.style.setProperty('--lightbox-carousel-abs', String(absoluteOffset));
                if (threeDCarouselEnabled) {
                    const presentation = threeDCarouselPresentation(relativeOffset);
                    placeholder.style.setProperty('--lightbox-carousel-x', presentation.x);
                    placeholder.style.setProperty('--lightbox-carousel-scale', presentation.scale);
                    placeholder.style.setProperty('--lightbox-carousel-hover-scale', presentation.hoverScale);
                    placeholder.style.setProperty('--lightbox-carousel-rotate', presentation.rotate);
                    placeholder.style.setProperty('--lightbox-carousel-opacity', presentation.opacity);
                    placeholder.style.setProperty('--lightbox-carousel-blur', presentation.blur);
                    placeholder.style.setProperty('--lightbox-carousel-brightness', presentation.brightness);
                    placeholder.style.setProperty('--lightbox-carousel-depth', presentation.depth);
                    placeholder.style.setProperty('--lightbox-carousel-hover-depth', presentation.hoverDepth);
                    placeholder.style.zIndex = String(presentation.zIndex);
                } else {
                    placeholder.style.zIndex = String(Math.max(1, 8 - absoluteOffset));
                }
                placeholder.setAttribute('aria-hidden', 'true');
                fragment.append(placeholder);
                continue;
            }
            fragment.append(createPictureStripButton(card, itemIndex, centerIndex));
        }

        pictureStrip.hidden = false;
        const direction = pictureStripLastIndex < 0 || centerIndex === pictureStripLastIndex
            ? 0
            : (centerIndex > pictureStripLastIndex ? 1 : -1);
        pictureStripLastIndex = centerIndex;
        pictureStripAnimationToken += 1;
        const animationToken = pictureStripAnimationToken;
        pictureStripTrack.style.setProperty('--lightbox-strip-shift', `${direction * -14}px`);
        overlay.style.setProperty('--lightbox-carousel-direction', String(direction));
        replacePictureStripItems(fragment);
        pictureStripTrack.scrollLeft = Math.max(0, Math.round((pictureStripTrack.scrollWidth - pictureStripTrack.clientWidth) / 2));
        if (!animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        overlay.classList.add('is-picture-strip-animating');
        pictureStripAnimationTimer = window.setTimeout(() => {
            if (animationToken === pictureStripAnimationToken) {
                pictureStripAnimationTimer = null;
                overlay.classList.remove('is-picture-strip-animating');
            }
        }, threeDCarouselEnabled ? 640 : 220);
    }

        /**
     * Synchronize the picture strip after the active lightbox image changes.
     *
     * @param {number} centerIndex Active zero-based lightbox index.
         * @returns {void} Updates strip selection and scroll position for the active index.
     */
    function syncPictureStrip(centerIndex) {
        if (!lightboxNeighborBrowserEnabled) {
            return;
        }
        renderPictureStrip(centerIndex, true);
        if (!pictureStrip.hidden) fetchPictureStripNeighbors(centerIndex);
    }

        /**
     * Return the normalized media variant for one authorized lightbox source.
     *
     * @param {HTMLElement|null} card Photo metadata that owns the authorized source.
     * @param {string} src Authorized image source URL.
     * @return {string} Bounded media variant label.
     */
    function telemetryLightboxMediaVariant(card, src) {
        if (!(card instanceof HTMLElement) || !src) {
            return 'unknown';
        }
        if (String(card.dataset.fullSrc || '') === String(src)) {
            return 'original';
        }
        const candidates = lightboxQualityCandidatesForCard(card);
        const candidate = candidates.find((item) => String(item?.src || '') === String(src));
        if (candidate?.kind === 'full' || candidate?.kind === 'original') {
            return 'original';
        }
        const width = Math.max(0, Number.parseInt(String(candidate?.width || '0'), 10) || 0);
        if (width > 0) {
            return `thumb_${width}`;
        }
        return 'unknown';
    }

    /**
     * Emit one bounded decoded-lightbox application-cache event for the active photo.
     *
     * This is not HTTP/browser cache telemetry. It describes only the in-memory
     * decoded-lightbox cache owned by this module.
     *
     * @param {string} eventName Cache telemetry event name.
     * @param {number} index Active lightbox index.
     * @param {string} src Lookup source used only to derive a bounded phase label.
     * @return {void} Emits a privacy-safe observation when the active card is valid.
     */
    function telemetryLightboxCacheEvent(eventName, index, src = '') {
        const card = cards[index];
        if (!window.PHPGalleryTelemetryCacheEvent || !(card instanceof HTMLElement)) {
            return;
        }
        try {
            window.PHPGalleryTelemetryCacheEvent(
                eventName,
                Number(card.dataset.imageId || 0),
                Number(card.dataset.galleryId || window.PHPGalleryTelemetry?.galleryId || 0),
                'decoded_lightbox',
                eventName === 'cache.lightbox.evicted' ? 'eviction'
                    : (src ? (telemetryLightboxMediaVariant(card, src) === 'original' ? 'current_full' : 'current_preview') : 'unknown')
            );
        } catch (error) {
            if (galleryDevModeEnabled) {
                const errorName = error instanceof Error ? error.name : 'Error';
                devLog(`telemetry:cache-error:${errorName}`);
            }
        }
    }

    /**
     * Emit visible-image decode telemetry only while the async request still owns the active photo.
     *
     * @param {number} index Active lightbox index.
     * @param {number} token Active navigation token.
     * @param {string} src Authorized image source URL.
     * @param {HTMLImageElement} loadedImage Decoded detached image.
     * @param {number} elapsedMs Decode duration in milliseconds.
     * @param {string} cacheResult Bounded decoded-lightbox cache result.
     * @returns {void} Emits decode telemetry only for the still-current image request.
     */
    function telemetryVisibleImageDecoded(index, token, src, loadedImage, elapsedMs, cacheResult = 'unknown') {
        if (!isCurrentLightboxImageRequest(index, token) || !window.PHPGalleryTelemetryImageDecoded) {
            return;
        }
        const card = cards[index];
        window.PHPGalleryTelemetryImageDecoded(
            Number(card?.dataset.imageId || 0),
            Number(card?.dataset.galleryId || window.PHPGalleryTelemetry?.galleryId || 0),
            elapsedMs,
            telemetryLightboxMediaVariant(card, src),
            cacheResult,
            Math.max(0, Number(stageLink?.clientWidth || image?.clientWidth || window.innerWidth || 0)),
            Math.max(0, Number(loadedImage?.naturalWidth || 0))
        );
    }

    /**
     * Emit visible-image display telemetry at the successful presentation boundary.
     *
     * @param {number} index Active lightbox index.
     * @param {number} token Active navigation token.
     * @param {HTMLElement} card Photo installed by the guarded presentation.
     * @param {string} src Authorized image source URL.
     * @param {HTMLImageElement} decodedImage Decoded detached image.
     * @param {number} elapsedMs Presentation duration in milliseconds.
     * @return {void} Emits display telemetry only for the current navigation.
     */
    function telemetryVisibleImageDisplayed(index, token, card, src, decodedImage, elapsedMs) {
        if (!isCurrentLightboxImageRequest(index, token) || !window.PHPGalleryTelemetryImageDisplayed) {
            return;
        }
        window.PHPGalleryTelemetryImageDisplayed(
            Number(card?.dataset.imageId || 0),
            Number(card?.dataset.galleryId || window.PHPGalleryTelemetry?.galleryId || 0),
            elapsedMs,
            telemetryLightboxMediaVariant(card, src),
            lightboxResources.cacheResultFor(decodedImage),
            Math.max(0, Number(image?.clientWidth || stageLink?.clientWidth || window.innerWidth || 0)),
            Math.max(0, Number(decodedImage?.naturalWidth || 0))
        );
    }

    /**
     * Notify the optional anonymous telemetry module about a lightbox photo view.
     *
     * @param {HTMLElement} card Current server-rendered or cached lightbox source card.
     * @param {string} trigger Navigation trigger reported with the photo-open event.
     * @returns {void} Notifies optional telemetry with the active card and navigation trigger.
     */
    function telemetryPhotoOpened(card, trigger = 'unknown') {
        if (!window.PHPGalleryTelemetryPhotoOpened || !card) {
            return;
        }
        const telemetryConfig = window.PHPGalleryTelemetry || {};
        window.PHPGalleryTelemetryPhotoOpened(
            Number(card.dataset.imageId || 0),
            Number(card.dataset.galleryId || telemetryConfig.galleryId || 0),
            document.fullscreenElement ? 'fullscreen' : 'normal',
            trigger
        );
    }

    /**
     * Emit one opening observation for the photo that successfully became visible.
     * @returns {void} Uses the committed image and trigger once per photo presentation.
     */
    function reportDisplayedLightboxPhotoOpened() {
        const photo = displayedLightboxPhoto;
        if (document.hidden || !ownsDisplayedLightboxPhoto(photo) || photo.reported) return;
        photo.reported = true;
        try {
            telemetryPhotoOpened(photo.card, photo.trigger);
        } catch (error) {
            devLog(`telemetry:photo-open-error:${error?.name || 'Error'}`);
        }
    }

        /**
     * Notify the optional anonymous telemetry module that the active photo view ended.
         * @returns {void} Notifies the optional telemetry owner that the active photo view closed.
     */
    function telemetryPhotoClosed() {
        if (window.PHPGalleryTelemetryPhotoClosed) {
            window.PHPGalleryTelemetryPhotoClosed();
        }
    }

        /**
     * Compare two browser-visible URLs without being sensitive to relative input.
     *
     * The lightbox opens direct photo URLs by replacing the current history entry.
     * When the current page is already that photo URL, close should fall back to
     * the gallery URL rendered by PHP. When the current page is a paginated
     * gallery URL, close must restore that exact URL instead.
     *
     * @param {string} firstUrl First URL candidate.
     * @param {string} secondUrl Second URL candidate.
     * @return {boolean} True when both URLs resolve to the same browser URL.
     */
    function urlsMatch(firstUrl, secondUrl) {
        if (!firstUrl || !secondUrl) {
            return false;
        }
        try {
            return new URL(firstUrl, window.location.href).href === new URL(secondUrl, window.location.href).href;
        } catch (error) {
            return firstUrl === secondUrl;
        }
    }

    /**
     * Keep supported visitor context when entering or leaving a photo route.
     * @param {string} target Canonical server-prepared photo or album URL.
     * @returns {string} Same-origin URL with language and preview context.
     */
    function lightboxContextUrl(target) {
        const destination = new URL(target, window.location.href);
        const current = new URL(window.location.href);
        if (destination.origin !== current.origin) return target;
        ['lang', 'view_as', 'preview'].forEach((name) => {
            if (current.searchParams.has(name)) {
                destination.searchParams.set(name, current.searchParams.get(name));
            }
        });
        return destination.href;
    }

    /**
     * Synchronize header actions after the viewer replaces the visible route.
     * @returns {void} Retains query context and the existing localized login URL.
     */
    function syncPublicHeaderRoute() {
        const current = new URL(window.location.href);
        document.querySelectorAll('.public-language-button[hreflang]')
            .forEach((link) => {
                const target = new URL(current.href);
                target.searchParams.set('lang', link.hreflang);
                link.href = target.href;
            });
        document.querySelectorAll('[data-public-login-return]')
            .forEach((link) => {
                const target = new URL(link.href, current.href);
                if (target.origin !== current.origin) return;
                target.searchParams.set('return',
                    current.pathname + current.search + current.hash);
                link.href = target.href;
            });
    }

    window.addEventListener('popstate', syncPublicHeaderRoute,
        {signal: controller.signal});

        /**
     * Show or update the initial lazy-loading progress indicator.
     *
     * The gallery can know the total image count and the requested index, but it
     * cannot know server-side metadata generation progress precisely. This uses
     * a bounded estimate based on the requested metadata window so the visitor
     * sees movement without pretending to report exact work completed.
     *
     * @param {number} index Zero-based requested lightbox index.
     * @param {number} progressPercent Estimated progress between 1 and 100.
     * @returns {void} Reveals the current loader and acquires modal focus.
     */
    function showInitialLightboxLoader(index, progressPercent = 12) {
        if (!(initialLoader instanceof HTMLElement)) {
            return;
        }
        const safeProgress = Math.max(1, Math.min(100, Math.round(progressPercent)));
        initialLightboxLoadActive = true;
        initialLoader.hidden = false;
        initialLoader.setAttribute('aria-busy', 'true');
        overlay.classList.add('is-initial-loading');
        if (initialLoaderFill instanceof HTMLElement) {
            initialLoaderFill.style.setProperty('--lightbox-initial-loader-progress', `${safeProgress}%`);
        }
        if (initialLoaderCount instanceof HTMLElement) {
            const safeTotal = Math.max(cards.length, lightboxTotal, 0);
            initialLoaderCount.textContent = safeTotal > 0
                ? i18n('lightbox.initial_loader_count', 'Preparing photo {current} of {total}', {current: index + 1, total: safeTotal})
                : '';
        }
        updateLightboxCounters(cards.length > 0 ? `${index + 1} / ${cards.length}` : '');
        overlay.hidden = false;
        openPublicModal(overlay, cards[index]);
        document.documentElement.classList.add('has-lightbox');
        document.body.classList.add('has-lightbox');
        if (isMobileTouchDevice && !isLightboxFullscreen()) {
            enterMobileLightboxFullscreen();
        }
        updateLightboxViewportMode();
    }

        /**
     * Hide the initial lazy-loading progress indicator.
         * @returns {void} Removes the initial loading state from the active lightbox.
     */
    function hideInitialLightboxLoader() {
        initialLightboxLoadActive = false;
        overlay.classList.remove('is-initial-loading');
        if (initialLoader instanceof HTMLElement) {
            initialLoader.hidden = true;
            initialLoader.removeAttribute('aria-busy');
        }
    }

        /**
     * Estimate first-open progress from the metadata window requested for one index.
     *
     * @param {number} index Zero-based requested lightbox index.
     * @return {number} Estimated progress percentage.
     */
    function estimateInitialLightboxProgress(index) {
        if (cards.length <= 0) {
            return 12;
        }
        const range = lightboxWindowForIndex(index);
        const loadedBefore = cards.reduce((count, candidate) => count + (candidate ? 1 : 0), 0);
        const expectedAfter = Math.min(cards.length, loadedBefore + range.limit);
        return Math.max(12, Math.min(90, (expectedAfter / cards.length) * 100));
    }

    /**
     * Measure the stage and contained image at its unscaled object-fit dimensions.
     *
     * @param {number} naturalWidth Decoded full-frame width in pixels.
     * @param {number} naturalHeight Decoded full-frame height in pixels.
     * @param {{left:number,top:number,right:number,bottom:number}|null} bounds Visible normalized bounds, or null for the full frame; defaults to the active presentation.
     * @return {{viewportWidth: number, viewportHeight: number, imageWidth: number, imageHeight: number, panViewportWidth: number, panViewportHeight: number}} Current zoom metrics.
     */
    function measureLightboxZoomMetricsForDimensions(naturalWidth, naturalHeight,
        bounds = lightboxContentEnabled ? lightboxContentBounds : null) {
        const stageRect = stageLink?.getBoundingClientRect();
        const stagedWidth = Number.parseFloat(stageLink?.style.getPropertyValue('--lightbox-stage-width') || '0') || 0;
        const stagedHeight = Number.parseFloat(stageLink?.style.getPropertyValue('--lightbox-stage-height') || '0') || 0;
        const fullscreenViewportWidth = isLightboxFullscreen()
            ? (window.visualViewport?.width || window.innerWidth || document.documentElement.clientWidth || 0)
            : 0;
        const fullscreenViewportHeight = isLightboxFullscreen()
            ? (window.visualViewport?.height || window.innerHeight || document.documentElement.clientHeight || 0)
            : 0;
        const viewportWidth = Math.max(0, stageRect?.width || stageLink?.clientWidth || stagedWidth || fullscreenViewportWidth || 0);
        const viewportHeight = Math.max(0, stageRect?.height || stageLink?.clientHeight || stagedHeight || fullscreenViewportHeight || 0);
        const resolvedNaturalWidth = Math.max(0, Number(naturalWidth) || 0)
            * (bounds ? bounds.right - bounds.left : 1);
        const resolvedNaturalHeight = Math.max(0, Number(naturalHeight) || 0)
            * (bounds ? bounds.bottom - bounds.top : 1);
        if (!viewportWidth || !viewportHeight || !resolvedNaturalWidth || !resolvedNaturalHeight) {
            return {
                viewportWidth,
                viewportHeight,
                imageWidth: viewportWidth,
                imageHeight: viewportHeight,
                panViewportWidth: viewportWidth,
                panViewportHeight: viewportHeight,
            };
        }
        const containScale = Math.min(viewportWidth / resolvedNaturalWidth, viewportHeight / resolvedNaturalHeight);
        const imageWidth = resolvedNaturalWidth * containScale;
        const imageHeight = resolvedNaturalHeight * containScale;
        const fullscreen = isLightboxFullscreen();
        return {
            viewportWidth,
            viewportHeight,
            imageWidth,
            imageHeight,
            // Normal lightbox already sizes the stage to the fitted image. Fullscreen
            // uses the complete screen as its stage, including letterbox space. Pan
            // against the fitted 100% image rectangle instead so a wide/tall photo
            // can move on both axes immediately after zooming.
            panViewportWidth: fullscreen ? imageWidth : viewportWidth,
            panViewportHeight: fullscreen ? imageHeight : viewportHeight,
        };
    }

    /**
     * Measure the stage against the currently live image dimensions.
     *
     * @return {{viewportWidth: number, viewportHeight: number, imageWidth: number, imageHeight: number, panViewportWidth: number, panViewportHeight: number}} Current zoom metrics.
     */
    function measureLightboxZoomMetrics() {
        return measureLightboxZoomMetricsForDimensions(image?.naturalWidth || 0, image?.naturalHeight || 0);
    }

    /**
     * Cancel a pending post-layout zoom measurement.
     * @returns {void} Cancels the pending zoom reclamp callback.
     */
    function cancelLightboxZoomReclamp() {
        if (lightboxZoomReclampFrame) {
            window.cancelAnimationFrame(lightboxZoomReclampFrame);
            lightboxZoomReclampFrame = 0;
        }
    }

    /**
     * Recalculate stage size and clamp zoom after fullscreen or split-layout changes settle.
     * @return {void} Schedules stage remeasurement for the canonical current target.
     */
    function scheduleLightboxZoomReclamp() {
        cancelLightboxZoomReclamp();
        lightboxZoomReclampFrame = window.requestAnimationFrame(() => {
            lightboxZoomReclampFrame = 0;
            if (controller.signal.aborted || overlay.hidden) {
                return;
            }
            updateNormalLightboxStageSize(displayedLightboxPhoto?.card || null);
            applyLightboxZoomState(false);
            refreshLightboxTransitionGeometry();
            scheduleLightboxQualityUpgrade();
        });
    }

    /**
     * Synchronize visible scale values, button availability, and the polite announcement.
     *
     * @param {boolean} announce Whether to notify assistive technology about this deliberate change.
     * @returns {void} Synchronizes zoom buttons, percentage text, and optional announcement.
     */
    function syncLightboxZoomControls(announce = false) {
        const percentage = lightboxZoomPercentage(lightboxZoomState.scale);
        zoomStatuses.forEach((status) => {
            status.textContent = percentage;
        });
        overlay.querySelectorAll('[data-lightbox-action="zoom-out"]').forEach((button) => {
            button.disabled = lightboxZoomState.scale <= LIGHTBOX_ZOOM_MIN_SCALE;
        });
        overlay.querySelectorAll('[data-lightbox-action="zoom-reset"]').forEach((button) => {
            button.disabled = lightboxZoomState.scale <= LIGHTBOX_ZOOM_MIN_SCALE;
        });
        overlay.querySelectorAll('[data-lightbox-action="zoom-in"]').forEach((button) => {
            button.disabled = lightboxZoomState.scale >= LIGHTBOX_ZOOM_MAX_SCALE;
        });
        if (announce && zoomAnnouncement instanceof HTMLElement) {
            const template = overlay.dataset.lightboxZoomStatusTemplate || 'Zoom {percent}';
            zoomAnnouncement.textContent = template.replace('{percent}', percentage);
        }
    }

    /**
     * Render the current zoom state without changing media sources.
     *
     * The zoom surface is always the actual fitted photograph rectangle, including
     * at 100%. Its center is fixed to the stage center plus the model translation,
     * and width/height grow symmetrically around that center. Keeping this geometry
     * explicit avoids the fullscreen `object-fit` box discontinuity and prevents
     * repeated animated zoom steps from accumulating a top-left or bottom-right drift.
     *
     * A deliberate zoom may change `src` before the new resource has dimensions.
     * Callers can therefore pass geometry measured from the still-loaded preview so
     * the same input task keeps the correct aspect ratio while the original loads.
     *
     * @param {boolean} announce Whether to announce the resulting percentage.
     * @param {{viewportWidth:number,viewportHeight:number,imageWidth:number,imageHeight:number,panViewportWidth?:number,panViewportHeight?:number}|null} measuredMetrics Stable pre-source-change geometry when available.
     * @returns {void} Renders the visible content rectangle at the current zoom.
     */
    function applyLightboxZoomState(announce = false, measuredMetrics = null) {
        if (!measuredMetrics && lightboxResources.sourceFor(image)
            && !ownsDisplayedLightboxPhoto(displayedLightboxPhoto)) return;
        const metrics = measuredMetrics || measureLightboxZoomMetrics();
        lightboxZoomState = normalizeLightboxZoomState(lightboxZoomState, metrics);
        const isZoomed = lightboxZoomState.scale > LIGHTBOX_ZOOM_MIN_SCALE;
        const frameWidth = Math.max(1, metrics.imageWidth * lightboxZoomState.scale);
        const frameHeight = Math.max(1, metrics.imageHeight * lightboxZoomState.scale);

        const bounds = lightboxContentEnabled ? lightboxContentBounds : null;
        if (zoomSurface instanceof HTMLElement) {
            zoomSurface.style.width = `${frameWidth}px`;
            zoomSurface.style.height = `${frameHeight}px`;
            zoomSurface.style.transform = `translate3d(calc(-50% + ${lightboxZoomState.translateX}px), calc(-50% + ${lightboxZoomState.translateY}px), 0)`;
            if (isZoomed) {
                zoomSurface.style.willChange = 'width, height, transform';
            } else {
                zoomSurface.style.removeProperty('will-change');
            }
            zoomSurface.style.removeProperty('overflow');
            if (bounds) zoomSurface.style.overflow = 'hidden';
        }
        if (descriptionOverlay instanceof HTMLElement) {
            const clippedX = (frameWidth - metrics.viewportWidth) / 2;
            const clippedY = (frameHeight - metrics.viewportHeight) / 2;
            const {translateX, translateY} = lightboxZoomState;
            // Keep the text in the visible part of the photograph while zooming and panning.
            descriptionOverlay.style.inset = isZoomed
                ? [
                    clippedY - translateY, clippedX + translateX,
                    clippedY + translateY, clippedX - translateX,
                ].map(inset => `${Math.max(0, inset)}px`).join(' ')
                : '';
        }
        if (image instanceof HTMLImageElement) {
            image.style.width = '100%';
            image.style.height = '100%';
            image.style.maxWidth = 'none';
            image.style.maxHeight = 'none';
            image.style.removeProperty('transform');
            image.style.removeProperty('will-change');
            image.style.removeProperty('position');
            image.style.removeProperty('left');
            image.style.removeProperty('top');
            if (bounds) {
                const width = bounds.right - bounds.left;
                const height = bounds.bottom - bounds.top;
                image.style.position = 'absolute';
                image.style.width = `${100 / width}%`;
                image.style.height = `${100 / height}%`;
                image.style.left = `${-100 * bounds.left / width}%`;
                image.style.top = `${-100 * bounds.top / height}%`;
            }
        }
        overlay.classList.toggle('is-zoomed', isZoomed);
        syncLightboxZoomControls(announce);
    }

    /**
     * Briefly animate a discrete button or keyboard scale change.
     * @returns {void} Applies the short zoom-transition class and schedules its removal.
     */
    function animateLightboxZoomChange() {
        if (lightboxZoomAnimationTimer) {
            window.clearTimeout(lightboxZoomAnimationTimer);
        }
        overlay.classList.add('is-zoom-animating');
        lightboxZoomAnimationTimer = window.setTimeout(() => {
            lightboxZoomAnimationTimer = 0;
            overlay.classList.remove('is-zoom-animating');
        }, LIGHTBOX_ZOOM_ANIMATION_DURATION_MILLISECONDS);
    }

    /**
     * Measure the current rendered image rectangle in stage-relative coordinates.
     *
     * The DOM rectangle is authoritative once the zoom frame has grown or moved.
     * Reusing only the original fitted dimensions would make successive cursor
     * zoom steps drift toward a corner because the anchor would be resolved in an
     * outdated coordinate system.
     *
     * @return {{left:number,top:number,width:number,height:number}|null} Rendered image rectangle relative to the stage.
     */
    function currentLightboxRenderedImageRect() {
        if (!(stageLink instanceof HTMLElement) || !(image instanceof HTMLImageElement)) {
            return null;
        }
        const stageRect = stageLink.getBoundingClientRect();
        const imageRect = (zoomSurface || image).getBoundingClientRect();
        if (!stageRect.width || !stageRect.height || !imageRect.width || !imageRect.height) {
            return null;
        }
        return {
            left: imageRect.left - stageRect.left,
            top: imageRect.top - stageRect.top,
            width: imageRect.width,
            height: imageRect.height,
        };
    }

    /**
     * Resolve a requested scale against the image rectangle that is visible now.
     *
     * @param {number} scale Requested scale.
     * @param {{x?: number, y?: number}|null} anchor Stage-relative cursor anchor.
     * @param {{viewportWidth:number,viewportHeight:number,imageWidth:number,imageHeight:number,panViewportWidth?:number,panViewportHeight?:number}} metrics Current 100% zoom metrics.
     * @return {{scale:number,translateX:number,translateY:number}} Anchored bounded state.
     */
    function lightboxZoomStateForRenderedAnchor(scale, anchor, metrics) {
        const resolvedAnchor = anchor || {
            x: metrics.viewportWidth / 2,
            y: metrics.viewportHeight / 2,
        };
        const renderedImageRect = currentLightboxRenderedImageRect();
        if (!renderedImageRect) {
            return zoomLightboxStateAtAnchor(lightboxZoomState, scale, resolvedAnchor, metrics);
        }
        return zoomLightboxStateAtRenderedAnchor(
            lightboxZoomState,
            scale,
            resolvedAnchor,
            metrics,
            renderedImageRect,
        );
    }

    /**
     * Resolve a requested scale around the current photograph point under an anchor.
     *
     * The calculation uses only canonical model state plus fitted image dimensions.
     * It deliberately does not read an in-flight animated DOM rectangle, because a
     * rapid sequence of zoom inputs can otherwise mix visual intermediate geometry
     * with already-committed model state and accumulate drift toward a corner.
     *
     * @param {number} scale Requested scale.
     * @param {{x?: number, y?: number}|null} anchor Stage-relative cursor anchor.
     * @param {{viewportWidth:number,viewportHeight:number,imageWidth:number,imageHeight:number,panViewportWidth?:number,panViewportHeight?:number}} metrics Current 100% zoom metrics.
     * @return {{scale:number,translateX:number,translateY:number}} Anchored bounded state.
     */
    function lightboxZoomStateForAnchor(scale, anchor, metrics) {
        const resolvedAnchor = anchor || {
            x: metrics.viewportWidth / 2,
            y: metrics.viewportHeight / 2,
        };
        return zoomLightboxStateAtPhotoAnchor(
            lightboxZoomState,
            scale,
            resolvedAnchor,
            metrics,
        );
    }

    /**
     * Set scale around a viewport-relative anchor and update all zoom controls.
     *
     * @param {number} scale Requested scale.
     * @param {{x?: number, y?: number}|null} anchor Optional viewport-relative anchor; center is the default.
     * @param {boolean} announce Whether to announce the resulting percentage.
     * @param {boolean} animate Whether to use the short discrete-control transition.
     * @returns {void} Applies an anchored zoom state and refreshes controls and image quality.
     */
    function setLightboxZoomScale(scale, anchor = null, announce = true, animate = true) {
        const metrics = measureLightboxZoomMetrics();
        lightboxZoomState = lightboxZoomStateForAnchor(scale, anchor, metrics);
        if (animate) {
            animateLightboxZoomChange();
        }
        requestLightboxQualityUpgradeNow();
        applyLightboxZoomState(announce, metrics);
    }

    /**
     * Restore the canonical centered 100% state for navigation and teardown.
     *
     * @param {boolean} announce Whether to announce the reset.
     * @param {boolean} preservePresentation Whether navigation must retain outgoing pixels until decoded replacement.
     * @returns {void} Resets logical zoom while retaining or clearing outgoing geometry as requested.
     */
    function resetLightboxZoom(announce = false, preservePresentation = false) {
        cancelLightboxZoomReclamp();
        clearLightboxZoomPointers();
        clearLightboxZoomPan();
        lightboxWebkitGesture = null;
        lightboxZoomState = createLightboxZoomState();
        if (lightboxZoomAnimationTimer) {
            window.clearTimeout(lightboxZoomAnimationTimer);
            lightboxZoomAnimationTimer = 0;
        }
        if (preservePresentation) {
            overlay.classList.remove('is-zoom-animating');
            syncLightboxZoomControls(announce);
            return;
        }
        overlay.classList.remove('is-zoom-animating', 'is-zoom-panning', 'is-zoomed');
        if (zoomSurface instanceof HTMLElement) {
            zoomSurface.style.removeProperty('transform');
            zoomSurface.style.removeProperty('will-change');
            zoomSurface.style.removeProperty('width');
            zoomSurface.style.removeProperty('height');
            zoomSurface.style.removeProperty('overflow');
        }
        if (image instanceof HTMLImageElement) {
            image.style.removeProperty('width');
            image.style.removeProperty('height');
            image.style.removeProperty('max-width');
            image.style.removeProperty('max-height');
            image.style.removeProperty('transform');
            image.style.removeProperty('will-change');
            image.style.removeProperty('position');
            image.style.removeProperty('left');
            image.style.removeProperty('top');
        }
        syncLightboxZoomControls(announce);
    }

    /**
     * Return whether a keyboard event originated in an editable control.
     *
     * @param {KeyboardEvent} event Keyboard event to inspect.
     * @return {boolean} True when gallery shortcuts must not replace text editing.
     */
    function isLightboxEditableKeyboardTarget(event) {
        const target = event.target instanceof Element ? event.target : null;
        return Boolean(target?.closest('input, textarea, select, [contenteditable="true"]'));
    }

    /**
     * Remember the latest pointer position while it is over the zoomable photo stage.
     *
     * Keeping client coordinates rather than stage-relative coordinates lets the
     * anchor survive fullscreen/layout changes and be resolved against the stage
     * rectangle that exists at the exact moment a later zoom action runs.
     *
     * @param {PointerEvent|MouseEvent|WheelEvent} event Pointer-bearing stage event.
     * @returns {void} Stores client coordinates for a later stage-relative zoom anchor.
     */
    function rememberLightboxZoomPointerPosition(event) {
        if (!(stageLink instanceof HTMLElement)) {
            lightboxZoomPointerPosition = null;
            return;
        }
        const clientX = Number(event?.clientX);
        const clientY = Number(event?.clientY);
        if (!Number.isFinite(clientX) || !Number.isFinite(clientY)) {
            return;
        }
        lightboxZoomPointerPosition = {clientX, clientY};
    }

    /**
     * Resolve the remembered pointer to the current stage coordinate system.
     *
     * @return {{x:number,y:number}|null} Current viewport-relative zoom anchor, or null when unavailable.
     */
    function currentLightboxZoomPointerAnchor() {
        if (!(stageLink instanceof HTMLElement) || !lightboxZoomPointerPosition) {
            return null;
        }
        const stageRect = stageLink.getBoundingClientRect();
        const {clientX, clientY} = lightboxZoomPointerPosition;
        return {
            x: clientX - stageRect.left,
            y: clientY - stageRect.top,
        };
    }

    /**
     * Return whether a stage event came from a nested interactive control rather than the stage button itself.
     *
     * @param {Element|null} target Event target inside the zoom viewport.
     * @return {boolean} True only for a nested control that zoom must not intercept.
     */
    function isLightboxZoomControlTarget(target) {
        if (!target) {
            return false;
        }
        const interactiveTarget = target.closest('button, a, input, textarea, select, form, [contenteditable="true"]');
        return Boolean(interactiveTarget && interactiveTarget !== stageLink);
    }

    /**
     * Pan a zoomed photo on ordinary wheel input; zoom its content only on
     * Ctrl+wheel (which also represents Chromium's synthetic trackpad pinch).
     * Meta/Command and other modifiers remain browser-owned.
     *
     * @param {WheelEvent} event Stage wheel or trackpad input.
     * @returns {void} Update the bounded photo pan or pointer-anchored scale.
     */
    function handleLightboxZoomWheel(event) {
        if (overlay.hidden || initialLightboxLoadActive || event.altKey || event.metaKey || event.shiftKey) return;
        const target = event.target instanceof Element ? event.target : null;
        if (!target?.closest('[data-lightbox-zoom-viewport]') || isLightboxZoomControlTarget(target)) return;
        const metrics = measureLightboxZoomMetrics();
        if (!metrics.viewportWidth || !metrics.viewportHeight) return;
        const unit = event.deltaMode === WheelEvent.DOM_DELTA_LINE ? 18
            : (event.deltaMode === WheelEvent.DOM_DELTA_PAGE ? metrics.viewportHeight : 1);
        const dx = event.deltaX * unit, dy = event.deltaY * unit;
        if (!Number.isFinite(dx) || !Number.isFinite(dy)) return;
        // Own the media event at the limits too, so browser/site zoom or page
        // scrolling cannot leak through the active modal. Outside it, do nothing.
        if (event.cancelable) event.preventDefault();
        if (event.ctrlKey) {
            if (lightboxWebkitGesture || dy === 0) return;
            rememberLightboxZoomPointerPosition(event);
            const pointerAnchor = currentLightboxZoomPointerAnchor();
            const nextState = lightboxZoomStateForAnchor(
                lightboxZoomState.scale - Math.max(-360, Math.min(360, dy)) * 0.0025,
                pointerAnchor || {x: metrics.viewportWidth / 2, y: metrics.viewportHeight / 2},
                metrics,
            );
            if (nextState.scale === lightboxZoomState.scale) return;
            lightboxZoomState = nextState;
            requestLightboxQualityUpgradeNow();
            applyLightboxZoomState(true, metrics);
            showLightboxHud();
            return;
        }
        if (lightboxZoomState.scale <= LIGHTBOX_ZOOM_MIN_SCALE || (!dx && !dy)) return;
        lightboxZoomState = panLightboxZoomState(lightboxZoomState, -dx, -dy, metrics);
        applyLightboxZoomState(false, metrics);
        hideLightboxHud();
    }

    /**
     * Handle WebKit's stage-scoped GestureEvents when Safari does not send the
     * synthetic Ctrl+wheel of a MacBook trackpad pinch. Pointer-owned physical
     * touchscreen pinches take precedence to avoid duplicate changes.
     *
     * @param {Event} event Safari gesture event with scale and client point.
     * @returns {void} Change only the existing photo scale and translation.
     */
    function handleLightboxWebkitGesture(event) {
        if (overlay.hidden || initialLightboxLoadActive || lightboxZoomPointers.size > 0) return;
        const target = event.target instanceof Element ? event.target : null;
        if (!target?.closest('[data-lightbox-zoom-viewport]') || isLightboxZoomControlTarget(target)) return;
        if (event.cancelable) event.preventDefault();
        if (event.type === 'gestureend') {
            lightboxWebkitGesture = null;
            syncLightboxZoomControls(true);
            return;
        }
        const rect = stageLink.getBoundingClientRect();
        const x = Number.isFinite(event.clientX) ? event.clientX : rect.left + rect.width / 2;
        const y = Number.isFinite(event.clientY) ? event.clientY : rect.top + rect.height / 2;
        if (event.type === 'gesturestart') {
            lightboxWebkitGesture = {state: {...lightboxZoomState}, x, y,
                distance: Math.max(0.01, Number(event.scale) || 1)};
            return;
        }
        if (!lightboxWebkitGesture || event.type !== 'gesturechange') return;
        const metrics = measureLightboxZoomMetrics();
        const origin = lightboxWebkitGesture;
        const scale = origin.state.scale * Math.max(0.01, Number(event.scale) || 1) / origin.distance;
        const anchored = zoomLightboxStateAtPhotoAnchor(
            origin.state, scale, {x: origin.x - rect.left, y: origin.y - rect.top}, metrics,
        );
        lightboxZoomState = panLightboxZoomState(anchored, x - origin.x, y - origin.y, metrics);
        requestLightboxQualityUpgradeNow();
        applyLightboxZoomState(false, metrics);
    }

    /**
     * Release the active zoom-pan pointer and clear its transient cursor state.
     * @returns {void} Releases captured pan state and removes the panning presentation class.
     */
    function clearLightboxZoomPan() {
        if (lightboxZoomPan?.captureElement && lightboxZoomPan.pointerId !== null) {
            try {
                lightboxZoomPan.captureElement.releasePointerCapture?.(lightboxZoomPan.pointerId);
            } catch {
                // Pointer capture release is best-effort after navigation or browser cancellation.
            }
        }
        lightboxZoomPan = null;
        overlay.classList.remove('is-zoom-panning');
    }

    /**
     * Start a captured one-pointer pan only when the active photograph is enlarged.
     *
     * @param {PointerEvent} event Stage pointer-down event.
     * @returns {void} Captures an eligible primary pointer for enlarged-photo panning.
     */
    function startLightboxZoomPan(event) {
        if (overlay.hidden || initialLightboxLoadActive || lightboxZoomState.scale <= LIGHTBOX_ZOOM_MIN_SCALE) {
            return;
        }
        if (event.button !== 0 || event.isPrimary === false) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (!target?.closest('[data-lightbox-zoom-viewport]') || isLightboxZoomControlTarget(target)) {
            return;
        }
        event.preventDefault();
        const captureElement = event.currentTarget instanceof Element ? event.currentTarget : stageLink;
        lightboxZoomPan = {
            pointerId: event.pointerId,
            captureElement,
            lastX: event.clientX,
            lastY: event.clientY,
            moved: false,
        };
        overlay.classList.add('is-zoom-panning');
        try {
            captureElement?.setPointerCapture?.(event.pointerId);
        } catch {
            // Pointer capture is optional; window-level cancellation still clears state.
        }
    }

    /**
     * Pan the enlarged photograph by the captured pointer delta.
     *
     * @param {PointerEvent} event Captured pointer-move event.
     * @returns {void} Applies captured pointer deltas to the bounded enlarged-photo pan state.
     */
    function trackLightboxZoomPan(event) {
        if (!lightboxZoomPan || event.pointerId !== lightboxZoomPan.pointerId) {
            return;
        }
        const deltaX = event.clientX - lightboxZoomPan.lastX;
        const deltaY = event.clientY - lightboxZoomPan.lastY;
        lightboxZoomPan.lastX = event.clientX;
        lightboxZoomPan.lastY = event.clientY;
        if (!deltaX && !deltaY) {
            return;
        }
        event.preventDefault();
        lightboxZoomPan.moved = lightboxZoomPan.moved || Math.abs(deltaX) + Math.abs(deltaY) > 2;
        lightboxZoomState = panLightboxZoomState(lightboxZoomState, deltaX, deltaY, measureLightboxZoomMetrics());
        applyLightboxZoomState(false);
        hideLightboxHud();
    }

    /**
     * Finish or cancel a captured zoom pan without triggering fullscreen from the synthetic click.
     *
     * @param {PointerEvent} event Pointer completion event.
     * @returns {void} Release the captured pointer and prevent a synthetic click.
     */
    function finishLightboxZoomPan(event) {
        if (!lightboxZoomPan || event.pointerId !== lightboxZoomPan.pointerId) {
            return;
        }
        const moved = lightboxZoomPan.moved;
        const fromPinch = lightboxZoomPan.fromPinch === true;
        const isTouchTap = event.pointerType === 'touch' && isMobileTouchDevice;
        clearLightboxZoomPan();
        if (moved || fromPinch) {
            if (event.cancelable) event.preventDefault();
            suppressNextStageClick = true;
        } else if (isTouchTap && event.type !== 'pointercancel') {
            if (event.cancelable) event.preventDefault();
            suppressNextStageClick = true;
            toggleLightboxHud();
        } else {
            showLightboxHud();
        }
    }

    /**
     * Return distance and midpoint geometry for two tracked pointer positions.
     *
     * @param {{x: number, y: number}} first First pointer position.
     * @param {{x: number, y: number}} second Second pointer position.
     * @return {{distance: number, midpointX: number, midpointY: number}} Pair geometry.
     */
    function lightboxZoomPointerPairGeometry(first, second) {
        const deltaX = second.x - first.x;
        const deltaY = second.y - first.y;
        return {
            distance: Math.max(1, Math.hypot(deltaX, deltaY)),
            midpointX: (first.x + second.x) / 2,
            midpointY: (first.y + second.y) / 2,
        };
    }

    /**
     * Release tracked pinch pointers and remove all transient pinch state.
     * @returns {void} Releases pinch pointer captures and clears pinch state.
     */
    function clearLightboxZoomPointers() {
        lightboxZoomPointers.forEach((pointer) => {
            try {
                pointer.captureElement?.releasePointerCapture?.(pointer.pointerId);
            } catch {
                // Ignore capture release failures after cancellation or DOM replacement.
            }
        });
        lightboxZoomPointers.clear();
        lightboxZoomPinch = null;
        overlay.classList.remove('is-zoom-pinching');
    }

    /**
     * Track touch pointers and enter pinch mode when the second pointer arrives.
     *
     * @param {PointerEvent} event Stage pointer-down event.
     * @returns {void} Begin the two-pointer photo pinch when eligible.
     */
    function startLightboxZoomPinch(event) {
        if (overlay.hidden || initialLightboxLoadActive || event.pointerType !== 'touch') {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (!target?.closest('[data-lightbox-zoom-viewport]') || isLightboxZoomControlTarget(target)) {
            return;
        }
        // Physical screen pointers take ownership from the optional Safari
        // trackpad gesture fallback; never process one pinch twice.
        lightboxWebkitGesture = null;
        if (lightboxZoomPointers.size >= 2) {
            event.preventDefault();
            return;
        }
        const captureElement = event.currentTarget instanceof Element ? event.currentTarget : stageLink;
        lightboxZoomPointers.set(event.pointerId, {
            pointerId: event.pointerId,
            captureElement,
            x: event.clientX,
            y: event.clientY,
        });
        try {
            captureElement?.setPointerCapture?.(event.pointerId);
        } catch {
            // Pointer capture is best-effort on older touch browsers.
        }
        if (lightboxZoomPointers.size < 2) {
            return;
        }
        event.preventDefault();
        clearTouchGesture();
        resetMobileSwipeVisuals(false);
        clearLightboxZoomPan();
        lightboxZoomPointers.forEach((pointer) => {
            try {
                pointer.captureElement?.setPointerCapture?.(pointer.pointerId);
            } catch {
                // Re-capturing the first pointer after pan handoff is best-effort.
            }
        });
        const [first, second] = Array.from(lightboxZoomPointers.values()).slice(0, 2);
        const geometry = lightboxZoomPointerPairGeometry(first, second);
        lightboxZoomPinch = {
            startDistance: geometry.distance,
            startMidpointX: geometry.midpointX,
            startMidpointY: geometry.midpointY,
            startState: {...lightboxZoomState},
        };
        overlay.classList.add('is-zoom-pinching');
        hideLightboxHud();
    }

    /**
     * Scale and translate the image around the moving midpoint of an active pinch.
     *
     * @param {PointerEvent} event Tracked touch pointer-move event.
     * @returns {void} Updates pinch scale and translation from the captured touch pointers.
     */
    function trackLightboxZoomPinch(event) {
        const pointer = lightboxZoomPointers.get(event.pointerId);
        if (!pointer) {
            return;
        }
        pointer.x = event.clientX;
        pointer.y = event.clientY;
        if (!lightboxZoomPinch || lightboxZoomPointers.size < 2) {
            return;
        }
        event.preventDefault();
        const [first, second] = Array.from(lightboxZoomPointers.values()).slice(0, 2);
        const geometry = lightboxZoomPointerPairGeometry(first, second);
        const metrics = measureLightboxZoomMetrics();
        const stageRect = stageLink.getBoundingClientRect();
        const requestedScale = lightboxZoomPinch.startState.scale * (geometry.distance / lightboxZoomPinch.startDistance);
        const anchoredState = zoomLightboxStateAtPhotoAnchor(
            lightboxZoomPinch.startState,
            requestedScale,
            {
                x: lightboxZoomPinch.startMidpointX - stageRect.left,
                y: lightboxZoomPinch.startMidpointY - stageRect.top,
            },
            metrics,
        );
        lightboxZoomState = panLightboxZoomState(
            anchoredState,
            geometry.midpointX - lightboxZoomPinch.startMidpointX,
            geometry.midpointY - lightboxZoomPinch.startMidpointY,
            metrics,
        );
        requestLightboxQualityUpgradeNow();
        applyLightboxZoomState(false, metrics);
    }

    /**
     * Remove a completed pinch pointer and leave the resulting bounded zoom state active.
     *
     * @param {PointerEvent} event Pointer completion or cancellation event.
     * @returns {void} Finish the pinch and optionally hand off one finger to pan.
     */
    function finishLightboxZoomPinch(event) {
        const pointer = lightboxZoomPointers.get(event.pointerId);
        if (!pointer) {
            return;
        }
        const wasPinching = Boolean(lightboxZoomPinch);
        try {
            pointer.captureElement?.releasePointerCapture?.(event.pointerId);
        } catch {
            // Ignore capture release failures after browser cancellation.
        }
        lightboxZoomPointers.delete(event.pointerId);
        if (!wasPinching) return;
        if (event.cancelable) event.preventDefault();
        suppressNextStageClick = true;
        lightboxZoomPinch = null;
        overlay.classList.remove('is-zoom-pinching');
        if (event.type === 'pointercancel') {
            clearLightboxZoomPointers();
            clearLightboxZoomPan();
        } else if (lightboxZoomPointers.size === 1 && lightboxZoomState.scale > LIGHTBOX_ZOOM_MIN_SCALE) {
            // When one finger remains, immediately hand it to two-axis pan,
            // without resurrecting the old 100% gallery-swipe candidate.
            const remaining = lightboxZoomPointers.values().next().value;
            lightboxZoomPan = {
                pointerId: remaining.pointerId,
                captureElement: remaining.captureElement,
                lastX: remaining.x,
                lastY: remaining.y,
                moved: false,
                fromPinch: true,
            };
            overlay.classList.add('is-zoom-panning');
        }
        requestLightboxQualityUpgradeNow();
        applyLightboxZoomState(true);
        showLightboxHud();
    }

    /**
     * Reconcile the Smart source link without replacing an unchanged glass layer.
     * @param {HTMLElement} card Authorized photo metadata with optional source-gallery fields.
     * @returns {void} Reuses the link across slides, updates changed sources or hides absent metadata.
     */
    function updateLightboxSourceGallery(card) {
        if (!(sourceGallery instanceof HTMLElement)) return;
        const sourceTitle = (card.dataset.sourceGalleryTitle || '').trim();
        const breadcrumb = (card.dataset.sourceGalleryBreadcrumb || sourceTitle).trim();
        const url = (card.dataset.sourceGalleryUrl || '').trim();
        if (sourceTitle === '' || url === '') {
            if (sourceGallery.hasChildNodes()) sourceGallery.replaceChildren();
            if (!sourceGallery.hidden) sourceGallery.hidden = true;
            return;
        }
        let link = sourceGallery.querySelector('a');
        let path = link?.querySelector('.lightbox-source-gallery-path');
        if (!(link instanceof HTMLAnchorElement) || !(path instanceof HTMLElement)) {
            link = document.createElement('a');
            const icon = document.createElement('span');
            icon.className = 'lightbox-source-gallery-icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = '📁';
            path = document.createElement('span');
            path.className = 'lightbox-source-gallery-path';
            const open = document.createElement('span');
            open.className = 'lightbox-source-gallery-open';
            open.setAttribute('aria-hidden', 'true');
            open.textContent = '↗';
            link.append(icon, path, open);
            sourceGallery.replaceChildren(link);
        }
        const label = (sourceGallery.dataset.sourceGalleryLabel || 'Source gallery').trim();
        const accessibleName = `${label}: ${breadcrumb}`;
        if (link.getAttribute('href') !== url) link.setAttribute('href', url);
        if (link.title !== breadcrumb) link.title = breadcrumb;
        if (link.getAttribute('aria-label') !== accessibleName) {
            link.setAttribute('aria-label', accessibleName);
        }
        if (path.textContent !== breadcrumb) path.textContent = breadcrumb;
        if (sourceGallery.hidden) sourceGallery.hidden = false;
    }

    /**
     * Resolve the live viewer mode and render the committed image's plain-text overlay.
     * The committed identity owns the caption while a different target is pending.
     * @returns {void} Updates the photo overlay and the full description in viewer Help.
     */
    function updateLightboxDescriptionOverlay() {
        const photo = displayedLightboxPhoto;
        const card = photo?.card;
        const hasCurrentPhoto = ownsDisplayedLightboxPhoto(photo);
        overlay.querySelectorAll('[data-lightbox-description-edit]').forEach((button) => {
            const editingAllowed = hasCurrentPhoto
                && card.dataset.descriptionEditEnabled === '1'
                && !lightboxSlideshowActive
                && !overlay.classList.contains('is-presentation-exclusive');
            button.hidden = !editingAllowed;
            button.disabled = !editingAllowed;
        });
        const descriptionText = hasCurrentPhoto ? (card.dataset.description || '').trim() : '';
        if (lightboxHelpDescriptionText instanceof HTMLElement
            && lightboxHelpDescriptionText.textContent !== descriptionText) {
            lightboxHelpDescriptionText.textContent = descriptionText;
        }
        if (lightboxHelpDescription instanceof HTMLElement) {
            lightboxHelpDescription.hidden = descriptionText === '';
        }
        if (descriptionText === '' || lightboxHelpPanel?.hidden === false) {
            renderPhotoDescriptionOverlay(descriptionOverlay, '', {}, 'none');
            stageLink?.removeAttribute('aria-describedby');
            return;
        }
        let config = {};
        try {
            const parsed = card.dataset.descriptionOverlay
                ? JSON.parse(card.dataset.descriptionOverlay)
                : {
                    ...JSON.parse(lightboxConfig?.dataset.descriptionOverlayDefaults || '{}'),
                    ...JSON.parse(card.dataset.descriptionOverlayOverride || '{}'),
                };
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) config = parsed;
        } catch {
            // Invalid or legacy markup safely retains the disabled default.
        }
        const fullscreen = overlay.classList.contains('is-fullscreen') || mobileFullscreenRequested;
        const mode = lightboxSlideshowActive ? 'slideshow' : fullscreen ? 'fullscreen' : 'lightbox';
        renderPhotoDescriptionOverlay(descriptionOverlay, descriptionText, config, mode);
        if (descriptionOverlay?.hidden === false && lightboxHelpDescriptionText?.id) {
            stageLink?.setAttribute('aria-describedby', lightboxHelpDescriptionText.id);
        } else {
            stageLink?.removeAttribute('aria-describedby');
        }
    }

    /** Open the compact source-description editor for the committed photo.
     * @param {HTMLElement|null} trigger The clicked pencil control, when available.
     * @returns {void} Opens the native dialog without changing viewer ownership.
     */
    function openLightboxDescriptionEditor(trigger = null) {
        const photo = displayedLightboxPhoto;
        const card = photo?.card;
        if (!(descriptionEditDialog instanceof HTMLDialogElement)
            || !(descriptionEditField instanceof HTMLTextAreaElement)
            || !ownsDisplayedLightboxPhoto(photo)
            || card.dataset.descriptionEditEnabled !== '1'
            || lightboxSlideshowActive || descriptionEditDialog.open) return;
        if (lightboxNavigation.phase === 'failed' || !ownsDisplayedLightboxNavigation(photo)) {
            restoreDisplayedLightboxNavigation();
        }
        const smartQueryRoot = card.closest('[data-smart-gallery-query]');
        if (smartQueryRoot instanceof HTMLElement) {
            card.dataset.smartGalleryId = smartQueryRoot.dataset.smartGalleryId || '';
        }
        const editorTrigger = trigger instanceof HTMLElement
            ? trigger : (document.activeElement instanceof HTMLElement ? document.activeElement : null);
        editorTrigger?.setAttribute('aria-expanded', 'true');
        descriptionEditIdentity = {
            imageId: card.dataset.imageId || '',
            sourceGalleryId: card.dataset.sourceGalleryId || card.dataset.galleryId || '',
            revision: card.dataset.descriptionRevision || '',
            sourceDescription: card.dataset.sourceDescription || '',
            editUrl: card.dataset.descriptionEditUrl || '',
            smartGalleryId: card.dataset.smartGalleryId || '',
            galleryViewUrl: lightboxReturnUrl,
            csrfToken: descriptionEditDialog.dataset.descriptionEditCsrf || '',
            trigger: editorTrigger,
        };
        descriptionEditGeneration += 1;
        descriptionEditField.value = card.dataset.sourceDescription || '';
        descriptionEditField.dataset.initialValue = descriptionEditField.value;
        if (descriptionEditStatus instanceof HTMLElement) {
            descriptionEditStatus.textContent = '';
            descriptionEditStatus.hidden = true;
        }
        if (descriptionEditSave instanceof HTMLButtonElement) {
            descriptionEditSave.disabled = false;
            descriptionEditSave.setAttribute('aria-busy', 'false');
            if (descriptionEditSaveLabel instanceof HTMLElement) {
                descriptionEditSaveLabel.textContent = i18n('lightbox.description_save', 'Save');
            }
        }
        if (descriptionEditCancel instanceof HTMLButtonElement) {
            descriptionEditCancel.disabled = false;
        }
        descriptionEditDialog.showModal();
        positionLightboxDescriptionDialog();
        descriptionEditField.focus({preventScroll: true});
    }

    /** Keep the compact editor next to its invoking control after viewport changes.
     * @returns {void} Clamps the open native dialog inside the visible viewport.
     */
    function positionLightboxDescriptionDialog() {
        if (!(descriptionEditDialog instanceof HTMLDialogElement)
            || !descriptionEditDialog.open) return;
        const identity = descriptionEditIdentity;
        const trigger = visibleLightboxDescriptionTrigger(identity?.trigger);
        if (identity && trigger && identity.trigger !== trigger) {
            identity.trigger?.setAttribute('aria-expanded', 'false');
            trigger.setAttribute('aria-expanded', 'true');
            identity.trigger = trigger;
        }
        const triggerBounds = trigger instanceof HTMLElement
            ? trigger.getBoundingClientRect() : null;
        const dialogBounds = descriptionEditDialog.getBoundingClientRect();
        const viewportWidth = document.documentElement.clientWidth || window.innerWidth;
        const viewportHeight = document.documentElement.clientHeight || window.innerHeight;
        const margin = Number.parseFloat(
            window.getComputedStyle(descriptionEditDialog).paddingLeft,
        ) || 0;
        let left = triggerBounds
            ? (triggerBounds.left + triggerBounds.width / 2 > viewportWidth / 2
                ? triggerBounds.right - dialogBounds.width : triggerBounds.left)
            : (viewportWidth - dialogBounds.width) / 2;
        let top = triggerBounds
            ? triggerBounds.bottom + margin : (viewportHeight - dialogBounds.height) / 2;
        if (top + dialogBounds.height > viewportHeight - margin && triggerBounds) {
            top = triggerBounds.top - dialogBounds.height - margin;
        }
        left = Math.max(margin, Math.min(left, viewportWidth - dialogBounds.width - margin));
        top = Math.max(margin, Math.min(top, viewportHeight - dialogBounds.height - margin));
        descriptionEditDialog.style.left = `${left}px`;
        descriptionEditDialog.style.top = `${top}px`;
    }

    /** Resolve the visible editor action while preserving the admitted photo identity.
     * @param {HTMLElement|null} preferred Previously invoked pencil control.
     * @returns {HTMLElement|null} A visible enabled pencil, or null when none is available.
     */
    function visibleLightboxDescriptionTrigger(preferred = null) {
        const candidates = [];
        if (preferred instanceof HTMLElement) candidates.push(preferred);
        overlay.querySelectorAll('[data-lightbox-description-edit]').forEach((button) => {
            if (button instanceof HTMLElement && !candidates.includes(button)) {
                candidates.push(button);
            }
        });
        for (const candidate of candidates) {
            if (candidate.hidden || candidate.disabled || !candidate.isConnected) continue;
            const rect = candidate.getBoundingClientRect();
            if (rect.width > 0 && rect.height > 0) return candidate;
        }
        return null;
    }

    /** Update all cached metadata for one physical source photo after confirmation.
     * @param {string} sourceGalleryId Physical source gallery identity.
     * @param {string} imageId Stable physical image identity.
     * @param {string} description Canonical source description.
     * @param {string} revision Server-confirmed revision token.
     * @returns {void} Reconciles only description fields for the exact photo identity.
     */
    function applyConfirmedDescription(sourceGalleryId, imageId, description, revision) {
        const key = `${sourceGalleryId}:${imageId}`;
        const previous = acceptedDescriptions.get(key);
        if (previous?.revision !== revision) descriptionMutationEpoch += 1;
        acceptedDescriptions.delete(key);
        acceptedDescriptions.set(key, {
            description, revision, epoch: descriptionMutationEpoch,
        });
        while (acceptedDescriptions.size > LIGHTBOX_DESCRIPTION_ACCEPTED_CACHE_LIMIT) {
            acceptedDescriptions.delete(acceptedDescriptions.keys().next().value);
        }
        const update = (card) => {
            if (!(card instanceof HTMLElement)
                || card.dataset.imageId !== imageId
                || (card.dataset.sourceGalleryId || card.dataset.galleryId || '') !== sourceGalleryId) return;
            card.dataset.sourceDescription = description;
            card.dataset.descriptionRevision = revision;
            if ((card.dataset.descriptionSource || 'source') === 'source') {
                card.dataset.description = description;
            }
        };
        cards.forEach(update);
        update(displayedLightboxPhoto?.card);
        if (retainedDescriptionPhoto?.imageId === imageId
            && retainedDescriptionPhoto.sourceGalleryId === sourceGalleryId) {
            update(retainedDescriptionPhoto.card);
        }
        document.querySelectorAll('[data-image-id][data-source-description]').forEach(update);
        if (overlay.dataset.currentImageId === imageId
            && overlay.dataset.currentSourceGalleryId === sourceGalleryId) {
            updateLightboxDescriptionOverlay();
        }
    }

    /** Save only the active photo's canonical description.
     * @returns {Promise<void>} Persists the description and applies the acknowledged identity-scoped update.
     */
    async function saveLightboxDescription() {
        if (descriptionEditPending || !(descriptionEditIdentity)
            || !(descriptionEditField instanceof HTMLTextAreaElement)
            || !(descriptionEditSave instanceof HTMLButtonElement)) return;
        const identity = descriptionEditIdentity;
        const generation = descriptionEditGeneration;
        const endpoint = identity.editUrl;
        const sourceDescription = descriptionEditField.value;
        if (!endpoint || !identity.imageId || !identity.sourceGalleryId) {
            if (descriptionEditStatus instanceof HTMLElement) {
                descriptionEditStatus.textContent = i18n('lightbox.description_save_failed', 'The description could not be saved. Try again.');
                descriptionEditStatus.dataset.uiState = 'error';
                descriptionEditStatus.hidden = false;
                positionLightboxDescriptionDialog();
            }
            return;
        }
        if (sourceDescription === identity.sourceDescription) {
            descriptionEditDialog.close();
            return;
        }
        if (descriptionReceipt instanceof HTMLElement) {
            descriptionReceipt.dataset.uiState = 'info';
            descriptionReceipt.textContent = '';
        }
        descriptionEditPending = true;
        descriptionEditField.readOnly = true;
        descriptionEditSave.disabled = true;
        descriptionEditSave.setAttribute('aria-busy', 'true');
        if (descriptionEditSaveLabel instanceof HTMLElement) {
            descriptionEditSaveLabel.textContent = i18n('lightbox.description_saving', 'Saving…');
        }
        if (descriptionEditCancel instanceof HTMLButtonElement) {
            descriptionEditCancel.disabled = true;
        }
        if (descriptionEditStatus instanceof HTMLElement) {
            descriptionEditStatus.textContent = i18n('lightbox.description_saving', 'Saving…');
            descriptionEditStatus.dataset.uiState = 'saving';
            descriptionEditStatus.hidden = false;
        }
        positionLightboxDescriptionDialog();
        const body = new FormData();
        body.set('ajax', '1');
        body.set('action', 'description_only');
        body.set('image_id', identity.imageId);
        body.set('source_gallery_id', identity.sourceGalleryId);
        body.set('csrf_token', identity.csrfToken);
        body.set('description_revision', identity.revision);
        body.set('description', sourceDescription);
        if (identity.smartGalleryId) {
            body.set('smart_gallery_id', identity.smartGalleryId);
        }
        try {
            const response = await fetch(endpoint, {
                method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json'}, body,
            });
            let payload = null;
            try { payload = await response.json(); } catch { payload = null; }
            const saved = payload?.image && Number(payload.image.id) === Number(identity.imageId)
                && Number(payload.image.gallery_id) === Number(identity.sourceGalleryId)
                && typeof payload.image.source_description === 'string'
                && typeof payload.image.description_revision === 'string';
            if (response.status === 409 && payload?.error_code === 'description_conflict'
                && saved) {
                const current = payload.image;
                applyConfirmedDescription(identity.sourceGalleryId, identity.imageId,
                    current.source_description, current.description_revision);
                identity.revision = current.description_revision;
                identity.sourceDescription = current.source_description;
                if (descriptionEditField instanceof HTMLTextAreaElement) {
                    descriptionEditField.dataset.initialValue = current.source_description;
                }
                if (descriptionEditStatus instanceof HTMLElement) {
                    descriptionEditStatus.textContent = i18n('lightbox.description_conflict', 'This description changed elsewhere. Your text is preserved. Save again to replace it.');
                    descriptionEditStatus.dataset.uiState = 'decision';
                    descriptionEditStatus.hidden = false;
                    positionLightboxDescriptionDialog();
                }
                return;
            }
            if (response.status >= 400 && response.status < 500 && payload?.ok === false) {
                if (generation === descriptionEditGeneration && descriptionEditStatus instanceof HTMLElement) {
                    descriptionEditStatus.textContent = i18n('lightbox.description_save_failed', 'The description could not be saved. Try again.');
                    descriptionEditStatus.dataset.uiState = 'error';
                    descriptionEditStatus.hidden = false;
                    positionLightboxDescriptionDialog();
                }
                return;
            }
            if (!response.ok || !saved || payload?.ok === false) {
                throw new Error('description_save_rejected');
            }
            const canonical = payload.image;
            document.dispatchEvent(new CustomEvent('php-gallery:image-saved', {
                detail: {
                    image: canonical,
                    reconcile: payload.reconcile || {description_only: true,
                        membership_may_change: true, ordering_may_change: false,
                        card_refresh_required: true},
                    result: payload,
                    source: 'viewer-description',
                    galleryViewUrl: identity.galleryViewUrl,
                },
            }));
            if (generation === descriptionEditGeneration && descriptionEditDialog.open) {
                descriptionEditDialog.close('saved');
                if (descriptionReceipt instanceof HTMLElement) {
                    descriptionReceipt.dataset.uiState = 'saved';
                    descriptionReceipt.textContent = i18n('lightbox.description_saved', 'Description saved.');
                }
            }
        } catch {
            if (generation === descriptionEditGeneration
                && descriptionEditStatus instanceof HTMLElement) {
                descriptionEditStatus.textContent = i18n('admin.gallery_editor.save_unconfirmed', 'The server did not confirm whether the photo changes were saved. Keep this editor open and verify the photo before retrying.');
                descriptionEditStatus.dataset.uiState = 'uncertain';
                descriptionEditStatus.hidden = false;
                positionLightboxDescriptionDialog();
            }
        } finally {
            descriptionEditPending = false;
            if (descriptionEditField instanceof HTMLTextAreaElement) {
                descriptionEditField.readOnly = false;
            }
            if (generation === descriptionEditGeneration && descriptionEditSave instanceof HTMLButtonElement) {
                descriptionEditSave.disabled = false;
                descriptionEditSave.setAttribute('aria-busy', 'false');
                if (descriptionEditSaveLabel instanceof HTMLElement) {
                    descriptionEditSaveLabel.textContent = i18n('lightbox.description_save', 'Save');
                }
            }
            if (generation === descriptionEditGeneration && descriptionEditCancel instanceof HTMLButtonElement) {
                descriptionEditCancel.disabled = false;
            }
        }
    }

    overlay.addEventListener('click', /** Open or dismiss the compact viewer editor.
     * @param {MouseEvent} event Delegated lightbox action click.
     * @returns {void} Routes the clicked editor control without affecting image gestures.
     */ (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const editTrigger = target?.closest('[data-lightbox-description-edit]');
        if (editTrigger instanceof HTMLElement) {
            openLightboxDescriptionEditor(editTrigger);
            return;
        }
        if (target?.closest('[data-lightbox-description-cancel]')) {
            if (descriptionEditPending) return;
            descriptionEditDialog?.close('cancel');
        }
    }, {signal: controller.signal});
    descriptionEditForm?.addEventListener('submit', /** Persist the textarea value only.
     * @param {SubmitEvent} event Native description form submission.
     * @returns {void} Prevents navigation and starts the narrow mutation.
     */ (event) => {
        event.preventDefault();
        void saveLightboxDescription();
    }, {signal: controller.signal});
    descriptionEditDialog?.addEventListener('cancel', /** Keep a dirty editor open on accidental Escape.
     * @param {Event} event Native dialog cancel request, including Escape.
     * @returns {void} Allows clean dismissal and prevents dirty dismissal.
     */ (event) => {
        const dirty = descriptionEditField instanceof HTMLTextAreaElement
            && descriptionEditField.value !== descriptionEditField.dataset.initialValue;
        if (descriptionEditPending) {
            event.preventDefault();
        } else if (dirty) {
            event.preventDefault();
            if (descriptionEditStatus instanceof HTMLElement) {
                const state = descriptionEditStatus.dataset.uiState;
                if (!['decision', 'uncertain'].includes(state || '')) {
                    descriptionEditStatus.textContent = i18n('lightbox.description_unsaved', 'Unsaved description. Save or choose Cancel to discard it.');
                    descriptionEditStatus.dataset.uiState = 'unsaved';
                    descriptionEditStatus.hidden = false;
                }
                positionLightboxDescriptionDialog();
            }
        }
    }, {signal: controller.signal});
    descriptionEditDialog?.addEventListener('close', () => {
        const identity = descriptionEditIdentity;
        const priorTrigger = identity?.trigger;
        const trigger = visibleLightboxDescriptionTrigger(priorTrigger);
        priorTrigger?.setAttribute('aria-expanded', 'false');
        trigger?.setAttribute('aria-expanded', 'false');
        descriptionEditIdentity = null;
        if (descriptionEditStatus instanceof HTMLElement) {
            descriptionEditStatus.textContent = '';
            descriptionEditStatus.hidden = true;
        }
        if (!overlay.hidden && identity
            && image?.dataset.lightboxImageId === identity.imageId
            && trigger?.isConnected) {
            trigger.focus({preventScroll: true});
        }
    }, {signal: controller.signal});
    document.addEventListener('php-gallery:image-saved', /** Merge a confirmed canonical photo description.
     * @param {CustomEvent} event Confirmed image save emitted by either editor surface.
     * @returns {void} Updates only the exact physical image/source gallery cache identity.
     */ (event) => {
        const detail = event.detail || {};
        const savedImage = detail.image || {};
        const imageId = String(savedImage.id || '');
        const sourceGalleryId = String(savedImage.gallery_id || '');
        const description = typeof savedImage.source_description === 'string'
            ? savedImage.source_description : null;
        const revision = String(savedImage.description_revision || '');
        if (!imageId || !sourceGalleryId || description === null || !revision) return;
        const reconcile = detail.reconcile || detail.result?.reconcile || {};
        const savedSmartContext = (Array.isArray(detail.result?.contexts)
            ? detail.result.contexts : []).find((context) => context?.type === 'smart_gallery');
        const activeCard = displayedLightboxPhoto?.card;
        const activeSmartId = activeCard?.dataset?.smartGalleryId
            || activeCard?.closest?.('[data-smart-gallery-query]')?.dataset.smartGalleryId
            || '';
        if (reconcile.membership_may_change === true
            && savedSmartContext
            && String(savedSmartContext.smart_gallery_id || '') === String(activeSmartId)
            && overlay.dataset.currentImageId === imageId
            && overlay.dataset.currentSourceGalleryId === sourceGalleryId
            && !lightboxSlideshowActive
            && image?.dataset.lightboxImageId === imageId
            && activeCard instanceof HTMLElement
            && activeCard.dataset.imageId === imageId) {
            pendingDescriptionMembership = {
                imageId,
                sourceGalleryId,
                card: activeCard,
                originalIndex: displayedLightboxPhoto.index,
            };
        }
        applyConfirmedDescription(sourceGalleryId, imageId, description, revision);
    }, {signal: controller.signal});

    /**
     * Open the lightbox at a specific index.
     *
     * @param {number} index Zero-based image index.
     * @param {LightboxOpenOptions} options Navigation ownership, media and HUD preferences.
     * @return {void} Opens the selected card or resumes its sparse-metadata transaction.
     */
    function openAt(index, options = {}) {
        retainedDescriptionPhoto = null;
        pendingDescriptionMembership = null;
        if (lightboxPresentationIntro && index !== 0) {
            cancelLightboxPresentationIntro();
        }
        // Keyboard, strip, slideshow, and direct-card navigation supersede a pending popup selection.
        if (options.mapPhotoNavigation !== mapPhotoNavigationController) {
            cancelMapPhotoNavigation();
        }
        if (cards.length === 0) {
            options.preparedPhoto?.release();
            return;
        }
        if (lightboxBenchmarkDiagnosticsEnabled) {
            lightboxBenchmarkDiagnosticsState.navigationCalls += 1;
            if (overlay.hidden) {
                lightboxBenchmarkDiagnosticsState.openCalls += 1;
            }
            recordLightboxBenchmarkEvent(overlay.hidden ? 'open' : 'navigate', {
                requested_index: index,
                current_index: lightboxNavigation.index,
                cards_loaded: cards.reduce((count, card) => count + (card ? 1 : 0), 0),
            });
        }
        const revealHud = options.revealHud !== false;
        const forceImmediateSwap = options.forceImmediateSwap === true;
        const preserveMapSplit = options.preserveMapSplit === true;
        // Invalidate the automatic timer now. A direct step can attach its
        // foreground consumer to the same URL before releasing the old one.
        const slideshowLookahead = lightboxSlideshowPreloadController;
        lightboxSlideshowPreloadController = null;
        if (lightboxSlideshowPreparedPhoto === options.preparedPhoto) {
            lightboxSlideshowPreparedPhoto = null;
        }
        clearLightboxSlideshowTimer();
        const normalizedIndex = ((index % cards.length) + cards.length) % cards.length;
        const previousTransitionTarget = lightboxTransitionTargetsStage ? image : transitionImage;
        const interruptsPreviewFade = previousTransitionTarget?.dataset.lightboxFullSource === '0';
        const requestedResumeToken = Number.parseInt(String(options.navigationIntentToken || ''), 10);
        const resumesCurrentNavigation = Number.isInteger(requestedResumeToken)
            && isCurrentLightboxImageRequest(normalizedIndex, requestedResumeToken);
        if (!resumesCurrentNavigation) {
            const direction = options.direction || lightboxRelativeOffset(normalizedIndex, lightboxNavigation.index);
            if (direction) lightboxPreloadDirection = Math.sign(direction);
        }
        preloadAdjacentImages(normalizedIndex, false, true);
        // Reconcile running originals before begin() aborts the retiring foreground.
        // On sparse resume the exact authorized URL may only now be available.
        const releaseOriginalBridge = isManualLightboxFullscreen() && !lightboxSlideshowActive
            && !options.automatic && !overlay.hidden && !document.hidden
            ? prioritizeLightboxManualOriginal(normalizedIndex) : lightboxResources.prioritizeManualOriginal('');
        // Every navigation intent owns a token before sparse metadata or image work begins.
        const imageToken = resumesCurrentNavigation
            ? requestedResumeToken
            : beginLightboxNavigationTransaction(normalizedIndex, String(cards[normalizedIndex]?.dataset.imageId || ''),
                !options.automatic && !forceImmediateSwap);
        if (imageToken < 0) {
            releaseOriginalBridge?.();
            slideshowLookahead?.abort();
            options.preparedPhoto?.release();
            return;
        }
        lightboxAutomaticNavigationToken = options.automatic ? imageToken : null;
        // Variable `card` stores this steps working value.
        const card = cards[normalizedIndex];
        if (card && !lightboxNavigation.bindImageId(normalizedIndex, imageToken, String(card.dataset.imageId || ''))) {
            releaseOriginalBridge?.();
            slideshowLookahead?.abort();
            options.preparedPhoto?.release();
            finalizeLightboxNavigationTransaction(normalizedIndex, imageToken, false, 'metadata-target-mismatch');
            return;
        }
        const isInitialPhotoOpen = overlay.hidden || !lightboxResources.sourceFor(image) || overlay.classList.contains('is-initial-loading');
        if (isInitialPhotoOpen) {
            showInitialLightboxLoader(normalizedIndex, estimateInitialLightboxProgress(normalizedIndex));
        }
        if (!card) {
            releaseOriginalBridge?.();
            slideshowLookahead?.abort();
            options.preparedPhoto?.release();
            preloadAdjacentImages(normalizedIndex, false);
            markLightboxNavigationDiagnostic(normalizedIndex, imageToken, 'metadata');
            if (!isInitialPhotoOpen) {
                scheduleLightboxNavigationPending(normalizedIndex, imageToken, '');
            }
            fetchLightboxWindowAround(normalizedIndex).then((loaded) => {
                if (!isCurrentLightboxImageRequest(normalizedIndex, imageToken)) {
                    return;
                }
                if (!loaded || !(cards[normalizedIndex] instanceof HTMLElement)) {
                    finalizeLightboxNavigationTransaction(normalizedIndex, imageToken, false, 'metadata');
                    return;
                }
                openAt(normalizedIndex, {...options, preparedPhoto: null, navigationIntentToken: imageToken});
            }).catch(() => {
                finalizeLightboxNavigationTransaction(normalizedIndex, imageToken, false, 'metadata-rejected');
            });
            return;
        }
        startGalleryDevModeMonitoring();
        if (!isInitialPhotoOpen) {
            hideInitialLightboxLoader();
        }
        hideLightboxHelpPanel();
        markLightboxNavigationDiagnostic(normalizedIndex, imageToken, 'source-selection');
        const preferFull = lightboxNeedsFullSource();
        lightboxNavigationRequiresFull = preferFull;
        const previewSrc = lightboxPreviewSource(card);
        const {primary, full} = selectLightboxSources({
            previewSrc, fullSrc: card.dataset.fullSrc, preferFull,
        });
        const altText = card.dataset.title || '';
        const shouldShowImmediately = isInitialPhotoOpen;
        const shouldSwapImmediately = forceImmediateSwap || shouldShowImmediately;
        if (!shouldShowImmediately && !options.preparedPhoto) {
            scheduleLightboxNavigationPending(normalizedIndex, imageToken, primary);
        }
        const recoverWithPreview = preferFull && !lightboxSlideshowActive && !lightboxPresentationIntro;
        const originalPending = Boolean(full) && primary === full && !isLightboxSourceDecoded(full);
        const trackOriginal = recoverWithPreview && isManualLightboxFullscreen() && originalPending;
        const showReadyPreview = recoverWithPreview && !isInitialPhotoOpen && !options.preparedPhoto
            && originalPending && previewSrc !== full && isLightboxSourceDecoded(previewSrc);
        if (trackOriginal) {
            setLightboxQualityProgress(0, 0);
            setLightboxQualityLoading(true);
        }
        let initialMainPromise = null;
        let presentationFailureReason = 'presentation-false';
        try {
            const preparation = {
                signal: lightboxNavigation.signal,
                telemetryIndex: normalizedIndex,
                telemetryToken: imageToken,
                recoverWithPreview,
                onProgress: trackOriginal ? (loaded, total) => {
                    if (isCurrentLightboxImageRequest(normalizedIndex, imageToken)) {
                        setLightboxQualityProgress(loaded, total);
                    }
                } : undefined,
            };
            const presentation = {
                card,
                immediate: shouldSwapImmediately,
                automatic: options.automatic === true,
                fullSource: primary === full,
                interruptsPreviewFade,
                onCommit: () => commitLightboxCardMetadata(
                    card, normalizedIndex, preserveMapSplit, options.telemetryTrigger || 'unknown',
                ),
            };
            initialMainPromise = showReadyPreview
                ? presentLightboxPreviewAndOriginal(
                    normalizedIndex, imageToken, previewSrc, full, altText, preparation, presentation,
                )
                : prepareLightboxTarget(card, preferFull, preparation, options.preparedPhoto)
                    .then(prepared => prepared ? presentLightboxPreparedTarget(
                        normalizedIndex, imageToken, prepared, altText, presentation,
                    ) : false);
        } catch (error) {
            options.preparedPhoto?.release();
            presentationFailureReason = lightboxNavigationExceptionReason('source-setup', error);
            markLightboxNavigationDiagnostic(normalizedIndex, imageToken, 'setup-failed', presentationFailureReason);
            initialMainPromise = Promise.resolve(false);
        } finally {
            releaseOriginalBridge?.();
            slideshowLookahead?.abort();
        }
        Promise.resolve(initialMainPromise)
            .then((wasDisplayed) => finalizeLightboxNavigationTransaction(
                normalizedIndex,
                imageToken,
                Boolean(wasDisplayed),
                presentationFailureReason,
            ))
            .catch((error) => {
                finalizeLightboxNavigationTransaction(
                    normalizedIndex,
                    imageToken,
                    false,
                    lightboxNavigationExceptionReason('presentation-rejected', error),
                );
            });
        // The foreground owns the requested URL before obsolete queue consumers are released.
        preloadAdjacentImages(normalizedIndex, false);
        overlay.hidden = false;
        openPublicModal(overlay, card);
        document.documentElement.classList.add('has-lightbox');
        document.body.classList.add('has-lightbox');
        if (isMobileTouchDevice && !isLightboxFullscreen()) {
            enterMobileLightboxFullscreen();
        }
        updateLightboxViewportMode();
        if (revealHud && (!lightboxSlideshowActive || !resumesCurrentNavigation)) {
            showLightboxHud();
        }
    }

    /**
     * Publish route, photo identity and related controls at the same commit as the image.
     * @param {HTMLElement} card Authorized metadata for the image just installed.
     * @param {number} normalizedIndex Canonical index of the installed photo.
     * @param {boolean} preserveMapSplit Whether map selection owns the existing split.
     * @param {string} trigger Navigation trigger to report after successful display.
     * @returns {void} Updates photo-specific UI without changing the displayed source.
     */
    function commitLightboxCardMetadata(card, normalizedIndex, preserveMapSplit, trigger) {
        const previous = displayedLightboxPhoto;
        const samePhoto = previous && previous.card.dataset.imageId === card.dataset.imageId
            && (previous.card.dataset.sourceGalleryId || previous.card.dataset.galleryId)
                === (card.dataset.sourceGalleryId || card.dataset.galleryId);
        displayedLightboxPhoto = {
            index: normalizedIndex, card, trigger: samePhoto ? previous.trigger : trigger,
            reported: Boolean(samePhoto && previous.reported),
        };
        // pageUrl stores state or configuration for the gallery front-end flow.
        const photoRoute = lightboxCardPageUrl(card);
        const pageUrl = photoRoute ? lightboxContextUrl(photoRoute) : '';
        // galleryUrl stores the page that should be restored when the lightbox closes.
        // Prefer the current browser URL when the visitor opens a photo from a
        // paginated gallery page, because the server-rendered fallback points to
        // the base gallery URL and intentionally has no active pagination state.
        const galleryUrl = window.location.href;
        const returnRoute = card.dataset.galleryUrl || card.dataset.sourceGalleryUrl
            || lightboxConfig?.dataset.lightboxGalleryUrl;
        const fallbackGalleryUrl = returnRoute ? lightboxContextUrl(returnRoute) : galleryUrl;
        if (!lightboxHistoryActive) {
            lightboxReturnUrl = pageUrl && urlsMatch(galleryUrl, pageUrl) ? fallbackGalleryUrl : galleryUrl;
            lightboxHistoryActive = true;
        }
        // A resolved short presentation owns its root address throughout
        // playback; copying the location must retain the stored snapshot.
        if (pageUrl && !document.querySelector('meta[name="gallery-presentation"]')
            && window.history && window.history.replaceState) {
            window.history.replaceState({lightbox: true}, '', pageUrl);
            syncPublicHeaderRoute();
        }
        const titleText = (card.dataset.title || '').trim();
        title.textContent = titleText;
        title.hidden = titleText === '';
        updateLightboxSourceGallery(card);
        updateLightboxCounters(`${normalizedIndex + 1} / ${cards.length}`);
        overlay.dataset.currentImageId = card.dataset.imageId || '';
        overlay.dataset.currentSourceGalleryId = card.dataset.sourceGalleryId
            || card.dataset.galleryId || '';
        overlay.dataset.currentTitle = card.dataset.title || '';
        overlay.dataset.currentQuickTagEnabled = card.dataset.quickTagEnabled || '0';
        overlay.dataset.currentQuickPhotoTags = card.dataset.quickPhotoTags || '[]';
        overlay.dispatchEvent(new CustomEvent('quickPhotoTagActiveImageChanged', {
            bubbles: true,
            detail: {
                imageId: Number(overlay.dataset.currentImageId || 0),
                sourceGalleryId: Number(overlay.dataset.currentSourceGalleryId || 0),
                quickTagEnabled: card.dataset.quickTagEnabled === '1',
                quickPhotoTags: card.dataset.quickPhotoTags || '[]',
                slideshow: lightboxSlideshowActive,
                presentation: overlay.classList.contains('is-presentation-exclusive')
                    || overlay.classList.contains('is-presentation-intro')
                    || overlay.classList.contains('is-presentation-launch'),
            },
        }));
        syncLightboxVote(card, lightboxVotePanel);
        const mapPoint = lightboxMapPointForCard(card);
        syncLightboxMapControls(mapPoint);
        updateLightboxDescriptionOverlay();
        syncPictureStrip(normalizedIndex);
        if (lightboxMapSplit && (lightboxMapSplitOpening || !lightboxMapSplit.hidden) && !preserveMapSplit) {
            if (!sharedLightboxMapUiAvailable() || !isLightboxFullscreen()) {
                closeLightboxMapSplit();
            } else if (mapPoint) {
                openLightboxPhotoMapSplit(mapPoint, currentLightboxMapTitle(card, i18n('lightbox.map', 'Map')));
            } else if (hasLightboxGalleryMapPayload()) {
                openLightboxGalleryMapSplit(currentLightboxMapTitle(card, currentLightboxGalleryMapTitle(i18n('lightbox.map', 'Map'))));
            } else {
                openLightboxMapUnavailable(currentLightboxMapTitle(card, i18n('lightbox.map', 'Map')));
            }
        }
    }

        /**
     * Handles step behavior for the gallery UI.
     *
     * @param {number} offset Relative image offset.
     * @param {Record<string, unknown>} options Navigation and presentation options.
     * @return {void} Opens the previous or next canonical target.
     */
    function step(offset, options = {}) {
        if (cards.length === 0) {
            return;
        }
        // nextIndex stores state or configuration for the gallery front-end flow.
        const retainedIndex = retainedDescriptionPhoto?.originalIndex;
        const rawIndex = Number.isInteger(retainedIndex)
            ? retainedIndex + (offset > 0 ? offset - 1 : offset)
            : lightboxNavigation.index + offset;
        const nextIndex = ((rawIndex % cards.length) + cards.length) % cards.length;
        retainedDescriptionPhoto = null;
        options = {...options, direction: Math.sign(offset)};
        openAt(nextIndex, options);
    }

        /**
     * Synchronize toolbar and fullscreen map controls with the current item.
     *
     * @param {string} mapPoint Serialized EXIF marker payload for the active photo.
     * @returns {void} Hides and disables every unavailable map action.
     */
    function syncLightboxMapControls(mapPoint) {
        const hasMapPoint = String(mapPoint || '').trim() !== '';
        const hasMapFallback = hasLightboxGalleryMapPayload();
        lightboxMapButtons.forEach((button) => {
            if (!(button instanceof HTMLElement)) {
                return;
            }
            const available = hasMapPoint || hasMapFallback;
            button.hidden = !available;
            button.disabled = !available;
            button.setAttribute('aria-disabled', available ? 'false' : 'true');
            button.dataset.mapPoint = hasMapPoint ? mapPoint : '';
        });
    }

        /**
     * Clears any pending automatic slideshow advance.
     *
     * Incrementing the schedule token also invalidates a cycle whose display
     * timer already elapsed but whose full-size preload is still in flight.
         * @returns {void} Cancels and clears the next-slide timer.
     */
    function clearLightboxSlideshowTimer() {
        lightboxSlideshowScheduleToken += 1;
        if (lightboxSlideshowPreparedPhoto) {
            lightboxSlideshowPreparedPhoto.release();
            lightboxSlideshowPreparedPhoto = null;
        }
        if (lightboxSlideshowPendingGeneration !== null) {
            clearLightboxNavigationPending(lightboxSlideshowPendingGeneration);
            lightboxSlideshowPendingGeneration = null;
        }
        if (lightboxSlideshowPreloadController) {
            lightboxSlideshowPreloadController.abort();
            lightboxSlideshowPreloadController = null;
        }
        if (lightboxSlideshowTimer) {
            window.clearTimeout(lightboxSlideshowTimer);
            lightboxSlideshowTimer = null;
        }
    }

        /**
     * Preload and decode the exact full-size source required by one automatic slideshow step.
     *
     * Sparse paginated galleries may not have the next card metadata in memory yet,
     * so the metadata window is filled first. The returned image is detached and
     * decoded, allowing the transition to start without showing a preview or loader.
     *
     * @param {number} index Zero-based slideshow target index.
     * @param {AbortSignal|null} signal Cancellation for this consumer of the shared image preparation.
     * @return {Promise<LightboxPreparedPhoto|null>} Prepared authorized source, or null on failure.
     */
    function prepareLightboxSlideshowImage(index, signal = null) {
        const normalizedIndex = ((index % cards.length) + cards.length) % cards.length;
        const metadataPromise = cards[normalizedIndex]
            ? Promise.resolve(true)
            : fetchLightboxWindowAround(normalizedIndex);
        return metadataPromise.then((loaded) => {
            if (!loaded || controller.signal.aborted || signal?.aborted) {
                return null;
            }
            const card = cards[normalizedIndex];
            if (!(card instanceof HTMLElement)) {
                return null;
            }
            return prepareLightboxTarget(card, true, {signal});
        }).catch(() => null);
    }

        /**
     * Synchronize visible slideshow controls and overlay state.
     * @return {void} Updates existing play buttons and hides speed ranges outside playback.
     */
    function syncLightboxSlideshowControls() {
        overlay.classList.toggle('is-slideshow', lightboxSlideshowActive);
        if (lightboxSlideshowActive) replacePictureStripItems();
        else if (displayedLightboxPhoto) syncPictureStrip(displayedLightboxPhoto.index);
        syncManualLightboxTransitionControl();
        overlay.dispatchEvent(new CustomEvent('quickPhotoTagSlideshowChanged', {
            bubbles: true,
            detail: {active: lightboxSlideshowActive},
        }));
        overlay.dispatchEvent(new CustomEvent('quickPhotoTagActiveImageChanged', {
            bubbles: true,
            detail: {
                imageId: Number(overlay.dataset.currentImageId || 0),
                sourceGalleryId: Number(overlay.dataset.currentSourceGalleryId || 0),
                quickTagEnabled: overlay.dataset.currentQuickTagEnabled === '1',
                quickPhotoTags: overlay.dataset.currentQuickPhotoTags || '[]',
                slideshow: lightboxSlideshowActive,
                presentation: overlay.classList.contains('is-presentation-exclusive')
                    || overlay.classList.contains('is-presentation-intro')
                    || overlay.classList.contains('is-presentation-launch'),
            },
        }));
        if (lightboxSlideshowSpeedControls instanceof HTMLElement) {
            lightboxSlideshowSpeedControls.hidden = !lightboxSlideshowActive;
        }
        overlay.querySelectorAll('[data-lightbox-action="slideshow"]').forEach((button) => {
            if (!(button instanceof HTMLElement)) {
                return;
            }
            button.classList.toggle('is-active', lightboxSlideshowActive);
            button.setAttribute('aria-pressed', lightboxSlideshowActive ? 'true' : 'false');
        });
    }

    /**
     * Apply one native slider input without changing the current image or navigation generation.
     *
     * @param {Event} event Input event from either slideshow speed range.
     * @return {void} Updates its named position and, for interval changes, replaces the pending cycle.
     */
    function updateLightboxSlideshowSpeed(event) {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !lightboxSlideshowActive) {
            return;
        }
        const setting = input.dataset.lightboxSlideshowSpeed;
        if (setting !== 'interval' && setting !== 'transition') {
            return;
        }
        const position = Number(input.value);
        const presets = lightboxSlideshowSpeedPresets[setting];
        if (!Number.isInteger(position) || position < 0 || position >= presets.length) {
            return;
        }
        const options = input.closest('label').querySelectorAll('[data-lightbox-speed-option]');
        options.forEach((option, index) => option.classList.toggle('is-selected', index === position));
        input.setAttribute('aria-valuetext', options[position].textContent.trim());
        if (setting === 'interval' && lightboxSlideshowVisibleDuration !== presets[position]) {
            lightboxSlideshowVisibleDuration = presets[position];
            // Navigation settles after its current blend; it will schedule with the new interval.
            // Never start a second automatic cycle while that presentation is still in flight.
            scheduleLightboxSlideshowNext();
        } else if (setting === 'transition') {
            // Each blend captures its duration once, so an in-flight animation stays unchanged.
            lightboxSlideshowTransitionDuration = presets[position];
        }
        showLightboxHud();
    }

    /**
     * Resume normal HUD inactivity hiding after a slider drag ends, including outside its panel.
     * @return {void} Clears the pointer hold and restarts the existing HUD timer for active playback.
     */
    function finishLightboxSlideshowSpeedPointer() {
        if (!lightboxSlideshowSpeedPointerActive) {
            return;
        }
        lightboxSlideshowSpeedPointerActive = false;
        if (lightboxSlideshowActive && !overlay.hidden) {
            showLightboxHud();
        }
    }

        /**
     * Schedule the next automatic slideshow step after both required gates are ready.
     *
     * The stable display timer and the next full-size image preload begin together.
     * If the image decodes first, it waits for the timer. If the timer expires first,
     * the current photo stays visible until the full image has finished decoding.
     * @return {void} Schedules one slideshow step against the current target index.
     */
    function scheduleLightboxSlideshowNext() {
        clearLightboxSlideshowTimer();
        if (lightboxPresentationIntro) {
            scheduleLightboxPresentationIntro();
            return;
        }
        if (!lightboxSlideshowActive || overlay.hidden || document.hidden
            || lightboxNavigation.phase !== 'displayed') {
            return;
        }
        const fullSrc = displayedLightboxPhoto?.card.dataset.fullSrc;
        if (fullSrc && !lightboxHasReadySource(fullSrc)) {
            void ensureCurrentLightboxFullSource();
            return;
        }
        if (cards.length <= 1) return;
        const scheduledFromIndex = lightboxNavigation.index;
        const scheduledFromGeneration = lightboxNavigation.generation;
        const retainedIndex = retainedDescriptionPhoto?.originalIndex;
        const rawNextIndex = Number.isInteger(retainedIndex)
            ? retainedIndex % cards.length : scheduledFromIndex + 1;
        const nextIndex = ((rawNextIndex % cards.length) + cards.length) % cards.length;
        const scheduleToken = lightboxSlideshowScheduleToken;
        const preloadController = new AbortController();
        lightboxSlideshowPreloadController = preloadController;
        let preparationSettled = false;
        const preparedImagePromise = prepareLightboxSlideshowImage(nextIndex, preloadController.signal).then((prepared) => {
            if (prepared && scheduleToken === lightboxSlideshowScheduleToken
                && isCurrentLightboxImageRequest(scheduledFromIndex, scheduledFromGeneration)) {
                lightboxSlideshowPreparedPhoto = prepared;
            } else if (prepared) {
                prepared.release();
                return null;
            }
            return prepared;
        }).finally(() => {
            preparationSettled = true;
            if (lightboxSlideshowPreloadController === preloadController) {
                lightboxSlideshowPreloadController = null;
            }
        });
        lightboxSlideshowTimer = window.setTimeout(() => {
            lightboxSlideshowTimer = null;
            if (!preparationSettled) {
                lightboxSlideshowPendingGeneration = scheduledFromGeneration;
                scheduleLightboxNavigationPending(scheduledFromIndex, scheduledFromGeneration, '');
            }
            preparedImagePromise.then((prepared) => {
                if (
                    scheduleToken !== lightboxSlideshowScheduleToken
                    || !lightboxSlideshowActive
                    || overlay.hidden
                    || document.hidden
                    || !isCurrentLightboxImageRequest(scheduledFromIndex, scheduledFromGeneration)
                ) {
                    return;
                }
                if (!prepared) {
                    // Keep the displayed frame. A manual Next can advance beyond
                    // this failed target immediately, while Play can retry it.
                    const failedToken = beginLightboxNavigationTransaction(nextIndex);
                    finalizeLightboxNavigationTransaction(nextIndex, failedToken, false, 'slideshow-target');
                    return;
                }
                // Automatic advance must not cut short the inactivity window after real HUD input.
                openAt(nextIndex, {
                    revealHud: false,
                    automatic: true,
                    direction: 1,
                    preparedPhoto: prepared,
                    telemetryTrigger: 'slideshow',
                });
            });
        }, Math.max(0, lightboxSlideshowVisibleDuration - (performance.now() - lightboxStableSince)));
    }

    /**
     * Cancel launch-only black/reveal work on stop, close or manual navigation.
     * @returns {void} Release animation and restore the normal photo stage.
     */
    function cancelLightboxPresentationIntro() {
        lightboxPresentationIntro?.animation?.cancel();
        lightboxPresentationIntro?.cover?.remove();
        lightboxPresentationIntro = null;
        overlay.classList.remove('is-presentation-intro', 'is-presentation-launch');
        const consent = overlay.querySelector('[data-presentation-consent]');
        if (consent) consent.hidden = true;
    }

    /**
     * Reveal the decoded first photo once requested playback has settled.
     * @returns {void} Fade only this launch, then resume the existing scheduler.
     */
    function revealLightboxPresentation() {
        const intro = lightboxPresentationIntro;
        if (!intro || overlay.hidden) return;
        intro.phase = 'revealing';
        const consent = overlay.querySelector('[data-presentation-consent]');
        if (consent) consent.hidden = true;
        overlay.classList.remove('is-presentation-intro');
        // Reveal under a separate black cover so the prepared photo remains at
        // full opacity. Reduced motion and missing Web Animations reveal immediately.
        const {duration} = selectLightboxTransition({
            duration: lightboxSlideshowTransitionDuration,
            immediate: document.hidden,
            reducedMotion: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        });
        const cover = duration > 0 ? document.createElement('span') : null;
        intro.cover = cover;
        if (cover) {
            cover.className = 'lightbox-presentation-reveal';
            cover.setAttribute('aria-hidden', 'true');
            overlay.append(cover);
        }
        const animation = cover?.animate
            ? cover.animate([{opacity: 1}, {opacity: 0}], {
                duration,
                easing: 'ease-in-out',
                fill: 'forwards',
            }) : null;
        intro.animation = animation;
        const finish = () => {
            if (intro !== lightboxPresentationIntro) return;
            cover?.remove();
            lightboxPresentationIntro = null;
            overlay.classList.remove('is-presentation-launch');
            lightboxStableSince = performance.now();
            reportDisplayedLightboxPhotoOpened();
            scheduleLightboxSlideshowNext();
        };
        void (animation?.finished || Promise.resolve()).then(finish, finish);
    }

    /**
     * Keep black visible while the visitor grants browser activation.
     * @returns {void} Focus the launch confirmation even for exclusive links.
     */
    function showLightboxPresentationConsent() {
        const intro = lightboxPresentationIntro;
        const consent = overlay.querySelector('[data-presentation-consent]');
        if (!intro || !consent || overlay.hidden) return;
        intro.phase = 'consent';
        consent.hidden = false;
        const confirm = consent.querySelector('[data-presentation-confirm]');
        if (confirm) {
            confirm.disabled = false;
            confirm.focus({preventScroll: true});
        }
    }

    /**
     * Request sound and fullscreen in the same trusted confirmation task.
     * @returns {void} Settle both requests before revealing, unless cancelled.
     */
    function confirmLightboxPresentation() {
        const intro = lightboxPresentationIntro;
        if (!intro || intro.phase !== 'consent' || overlay.hidden) return;
        intro.phase = 'checking';
        overlay.querySelector('[data-presentation-confirm]').disabled = true;
        // Call audio first: requesting fullscreen can consume user activation.
        // Neither native request may sit behind await/import/timer work.
        const playback = intro.autoplay
            ? musicPlayer.start(intro.music, !intro.music)
            : Promise.resolve('silent');
        const fullscreen = presentationOptions.fullscreen
            ? enterLightboxFullscreen() : Promise.resolve(true);
        void Promise.all([playback, fullscreen]).then(() => {
            if (intro !== lightboxPresentationIntro || overlay.hidden) return;
            // After explicit consent, unsupported native fullscreen retains the
            // existing viewport shell. Media failures retain player feedback;
            // never trap the visitor in a repeated consent request.
            revealLightboxPresentation();
        });
    }

    /**
     * Check browser activation after the minimum black hold and first decode.
     * @returns {void} Reuse the slideshow timer; hold photo one on refusal.
     */
    function scheduleLightboxPresentationIntro() {
        const intro = lightboxPresentationIntro;
        if (!intro || intro.phase !== 'preparing' || overlay.hidden
            || lightboxNavigation.phase !== 'displayed') return;
        lightboxSlideshowTimer = window.setTimeout(async () => {
            lightboxSlideshowTimer = null;
            if (intro !== lightboxPresentationIntro || overlay.hidden) return;
            intro.phase = 'checking';
            const fullscreen = await intro.fullscreen;
            if (intro !== lightboxPresentationIntro || overlay.hidden) return;
            if (!fullscreen) {
                showLightboxPresentationConsent();
                return;
            }
            const playback = intro.autoplay
                ? await musicPlayer.start(intro.music, !intro.music) : 'silent';
            if (intro !== lightboxPresentationIntro || overlay.hidden) return;
            if (playback === 'blocked') showLightboxPresentationConsent();
            else revealLightboxPresentation();
        }, Math.max(0, intro.readyAt - performance.now()));
    }

    /**
     * Start fullscreen slideshow mode.
     * @param {boolean|null} musicOverride Explicit on/off for presentation;
     *     null retains the ordinary slideshow music preference.
     * @returns {Promise<void>} Activate audio before awaiting fullscreen.
     */
    async function startLightboxSlideshow(musicOverride = null) {
        if (lightboxSlideshowActive) {
            scheduleLightboxSlideshowNext();
            return;
        }
        resetLightboxZoom(false, true);
        applyLightboxZoomState(false);
        lightboxSlideshowActive = true;
        preloadAdjacentImages(lightboxNavigation.index, false, true);
        lightboxResources.prioritizeManualOriginal('');
        if (lightboxTransitionRetargeted || frozenLightboxStageOpacity !== null) {
            // Resolve the latest intent under the slideshow's original-first policy.
            reopenLightboxWithSourcePolicy(lightboxNavigation.index, true);
        } else if (transitionImage?.dataset.lightboxFullSource === '0' && cards[lightboxNavigation.index]?.dataset.fullSrc) {
            // Playback can keep the in-flight original without completing the manual preview fade.
            removeTransitionImage();
        }
        updateLightboxDescriptionOverlay();
        syncLightboxSlideshowControls();
        if (musicOverride === false) {
            musicPlayer.start(false, true);
        } else {
            musicPlayer.start(musicOverride === true);
        }
        const fullscreenEntry = isLightboxFullscreen() ? null : enterLightboxFullscreen();
        showLightboxHud();
        if (fullscreenEntry) await fullscreenEntry;
        if (!lightboxSlideshowActive || overlay.hidden) return;
        if (lightboxNavigation.phase === 'failed'
            && ownsDisplayedLightboxPhoto(displayedLightboxPhoto)) {
            restoreDisplayedLightboxNavigation();
        }
        if (lightboxNavigation.phase === 'failed') {
            stopLightboxSlideshow();
            return;
        }
        lightboxStableSince = performance.now();
        preloadAdjacentImages(lightboxNavigation.index);
        scheduleLightboxSlideshowNext();
    }

        /**
     * Stop slideshow mode while optionally keeping fullscreen active.
     *
     * @param {boolean} syncControls Whether button state should be refreshed immediately.
     * @return {void} Cancels automatic work and releases the slider pointer hold.
     */
    function stopLightboxSlideshow(syncControls = true) {
        cancelLightboxPresentationIntro();
        musicPlayer.stop();
        lightboxSlideshowSpeedPointerActive = false;
        clearLightboxSlideshowTimer();
        if (!lightboxSlideshowActive) {
            return;
        }
        lightboxSlideshowActive = false;
        if (!lightboxNeedsFullSource()) cancelLightboxModePreparation();
        cancelAutomaticLightboxNavigation();
        updateLightboxDescriptionOverlay();
        if (syncControls) {
            syncLightboxSlideshowControls();
        } else {
            overlay.classList.remove('is-slideshow');
        }
    }

        /**
     * Toggle slideshow mode from the toolbar, HUD, or S keyboard shortcut.
     * @returns {Promise<void>} Stop active playback or activate the existing viewer.
     */
    async function toggleLightboxSlideshow() {
        if (!lightboxSlideshowEnabled) {
            return;
        }
        if (lightboxSlideshowActive) {
            stopLightboxSlideshow();
            showLightboxHud();
            return;
        }
        await startLightboxSlideshow();
    }

    /**
     * Hide the shortcut help panel and synchronize the toggle buttons.
     * @returns {void} Closes the lightbox help panel and restores its trigger state.
     */
    function hideLightboxHelpPanel() {
        const wasOpen = lightboxHelpPanel?.hidden === false;
        if (lightboxHelpPanel instanceof HTMLElement) {
            lightboxHelpPanel.hidden = true;
        }
        lightboxHelpButtons.forEach((button) => {
            button.setAttribute('aria-expanded', 'false');
        });
        updateLightboxDescriptionOverlay();
        if (wasOpen) scheduleHideLightboxHud();
    }

    /**
     * Toggle the shortcut help panel from the lightbox toolbar.
     * @returns {void} Toggles the help panel and its accessible open state.
     */
    function toggleLightboxHelpPanel() {
        if (!(lightboxHelpPanel instanceof HTMLElement)) {
            return;
        }
        const shouldShow = lightboxHelpPanel.hidden;
        lightboxHelpPanel.hidden = !shouldShow;
        lightboxHelpButtons.forEach((button) => {
            button.setAttribute('aria-expanded', shouldShow ? 'true' : 'false');
        });
        showLightboxHud();
        updateLightboxDescriptionOverlay();
    }

    /**
     * Close the active viewer and invalidate callbacks for its current target.
     * @return {void} Clears active presentation and reusable resources while retaining the selected index.
     */
    function close() {
        if (descriptionEditDialog?.open) return;
        pendingDescriptionMembership = null;
        retainedDescriptionPhoto = null;
        window.dispatchEvent(new Event('quickPhotoTagViewerClosed'));
        overlay.classList.remove('is-presentation-exclusive');
        if (lightboxBenchmarkDiagnosticsEnabled) {
            lightboxBenchmarkDiagnosticsState.closeCalls += 1;
            const resourceSnapshot = lightboxResources.snapshot();
            recordLightboxBenchmarkEvent('close_begin', {
                current_index: lightboxNavigation.index,
                pending_metadata: lightboxPendingWindows.size,
                decoded_cache: resourceSnapshot.entries,
                preload_queue: lightboxPreloads.snapshot().queued,
                active_preloads: lightboxPreloads.snapshot().active,
                detached_loads: resourceSnapshot.activeDetachedImageLoads,
                tracked_loads: resourceSnapshot.activeTrackedLoads,
                fetch_transfers: resourceSnapshot.activeFetchTransfers,
            });
        }
        telemetryPhotoClosed();
        musicPlayer.closeViewer();
        lightboxNavigation.invalidate();
        displayedLightboxPhoto = null;
        delete overlay.dataset.currentImageId;
        delete overlay.dataset.currentSourceGalleryId;
        delete overlay.dataset.currentTitle;
        delete overlay.dataset.currentQuickTagEnabled;
        delete overlay.dataset.currentQuickPhotoTags;
        updateLightboxDescriptionOverlay();
        resetLightboxZoom(false);
        stopLightboxSlideshow();
        hideLightboxHelpPanel();
        exitLightboxFullscreen();
        clearLightboxHudTimer();
        activeLightboxTransitionToken += 1;
        clearLightboxNavigationPending();
        clearLightboxNavigationFailure();
        resetMobileSwipeVisuals(false);
        overlay.classList.remove('is-ui-visible', 'is-picture-strip-animating');
        replacePictureStripItems();
        if (pictureStrip instanceof HTMLElement) {
            pictureStrip.hidden = !lightboxNeighborBrowserEnabled;
        }
        clearTouchGesture();
        updateLightboxViewportMode();
        hideInitialLightboxLoader();
        overlay.hidden = true;
        closePublicModal(overlay);
        clearPendingLightboxQualityUpgrade();
        removeTransitionImage();
        lightboxResources.forget(lightboxResources.sourceFor(image), image);
        image.removeAttribute('src');
        preloadedSources.clear();
        resetLightboxPreloadQueue();
        lightboxResources.clear();
        cancelLightboxMetadataRequests();
        lightboxCatalogKey = '';
        refreshLightboxOrderFromDom();
        lightboxGalleryMapPayloadPromises.clear();
        failedLightboxQualitySources.clear();
        activeLightboxQualitySource = '';
        stopGalleryDevModeMonitoring();
        galleryDevModeState.currentSource = '';
        galleryDevModeState.currentSourceKind = '';
        document.documentElement.classList.remove('has-lightbox', 'has-mobile-lightbox');
        document.body.classList.remove('has-lightbox');
        if (lightboxHistoryActive && lightboxReturnUrl && window.history && window.history.replaceState) {
            window.history.replaceState({}, '', lightboxReturnUrl);
            syncPublicHeaderRoute();
        }
        lightboxHistoryActive = false;
        if (lightboxBenchmarkDiagnosticsEnabled) {
            lightboxBenchmarkDiagnosticsState.lastCloseEndedAtMs = performance.now();
            const resourceSnapshot = lightboxResources.snapshot();
            recordLightboxBenchmarkEvent('close_end', {
                pending_metadata: lightboxPendingWindows.size,
                decoded_cache: resourceSnapshot.entries,
                preload_queue: lightboxPreloads.snapshot().queued,
                active_preloads: lightboxPreloads.snapshot().active,
                detached_loads: resourceSnapshot.activeDetachedImageLoads,
                tracked_loads: resourceSnapshot.activeTrackedLoads,
                fetch_transfers: resourceSnapshot.activeFetchTransfers,
            });
        }
    }


        /**
     * Return the active nearby-preview preload radius for the current connection.
     * @return {number} Number of next/previous preview images to queue.
     */
    function lightboxActivePreviewPreloadRadius() {
        if (cards.length <= 1) {
            return 0;
        }
        if (shouldLimitLightboxPreloading()) {
            return 1;
        }
        const connection = currentLightboxConnection();
        if (isMobileTouchDevice || connection?.effectiveType === '3g') {
            return Math.min(2, lightboxPreviewPreloadRadius);
        }
        return lightboxPreviewPreloadRadius;
    }

        /**
     * Return the active nearby full-media preload radius for the current connection.
     * @return {number} Number of next/previous full media items to queue.
     */
    function lightboxActiveFullPreloadRadius() {
        if (!lightboxNeedsFullSource() || cards.length <= 1 || shouldLimitLightboxPreloading()) {
            return 0;
        }
        const connection = currentLightboxConnection();
        if (connection?.effectiveType === '3g'
            || (isMobileTouchDevice && !isManualLightboxFullscreen() && !lightboxHdrOutput.matches)) {
            return 0;
        }
        return lightboxFullPreloadRadius;
    }

    /**
     * Cancel the one pending fullscreen progress visibility deadline.
     * @returns {void} Clears the timer without changing foreground or queue ownership.
     */
    function clearLightboxProgressIdleTimer() {
        if (lightboxProgressIdleTimer === null) return;
        window.clearTimeout(lightboxProgressIdleTimer);
        lightboxProgressIdleTimer = null;
    }

    /**
     * Render the two exact authorized neighbor states for the displayed fullscreen photo.
     * @returns {void} Updates the existing stage progress surface without taking cache ownership.
     */
    function syncLightboxAdjacentProgress() {
        if (!qualityProgress) return;
        const photo = displayedLightboxPhoto;
        const fullscreen = Boolean(!controller.signal.aborted && !overlay.hidden && photo
            && isManualLightboxFullscreen() && !lightboxSlideshowActive && !lightboxPresentationIntro);
        const foreground = overlay.matches('.is-quality-loading, .is-navigation-loading, .is-navigation-error');
        if (!fullscreen) {
            clearLightboxProgressIdleTimer();
            lightboxProgressIdleHidden = false;
            qualityProgress.classList.remove('has-neighbor-progress');
            adjacentProgressStatus.hidden = true;
            currentProgressStatus.hidden = overlay.hidden || qualityProgress.hidden
                || overlay.matches('.is-initial-loading, .is-slideshow');
            return;
        }
        let busy = foreground || Boolean(lightboxModePreparation);
        const descriptions = adjacentProgress.map(({item, fill, direction}) => {
            const index = normalizeLightboxIndex(photo.index + direction);
            const src = index === photo.index ? '' : cards[index]?.dataset.fullSrc;
            const cached = src && lightboxResources.cacheStatus(src);
            const transfer = src && lightboxResources.transferStatus(src);
            const ready = cached === 'cached';
            const failed = Boolean(transfer?.failed);
            const transferred = !cached && transfer?.complete && !failed;
            const decoding = cached === 'pending' && transfer?.complete;
            const downloading = cached === 'pending' && !decoding;
            const queued = Boolean(src && !ready && !failed && cached !== 'pending'
                && lightboxPreloads.hasPending(src));
            busy ||= decoding || downloading || queued;
            const fraction = ready || decoding || transferred ? 1 : downloading && transfer?.total
                ? Math.min(1, transfer.loaded / transfer.total) : 0;
            item.dataset.state = !src ? 'unavailable' : ready ? 'ready' : failed ? 'failed'
                : decoding ? 'decoding' : downloading ? 'downloading' : transferred ? 'transferred' : queued ? 'queued' : 'idle';
            fill.classList.toggle('is-indeterminate', Boolean(downloading && transfer && !transfer.total));
            fill.style.transform = downloading && transfer && !transfer.total ? '' : `scaleX(${fraction})`;
            const name = direction < 0
                ? i18n('lightbox.previous_image', 'Previous image')
                : i18n('lightbox.next_image', 'Next image');
            const status = !src ? i18n('lightbox.adjacent_unavailable', 'Original unavailable')
                : ready ? i18n('lightbox.dev.ready', 'Decoded')
                : decoding ? i18n('lightbox.adjacent_decoding', 'Decoding')
                : failed ? i18n('lightbox.dev.error', 'Error')
                : downloading ? i18n('lightbox.dev.loading', 'Loading')
                : transferred ? `${i18n('lightbox.dev.transfer', 'Quality transfer')} 100%`
                : i18n('lightbox.dev.idle', 'Not prepared');
            return `${name} — ${status}`;
        });
        if (busy) {
            clearLightboxProgressIdleTimer();
            lightboxProgressIdleHidden = false;
        } else if (!lightboxProgressIdleHidden && lightboxProgressIdleTimer === null) {
            const timer = window.setTimeout(() => {
                if (lightboxProgressIdleTimer !== timer) return;
                lightboxProgressIdleTimer = null;
                lightboxProgressIdleHidden = true;
                syncLightboxAdjacentProgress();
            }, LIGHTBOX_PROGRESS_IDLE_HIDE_MS);
            lightboxProgressIdleTimer = timer;
        }

        const visible = !lightboxProgressIdleHidden;
        qualityProgress.classList.toggle('has-neighbor-progress', visible);
        qualityProgress.hidden = !visible;
        adjacentProgressStatus.hidden = !visible;
        currentProgressStatus.hidden = !visible || overlay.matches('.is-initial-loading, .is-slideshow');
        const description = descriptions.join('. ');
        if (adjacentProgressStatus.textContent !== description) adjacentProgressStatus.textContent = description;
        if (visible && !foreground) {
            const src = photo.card.dataset.fullSrc;
            const complete = src && lightboxHasReadySource(src) ? 1 : 0;
            setLightboxQualityProgress(complete, complete);
        }
    }

    /**
     * Reconcile a manual original selection with its authorized immediate neighbors.
     * @param {number} index Zero-based requested card index.
     * @returns {(function():void)|null} Releases the temporary exact-source interest if a matching flight exists.
     */
    function prioritizeLightboxManualOriginal(index) {
        const src = cards[index]?.dataset.fullSrc || '';
        if (!src || lightboxActiveFullPreloadRadius() === 0) {
            return lightboxResources.prioritizeManualOriginal(src);
        }
        const ahead = normalizeLightboxIndex(index + lightboxPreloadDirection);
        const behind = normalizeLightboxIndex(index - lightboxPreloadDirection);
        const order = lightboxNavigation.index === behind ? [behind, ahead] : [ahead, behind];
        const neighbors = order.map(neighbor => cards[neighbor]?.dataset.fullSrc || '')
            .filter(neighbor => neighbor && neighbor !== src);
        const previous = cards[lightboxNavigation.index]?.dataset.fullSrc || '';
        return lightboxResources.prioritizeManualOriginal(src, neighbors, previous);
    }

    /**
     * Rebase the ordered preview and full working set around the current target.
     *
     * Immediate previews lead the window. Manual fullscreen ranks the two
     * originals ahead of farther previews, with the navigation direction first.
     * Sparse positions share their server metadata ranges. Each requested range is
     * reconsidered once, and only while this navigation still owns the window.
     *
     * @param {number} index Zero-based active card index.
     * @param {boolean} [fetchMissing=true] Whether to resolve nearby sparse ranges after commit.
     * @param {boolean} [planOnly=false] Update capacity before foreground handoff without changing queue interests.
     * @returns {void} Updates queue and cache retention for authorized neighbor URLs.
     */
    function preloadAdjacentImages(index, fetchMissing = true, planOnly = false) {
        if (document.hidden) {
            syncLightboxAdjacentProgress();
            return;
        }
        const token = lightboxNavigation.generation;
        const items = new Map();
        const missing = new Map();
        const manualFullscreen = isManualLightboxFullscreen() && !lightboxSlideshowActive;
        const describe = (card, src, kind) => {
            const candidate = lightboxQualityCandidatesForCard(card).find((item) => item.src === src);
            const encodedBytes = kind === 'full' && /^\d+$/.test(card.dataset.fullBytes || '')
                ? Number(card.dataset.fullBytes) : 0;
            return {src, kind, width: candidate?.width, height: candidate?.height, encodedBytes};
        };
        const addNeighbors = (radius, kind) => {
            for (let distance = 1; distance <= radius; distance += 1) {
                const previewPriority = distance === 1 ? lightboxNearestPreviewPriority
                    : manualFullscreen ? -lightboxNearestPreviewPriority : 0;
                for (const direction of [lightboxPreloadDirection, -lightboxPreloadDirection]) {
                    const neighborIndex = normalizeLightboxIndex(index + distance * direction);
                    if (neighborIndex < 0 || neighborIndex === index) continue;
                    const card = cards[neighborIndex];
                    if (!card) {
                        missing.set(lightboxWindowForIndex(neighborIndex).offset, neighborIndex);
                        continue;
                    }
                    const src = kind === 'full' ? card.dataset.fullSrc : lightboxPreviewSource(card);
                    if (!src || items.has(src) || (kind === 'preview' && src === card.dataset.fullSrc)) continue;
                    items.set(src, {
                        ...describe(card, src, kind),
                        priority: kind === 'full' ? direction * lightboxPreloadDirection : previewPriority,
                        reason: kind === 'full' ? 'adjacent-full' : 'adjacent-preview',
                    });
                }
            }
        };
        const fullRadius = lightboxActiveFullPreloadRadius();
        addNeighbors(fullRadius, 'full');
        addNeighbors(lightboxActivePreviewPreloadRadius(), 'preview');
        const orderedItems = [...items.values()].sort((first, second) =>
            second.priority - first.priority);
        const workload = [];
        const current = cards[index];
        if (current) {
            const full = current.dataset.fullSrc;
            const preview = lightboxPreviewSource(current);
            if (full && (lightboxNeedsFullSource() || preview === full)) workload.push(describe(current, full, 'full'));
            if (preview && preview !== full) workload.push(describe(current, preview, 'preview'));
        }
        workload.push(...orderedItems);
        if (planOnly) {
            lightboxResources.setWorkload(workload);
            return;
        }
        const orderedSources = orderedItems.map((item) => item.src);
        preloadedSources.clear();
        orderedSources.forEach((src) => preloadedSources.add(src));
        const retainedSources = [...orderedSources];
        if (fullRadius === 0 && lightboxNeedsFullSource()) {
            // Reuse a decoded neighbor on reversal even when the connection
            // policy suppresses speculative transfers.
            for (const direction of [lightboxPreloadDirection, -lightboxPreloadDirection]) {
                const src = cards[normalizeLightboxIndex(index + direction)]?.dataset.fullSrc;
                if (src && lightboxResources.cacheStatus(src) === 'cached') retainedSources.push(src);
            }
        }
        lightboxResources.setPreloadWindow(retainedSources, workload);
        lightboxPreloads.rebase(orderedItems);
        syncLightboxAdjacentProgress();
        if (!fetchMissing) return;
        missing.forEach((neighborIndex) => {
            fetchLightboxWindowAround(neighborIndex).then((loaded) => {
                if (loaded && !overlay.hidden && isCurrentLightboxImageRequest(index, token)) {
                    preloadAdjacentImages(index, false);
                }
            });
        });
    }

        /**
     * Return the browser connection object when the Network Information API is available.
     * @return {NetworkInformation|null} Browser connection details, or null.
     */
    function currentLightboxConnection() {
        return navigator.connection || navigator.mozConnection || navigator.webkitConnection || null;
    }

        /**
     * Handles should limit lightbox preloading behavior for the gallery UI.
     * @returns {boolean} Whether device or network settings require the reduced preload policy.
     */
    function shouldLimitLightboxPreloading() {
        // connection stores state or configuration for the gallery front-end flow.
        const connection = currentLightboxConnection();
        if (!connection) {
            return false;
        }
        if (connection.saveData) {
            return true;
        }
        return ['slow-2g', '2g'].includes(connection.effectiveType);
    }

    document.addEventListener('visibilitychange', handleLightboxVisibilityChange, {signal: controller.signal});
    resetLightboxZoom(false);
    syncLightboxContentControls();

    /**
     * Apply the link snapshot or gallery defaults and open photo one.
     * @returns {void} Reuse sparse metadata loading, fullscreen and soundtrack.
     */
    function presentGalleryFromStart() {
        if (!lightboxSlideshowEnabled || cards.length === 0) return;
        stopLightboxSlideshow();
        const defaults = lightboxSlideshowSpeedPresets;
        const interval = GALLERY_PRESENTATION_SPEEDS.indexOf(
            presentationOptions.interval
        );
        const transition = GALLERY_PRESENTATION_SPEEDS.indexOf(
            presentationOptions.transition
        );
        lightboxSlideshowVisibleDuration = defaults.interval[interval];
        lightboxSlideshowTransitionDuration = defaults.transition[transition];
        const inputs = overlay.querySelectorAll('[data-lightbox-slideshow-speed]');
        inputs.forEach(input => {
            const selected = input.dataset.lightboxSlideshowSpeed === 'interval'
                ? interval : transition;
            input.value = String(selected);
            const options = input.closest('label')
                .querySelectorAll('[data-lightbox-speed-option]');
            options.forEach((option, index) => {
                option.classList.toggle('is-selected', index === selected);
            });
            input.setAttribute('aria-valuetext', options[selected].textContent.trim());
        });
        refreshLightboxOrderFromDom();
        musicPlayer.start(false, true);
        lightboxPresentationIntro = {
            readyAt: performance.now() + LIGHTBOX_PRESENTATION_INTRO_MS,
            music: presentationOptions.music,
            autoplay: presentationOptions.autoplay,
            fullscreen: Promise.resolve(true),
            phase: 'preparing',
            animation: null,
            cover: null,
        };
        overlay.classList.add('is-presentation-intro', 'is-presentation-launch');
        overlay.classList.toggle('is-presentation-exclusive', presentationOptions.exclusive);
        lightboxSlideshowActive = presentationOptions.autoplay;
        syncLightboxSlideshowControls();
        openAt(0, {revealHud: false, telemetryTrigger: 'slideshow'});
        if (presentationOptions.fullscreen) {
            lightboxPresentationIntro.fullscreen = enterLightboxFullscreen();
        }
        scheduleLightboxSlideshowNext();
    }
    galleryLightboxState.present = presentGalleryFromStart;

    // The player consumes Play in document capture. A second listener on that
    // same owner still receives the original trusted task, so one explicit Play
    // can satisfy both browser activation boundaries without another prompt.
    document.addEventListener('click', event => {
        if (!event.isTrusted || overlay.hidden
            || !presentationOptions.fullscreen
            || !overlay.classList.contains('is-css-fullscreen')) return;
        if (event.target instanceof Element && event.target.closest(
            '[data-lightbox] [data-music-action="play"]'
        )) void enterLightboxFullscreen();
    }, {capture: true, signal: controller.signal});

    document.addEventListener('click', (event) => {
        if (controller.signal.aborted || !(event.target instanceof Element)) {
            return;
        }
        if (event.target.closest('[data-gallery-presentation-start]')) {
            event.preventDefault();
            presentGalleryFromStart();
            return;
        }
        const card = event.target.closest('[data-lightbox-image], [data-lightbox-source]');
        if (!(card instanceof HTMLElement)) {
            return;
        }
        if (event.target.closest(
            'form, details.viewer-collection-add, [data-admin-inline-editor], '
            + '[data-public-admin-card-action], [data-gallery-side-panel-link], '
            + '[data-photo-map], [data-gallery-map-url], [data-smart-gallery-source-link]'
        )) {
            return;
        }
        refreshLightboxOrderFromDom();
        // index stores the card position in the complete viewer order.
        let index = lightboxIndexForCard(card);
        if (index < 0 || index >= cards.length || cards[index]?.dataset.imageId !== card.dataset.imageId) {
            index = cards.findIndex((candidate) => candidate && candidate.dataset.imageId === card.dataset.imageId);
        }
        if (index < 0) {
            return;
        }
        event.preventDefault();
        openAt(index, {telemetryTrigger: 'click'});
    }, {signal: controller.signal});

    previousButtons.forEach((button) => {
        button.addEventListener('pointerdown', (event) => {
            event.preventDefault();
            event.stopPropagation();
        }, {signal: controller.signal});
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            step(-1, {telemetryTrigger: 'click'});
        }, {signal: controller.signal});
    });

    nextButtons.forEach((button) => {
        button.addEventListener('pointerdown', (event) => {
            event.preventDefault();
            event.stopPropagation();
        }, {signal: controller.signal});
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            step(1, {telemetryTrigger: 'click'});
        }, {signal: controller.signal});
    });

    overlay.addEventListener('click', (event) => {
        const launchTarget = event.target instanceof Element ? event.target : null;
        if (launchTarget?.closest('[data-presentation-confirm]')) {
            event.preventDefault();
            confirmLightboxPresentation();
            return;
        }
        if (launchTarget?.closest('[data-presentation-cancel]')) {
            event.preventDefault();
            close();
            return;
        }
        if (lightboxPresentationIntro) return;
        if (overlay.classList.contains('is-presentation-exclusive')) return;
        // target stores state or configuration for the gallery front-end flow.
        const target = event.target instanceof Element ? event.target : null;
        // actionTarget stores state or configuration for the gallery front-end flow.
        const actionTarget = target?.closest('[data-lightbox-action]');
        // Variable `action` stores this steps working value.
        const action = actionTarget?.dataset.lightboxAction;
        if (action === 'close' || event.target === overlay) {
            event.preventDefault();
            close();
            return;
        }
        if (action === 'zoom-in') {
            event.preventDefault();
            event.stopPropagation();
            setLightboxZoomScale(lightboxZoomState.scale + LIGHTBOX_ZOOM_STEP, currentLightboxZoomPointerAnchor());
            return;
        }
        if (action === 'content-fit') {
            event.preventDefault();
            event.stopPropagation();
            // A transition owns its captured geometry until the target commits.
            if (transitionImage || !ownsDisplayedLightboxPhoto(displayedLightboxPhoto)) return;
            lightboxContentEnabled = !lightboxContentEnabled;
            resetLightboxZoom(false);
            updateNormalLightboxStageSizeFromLoadedImage(image, false);
            applyLightboxZoomState(false);
            syncLightboxContentControls();
            return;
        }
        if (action === 'zoom-out') {
            event.preventDefault();
            event.stopPropagation();
            setLightboxZoomScale(lightboxZoomState.scale - LIGHTBOX_ZOOM_STEP, currentLightboxZoomPointerAnchor());
            return;
        }
        if (action === 'zoom-reset') {
            event.preventDefault();
            event.stopPropagation();
            setLightboxZoomScale(LIGHTBOX_ZOOM_MIN_SCALE);
            return;
        }
        if (target?.closest('[data-lightbox-stage]')) {
            event.preventDefault();
            if (suppressNextStageClick) {
                suppressNextStageClick = false;
                return;
            }
            if (initialLightboxLoadActive) {
                return;
            }
            if (lightboxZoomState.scale > LIGHTBOX_ZOOM_MIN_SCALE) {
                return;
            }
            clearLightboxStageFocus();
            if (isMobileTouchDevice) {
                if (overlay.classList.contains('is-mobile-fullscreen')) {
                    toggleLightboxHud();
                } else {
                    toggleLightboxFullscreen().finally(clearLightboxStageFocus);
                }
                clearLightboxStageFocus();
                return;
            }
            toggleLightboxFullscreen().finally(clearLightboxStageFocus);
            return;
        }
        if (action === 'fullscreen') {
            event.preventDefault();
            toggleLightboxFullscreen();
            return;
        }
        if (action === 'help') {
            event.preventDefault();
            toggleLightboxHelpPanel();
            return;
        }
        if (action === 'slideshow') {
            event.preventDefault();
            toggleLightboxSlideshow();
            return;
        }
        const stripButton = target?.closest('[data-lightbox-strip-index]');
        if (stripButton instanceof HTMLElement) {
            event.preventDefault();
            const stripIndex = Number.parseInt(stripButton.dataset.lightboxStripIndex || '-1', 10);
            if (Number.isInteger(stripIndex) && stripIndex >= 0 && stripIndex < cards.length) {
                openAt(stripIndex, {telemetryTrigger: 'click'});
            }
            return;
        }
        // mapButton stores state or configuration for the gallery front-end flow.
        const mapButton = target?.closest('[data-lightbox-map]');
        if (mapButton) {
            event.preventDefault();
            toggleCurrentLightboxMap(mapButton.dataset.mapPoint || '');
        }
    }, {signal: controller.signal});

    if (lightboxMapSplitClose) {
        lightboxMapSplitClose.addEventListener('click', closeLightboxMapSplit, {signal: controller.signal});
    }

    if (stageLink) {
        stageLink.addEventListener('mousedown', (event) => {
            if (event.button === 0) {
                event.preventDefault();
            }
        }, {signal: controller.signal});
        stageLink.addEventListener('wheel', handleLightboxZoomWheel, {passive: false, signal: controller.signal});
        for (const gesture of ['gesturestart', 'gesturechange', 'gestureend']) {
            stageLink.addEventListener(gesture, handleLightboxWebkitGesture, {passive: false, signal: controller.signal});
        }
        stageLink.addEventListener('pointermove', rememberLightboxZoomPointerPosition, {signal: controller.signal});
        stageLink.addEventListener('pointerleave', () => {
            lightboxZoomPointerPosition = null;
        }, {signal: controller.signal});
        if (supportsPointerGestures) {
            stageLink.addEventListener('pointerdown', startLightboxZoomPinch, {capture: true, signal: controller.signal});
            stageLink.addEventListener('pointermove', trackLightboxZoomPinch, {capture: true, signal: controller.signal});
            stageLink.addEventListener('pointerup', finishLightboxZoomPinch, {capture: true, signal: controller.signal});
            stageLink.addEventListener('pointercancel', finishLightboxZoomPinch, {capture: true, signal: controller.signal});
            stageLink.addEventListener('pointerdown', startLightboxZoomPan, {capture: true, signal: controller.signal});
            stageLink.addEventListener('pointermove', trackLightboxZoomPan, {capture: true, signal: controller.signal});
            stageLink.addEventListener('pointerup', finishLightboxZoomPan, {capture: true, signal: controller.signal});
            stageLink.addEventListener('pointercancel', finishLightboxZoomPan, {capture: true, signal: controller.signal});
            window.addEventListener('pointerup', finishLightboxZoomPan, {capture: true, signal: controller.signal});
            window.addEventListener('pointercancel', finishLightboxZoomPan, {capture: true, signal: controller.signal});
            window.addEventListener('pointerup', finishLightboxZoomPinch, {capture: true, signal: controller.signal});
            window.addEventListener('pointercancel', finishLightboxZoomPinch, {capture: true, signal: controller.signal});
        }
    }

    overlay.addEventListener('publicModalKeyboardNavigation', showLightboxHud,
        {signal: controller.signal});
    overlay.addEventListener(
        supportsPointerGestures ? 'pointermove' : 'mousemove',
        showLightboxHudFromPointerMove,
        {signal: controller.signal},
    );
    overlay.addEventListener('mouseleave', scheduleHideLightboxHud, {signal: controller.signal});
    if (lightboxSlideshowSpeedControls instanceof HTMLElement) {
        lightboxSlideshowSpeedControls.addEventListener('input', updateLightboxSlideshowSpeed, {signal: controller.signal});
        lightboxSlideshowSpeedControls.addEventListener('keydown', showLightboxHud,
            {signal: controller.signal});
        lightboxSlideshowSpeedControls.addEventListener('pointerdown', (event) => {
            if (event.target instanceof HTMLInputElement) {
                lightboxSlideshowSpeedPointerActive = true;
                showLightboxHud();
            }
        }, {signal: controller.signal});
        window.addEventListener('pointerup', finishLightboxSlideshowSpeedPointer, {signal: controller.signal});
        window.addEventListener('pointercancel', finishLightboxSlideshowSpeedPointer, {signal: controller.signal});
        window.addEventListener('blur', finishLightboxSlideshowSpeedPointer, {signal: controller.signal});
    }
    if (stageLink && isMobileTouchDevice && supportsTouchGestures) {
        stageLink.addEventListener('touchstart', startTouchGesture, {passive: false, capture: true, signal: controller.signal});
        stageLink.addEventListener('touchmove', trackTouchGesture, {passive: false, capture: true, signal: controller.signal});
        stageLink.addEventListener('touchend', finishTouchGesture, {passive: false, capture: true, signal: controller.signal});
        stageLink.addEventListener('touchcancel', clearTouchGesture, {capture: true, signal: controller.signal});
        window.addEventListener('touchend', finishTouchGesture, {passive: false, capture: true, signal: controller.signal});
        window.addEventListener('touchcancel', clearTouchGesture, {capture: true, signal: controller.signal});
    } else if (stageLink && supportsPointerGestures) {
        stageLink.addEventListener('pointerdown', startTouchGesture, {capture: true, signal: controller.signal});
        overlay.addEventListener('pointermove', trackTouchGesture, {capture: true, signal: controller.signal});
        overlay.addEventListener('pointerup', finishTouchGesture, {capture: true, signal: controller.signal});
        overlay.addEventListener('pointercancel', clearTouchGesture, {capture: true, signal: controller.signal});
        window.addEventListener('pointerup', finishTouchGesture, {capture: true, signal: controller.signal});
        window.addEventListener('pointercancel', clearTouchGesture, {capture: true, signal: controller.signal});
    }
    document.addEventListener('touchmove', preventMobileLightboxPageGesture, {passive: false, capture: true, signal: controller.signal});
    overlay.addEventListener('fullscreenchange', syncLightboxFullscreenState, {signal: controller.signal});
    document.addEventListener('fullscreenchange', syncLightboxFullscreenState, {signal: controller.signal});
    overlay.addEventListener('quickPhotoTagFocus', showLightboxHud, {signal: controller.signal});
    window.addEventListener('resize', () => {
        if (controller.signal.aborted || overlay.hidden) {
            return;
        }
        updateMobileLightboxViewport();
        if (displayedLightboxPhoto) {
            updateNormalLightboxStageSize(displayedLightboxPhoto.card);
            renderPictureStrip(displayedLightboxPhoto.index, false);
            updateFullscreenMapImageFit(displayedLightboxPhoto.card);
        }
        applyLightboxZoomState(false);
        refreshLightboxTransitionGeometry();
        scheduleLightboxQualityUpgrade();
    }, {signal: controller.signal});
    window.visualViewport?.addEventListener('resize', updateMobileLightboxViewport, {signal: controller.signal});
    window.visualViewport?.addEventListener('scroll', updateMobileLightboxViewport, {signal: controller.signal});

    document.addEventListener('keydown', (event) => {
        if (overlay.hidden || document.body.classList.contains('has-map-overlay')) {
            return;
        }
        if (descriptionEditDialog?.open) return;
        if (lightboxPresentationIntro) {
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            } else if (event.key === 'Tab') {
                event.preventDefault();
                const consent = overlay.querySelector('[data-presentation-consent]');
                const buttons = consent && !consent.hidden
                    ? [...consent.querySelectorAll('button:not(:disabled)')] : [];
                const current = buttons.indexOf(document.activeElement);
                const next = event.shiftKey ? current - 1 : current + 1;
                buttons[(next + buttons.length) % buttons.length]?.focus();
            } else if (!event.target.closest?.('[data-presentation-consent]')) {
                event.preventDefault();
            }
            return;
        }
        if (overlay.classList.contains('is-presentation-exclusive')) {
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            }
            if (event.key === 'Tab') event.preventDefault();
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            if (lightboxHelpPanel && !lightboxHelpPanel.hidden) {
                hideLightboxHelpPanel();
                overlay.querySelector('[data-lightbox-action="help"]')?.focus();
                return;
            }
            if (isLightboxFullscreen()) {
                event.preventDefault();
                exitLightboxFullscreen();
                return;
            }
            if (lightboxMapSplit && !lightboxMapSplit.hidden) {
                closeLightboxMapSplit();
                lightboxMapButtons.find((button) => !button.hidden)?.focus();
                return;
            }
            close();
            return;
        }
        if (event.target instanceof Element && event.target.closest(
            '[data-lightbox-slideshow-speeds], [data-lightbox-music]'
        )) {
            // Native range arrows/Home/End belong to the slider, never photo navigation or voting.
            return;
        }
        if (!event.altKey && !event.ctrlKey && !event.metaKey && !isLightboxEditableKeyboardTarget(event)) {
            if (event.key === '+' || event.key === '=') {
                event.preventDefault();
                setLightboxZoomScale(lightboxZoomState.scale + LIGHTBOX_ZOOM_STEP, currentLightboxZoomPointerAnchor());
                return;
            }
            if (event.key === '-' || event.key === '_') {
                event.preventDefault();
                setLightboxZoomScale(lightboxZoomState.scale - LIGHTBOX_ZOOM_STEP, currentLightboxZoomPointerAnchor());
                return;
            }
            if (event.key === '0') {
                event.preventDefault();
                setLightboxZoomScale(LIGHTBOX_ZOOM_MIN_SCALE);
                return;
            }
        }
        if (!event.altKey && !event.ctrlKey && !event.metaKey && event.key.toLowerCase() === 'x') {
            event.preventDefault();
            close();
            return;
        }
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            step(event.shiftKey ? -10 : -1, {telemetryTrigger: 'keyboard'});
        }
        if (event.key === 'ArrowRight') {
            event.preventDefault();
            step(event.shiftKey ? 10 : 1, {telemetryTrigger: 'keyboard'});
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            submitLightboxVote(1);
        }
        if (!event.altKey && !event.ctrlKey && !event.metaKey && event.key.toLowerCase() === 'm') {
            event.preventDefault();
            toggleCurrentLightboxMap();
        }
        if (!event.altKey && !event.ctrlKey && !event.metaKey && event.key.toLowerCase() === 's') {
            event.preventDefault();
            toggleLightboxSlideshow();
        }
        if (event.key === 'f' || (event.key === 'F' && event.shiftKey === false) || ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f')) {
            event.preventDefault();
            toggleLightboxFullscreen();
        }
    }, {signal: controller.signal});

    // Function `submitLightboxVote` executes this focused behavior.
    /**
     * Submit lightbox vote.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {number|string} value Requested vote value submitted by the active form.
     * @returns {void} Submits the selected vote through the active form and refreshes vote controls.
     */
    function submitLightboxVote(value) {
        const form = currentLightboxVoteForm(lightboxVotePanel);
        if (!(form instanceof HTMLFormElement) || form.closest('[hidden]')) {
            return;
        }
        // Variable `button` stores this steps working value.
        const button = form.querySelector(`button[name="vote"][value="${value}"]`);
        if (button) {
            form.dataset.pendingVote = String(value);
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(button);
            } else {
                button.click();
            }
        }
    }

        /**
     * Update every rendered counter copy used by desktop and mobile layouts.
     *
     * @param {string} text Position text to render.
         * @returns {void} Writes the current image count into visible counter elements.
     */
    function updateLightboxCounters(text) {
        counters.forEach((counterElement) => {
            if (counterElement instanceof HTMLElement) {
                counterElement.textContent = text;
            }
        });
    }

        /**
     * Handles is lightbox fullscreen behavior for the gallery UI.
     * @returns {boolean} Whether native fullscreen or the mobile CSS fullscreen mode is active.
     */
    function isLightboxFullscreen() {
        return overlay.classList.contains('is-fullscreen') || overlay.classList.contains('is-mobile-fullscreen');
    }

    /**
     * Recognize explicit fullscreen separately from the ordinary mobile viewport shell.
     * @returns {boolean} True for manual native, viewport fallback or requested mobile fullscreen.
     */
    function isManualLightboxFullscreen() {
        return overlay.classList.contains('is-fullscreen') || mobileFullscreenRequested;
    }

    /**
     * Determine whether this mode aims to display the authorized original.
     * @returns {boolean} True for full-quality modes or an HDR-capable output.
     */
    function lightboxNeedsFullSource() {
        return isManualLightboxFullscreen() || lightboxSlideshowActive
            || lightboxPresentationIntro !== null || lightboxHdrOutput.matches;
    }

    /**
     * Update the manual speed control's visibility in the existing HUD.
     * @returns {void} Preserves the session selection across viewer modes.
     */
    function syncManualLightboxTransitionControl() {
        manualLightboxTransition.sync({
            fullscreen: isManualLightboxFullscreen(), slideshow: lightboxSlideshowActive,
        });
    }

    /**
     * Cancel the one same-photo mode-entry consumer of the resource owner.
     * @returns {void} Retires fullscreen promotion while retaining shared work with other consumers.
     */
    function cancelLightboxModePreparation() {
        const mode = lightboxModePreparation;
        mode?.controller.abort();
        lightboxModePreparation = null;
        if (mode?.showProgress) setLightboxQualityLoading();
        else if (mode) syncLightboxAdjacentProgress();
        if (mode && !overlay.hidden) lightboxPreloads.resume();
    }

    /**
     * Reapply the source policy for a pending choice while retaining its useful flight.
     * @param {number} index Pending navigation target.
     * @param {boolean} [preferFull=false] Whether the new mode retains a pending original flight.
     * @returns {void} Opens the same target under the new mode and releases temporary consumer ownership.
     */
    function reopenLightboxWithSourcePolicy(index, preferFull = false) {
        const card = cards[index];
        const {primary} = selectLightboxSources({
            previewSrc: lightboxPreviewSource(card), fullSrc: card?.dataset.fullSrc, preferFull,
        });
        const handoff = new AbortController();
        if (lightboxResources.cacheStatus(primary) === 'pending') {
            void lightboxResources.loadDecoded(primary, {signal: handoff.signal}).catch(() => undefined);
        }
        try {
            openAt(index, {revealHud: false, forceImmediateSwap: true, preserveMapSplit: true});
        } finally {
            handoff.abort();
        }
    }

    /**
     * Adopt a tracked same-photo preparation within the shared foreground deadline.
     * @param {Promise<boolean|void>} presentation Existing tracked result for the exact URL.
     * @param {AbortController|null} owner Controller of that existing quality request.
     * @param {AbortSignal} signal Fullscreen mode-entry cancellation signal.
     * @returns {Promise<boolean>} True when the already-active request installs its image.
     */
    function waitForLightboxTrackedPreparation(presentation, owner, signal) {
        if (signal.aborted) return Promise.resolve(false);
        return new Promise((resolve) => {
            const finish = (ready) => {
                window.clearTimeout(timer);
                signal.removeEventListener('abort', dismiss);
                resolve(ready === true);
            };
            const dismiss = () => finish(false);
            const timer = window.setTimeout(() => {
                owner?.abort();
                finish(false);
            }, LIGHTBOX_SHARED_LOAD_DEADLINE_MILLISECONDS);
            signal.addEventListener('abort', dismiss, {once: true});
            presentation.then(finish, dismiss);
        });
    }

    /**
     * Install the current authorized original during fullscreen viewing.
     *
     * Adopt a same-URL tracked request within the shared wait limit and honor
     * its terminal outcome. Manual navigation can hand off the same original
     * already prepared or in flight. An installed photo keeps its crop, zoom,
     * identity, and focus while the exact replacement is prepared.
     *
     * @returns {Promise<boolean>} True when the current photo is ready in the requested mode.
     */
    function ensureCurrentLightboxFullSource() {
        if (!lightboxNeedsFullSource() || overlay.hidden) return Promise.resolve(false);
        const photo = displayedLightboxPhoto;
        const retainsRemovedPhoto = lightboxNavigation.phase === 'closed'
            && retainedDescriptionPhoto?.card === photo?.card;
        if ((lightboxNavigation.phase === 'failed' || retainsRemovedPhoto)
            && ownsDisplayedLightboxPhoto(photo)) {
            restoreDisplayedLightboxNavigation();
        }
        const index = lightboxNavigation.index;
        const token = lightboxNavigation.generation;
        if (!isCurrentLightboxImageRequest(index, token)) return Promise.resolve(false);
        if (lightboxNavigation.phase !== 'displayed') {
            if (!lightboxNavigationRequiresFull && lightboxNavigation.phase !== 'failed'
                && image.dataset.lightboxImageId !== lightboxNavigation.imageId
                && cards[index] instanceof HTMLElement) {
                reopenLightboxWithSourcePolicy(index);
            }
            return Promise.resolve(false);
        }
        // A saved Smart Gallery photo can remain visible after its old position is reused.
        if (!ownsDisplayedLightboxPhoto(photo) || photo.index !== index) return Promise.resolve(false);
        const {card} = photo;
        const fullSrc = String(card.dataset.fullSrc || '').trim();
        preloadAdjacentImages(index, false, true);
        if (!fullSrc || lightboxHasReadySource(fullSrc)) {
            preloadAdjacentImages(index);
            if (!lightboxModePreparation?.promise) cancelLightboxModePreparation();
            return Promise.resolve(true);
        }
        if (lightboxModePreparation?.promise) return lightboxModePreparation.promise;
        const mode = lightboxModePreparation
            || {controller: new AbortController(), target: null, promise: null};
        const {signal} = mode.controller;
        const imageId = String(card.dataset.imageId || index);
        const sourceGalleryId = overlay.dataset.currentSourceGalleryId || '';
        const catalogKey = lightboxCatalogKey;
        const ownsMode = () => {
            const authorized = retainedDescriptionPhoto?.card === card ? card : cards[index];
            return !signal.aborted && lightboxNeedsFullSource() && lightboxModePreparation === mode
                && lightboxCatalogKey === catalogKey && isCurrentLightboxImageRequest(index, token)
                && ownsDisplayedLightboxPhoto(photo) && String(authorized?.dataset.imageId || index) === imageId
                && (authorized?.dataset.sourceGalleryId || authorized?.dataset.galleryId || '') === sourceGalleryId
                && String(authorized?.dataset.fullSrc || '').trim() === fullSrc;
        };
        const activeQuality = pendingLightboxQualitySource === fullSrc ? pendingLightboxQualityPresentation : null;
        const adoptedQuality = activeQuality ? waitForLightboxTrackedPreparation(
            activeQuality, activeLightboxQualityAbortController, signal,
        ) : null;
        lightboxModePreparation = mode;
        if (!activeQuality && lightboxResources.cacheStatus(fullSrc) !== 'cached') {
            mode.showProgress = true;
            setLightboxQualityProgress(0, 0);
            setLightboxQualityLoading();
        }
        if (!activeQuality && !mode.target) {
            clearPendingLightboxQualityUpgrade();
            mode.target = prepareLightboxSource(card, fullSrc, {
                signal,
                onProgress: (loaded, total) => {
                    if (ownsMode()) setLightboxQualityProgress(loaded, total);
                },
            });
        }
        const presentation = adoptedQuality
            ? adoptedQuality.then((promoted) => {
                if (!ownsMode()) return false;
                if (promoted && lightboxHasReadySource(fullSrc)) return true;
                throw new Error('Tracked full-source preparation failed.');
            })
            : mode.target.then(async (prepared) => {
                try {
                    if (!ownsMode() || prepared.src !== fullSrc) return false;
                    return await installDecodedLightboxQualityImage(
                        prepared.image, fullSrc, card.dataset.title || '', imageId, card, signal,
                    );
                } finally {
                    prepared.release();
                }
            });
        const ready = presentation.then((displayed) => {
            if (!ownsMode()) return false;
            if (!displayed) throw new Error('Full-source presentation failed.');
            preloadAdjacentImages(index);
            if (lightboxSlideshowActive) {
                clearLightboxNavigationFailure(token);
                lightboxStableSince = performance.now();
                scheduleLightboxSlideshowNext();
            }
            return true;
        }).catch((error) => {
            if (ownsMode() && error?.name !== 'AbortError') {
                const reason = lightboxNavigationExceptionReason('full-source', error);
                recordLightboxBenchmarkEvent('quality_failed', {index, reason});
                if (lightboxSlideshowActive) {
                    stopLightboxSlideshow();
                    showLightboxNavigationFailure(index, token, reason);
                }
            }
            return false;
        }).finally(() => {
            if (lightboxModePreparation === mode) cancelLightboxModePreparation();
        });
        mode.promise = ready;
        return ready;
    }

    /**
     * Retire a scheduled target when Stop wins before its prepared image commits.
     * @returns {void} Restores navigation ownership of the already-displayed photograph.
     */
    function cancelAutomaticLightboxNavigation() {
        const token = lightboxAutomaticNavigationToken;
        lightboxAutomaticNavigationToken = null;
        if (token === null || !isCurrentLightboxImageRequest(lightboxNavigation.index, token)
            || lightboxNavigation.phase === 'displayed' || lightboxNavigation.phase === 'failed'
            || image.dataset.lightboxImageId === lightboxNavigation.imageId) return;
        restoreDisplayedLightboxNavigation();
    }

    /**
     * Revoke the pending choice for an action anchored to the displayed photo.
     * @returns {void} Makes the still-displayed photo the latest navigation target.
     */
    function restoreDisplayedLightboxNavigation() {
        clearLightboxSlideshowTimer();
        cancelMapPhotoNavigation();
        const photo = displayedLightboxPhoto;
        if (!ownsDisplayedLightboxPhoto(photo)) {
            lightboxNavigation.invalidate();
            clearLightboxNavigationPending();
            removeTransitionImage();
            return;
        }
        const generation = beginLightboxNavigationTransaction(photo.index, photo.card.dataset.imageId);
        lightboxNavigation.settle(photo.index, generation, 'displayed');
        updateLightboxDescriptionOverlay();
        preloadAdjacentImages(photo.index);
    }

    /**
     * Toggle native fullscreen or upgrade a shared link's viewport-only shell.
     * @returns {Promise<void>} Settle native entry/refusal or restore the viewer.
     */
    async function toggleLightboxFullscreen() {
        debugLightbox('toggle:before', {
            mobile: isMobileTouchDevice,
            fullscreen: isLightboxFullscreen(),
            browserFullscreen: Boolean(document.fullscreenElement),
        });
        if (overlay.classList.contains('is-css-fullscreen')) {
            // A shared link fills the viewport without activation. The existing
            // fullscreen control upgrades that shell on a deliberate click.
            await enterLightboxFullscreen();
            return;
        }
        if (isLightboxFullscreen()) {
            stopLightboxSlideshow();
            await exitLightboxFullscreen();
            debugLightbox('toggle:exit');
            return;
        }
        await enterLightboxFullscreen();
        debugLightbox('toggle:enter');
    }

        /**
     * Enter the CSS-only mobile fullscreen viewer without requesting browser fullscreen.
         * @returns {void} Enters the mobile CSS fullscreen presentation and requests native fullscreen when available.
     */
    function enterMobileLightboxFullscreen() {
        prepareMobileLightboxOverlay();
        updateMobileLightboxViewport();
        overlay.classList.add('is-mobile-fullscreen');
        overlay.classList.remove('is-fullscreen');
        syncManualLightboxTransitionControl();
        updateLightboxDescriptionOverlay();
        document.documentElement.classList.add('has-mobile-lightbox');
        document.body.classList.add('has-mobile-lightbox');
        scheduleLightboxZoomReclamp();
        debugLightbox('enter:mobile-auto');
    }

        /**
     * Enter native fullscreen or retain the device's complete CSS viewer shell.
     * Eligible photo-tag viewers request the browser's fullscreen keyboard
     * handling option where a browser implements that extension.
     * @returns {Promise<boolean>} True for native entry or the supported mobile
     *     shell; false when desktop needs its viewport fallback and activation.
     */
    async function enterLightboxFullscreen() {
        if (navigator.userActivation?.isActive) musicPlayer.resumeRequested();
        overlay.classList.remove('is-css-fullscreen');
        if (!lightboxSlideshowActive) overlay.classList.remove('is-ui-visible');
        if (isMobileTouchDevice) {
            mobileFullscreenRequested = true;
            enterMobileLightboxFullscreen();
            void ensureCurrentLightboxFullSource();
            if (!lightboxSlideshowActive && !lightboxPresentationIntro) showLightboxHud();
            return true;
        }
        overlay.classList.add('is-fullscreen');
        replacePictureStripItems();
        syncManualLightboxTransitionControl();
        void ensureCurrentLightboxFullSource();
        updateLightboxDescriptionOverlay();
        try {
            if (document.fullscreenElement) {
                scheduleLightboxZoomReclamp();
                return true;
            }
            if (overlay.requestFullscreen) {
                const fullscreenOptions = overlay.dataset.currentQuickTagEnabled === '1'
                    ? {keyboardLock: 'browser'} : undefined;
                await overlay.requestFullscreen(fullscreenOptions);
                if (overlay.hidden) {
                    // Close may win while native permission is still pending.
                    // Release only this viewer's late native entry.
                    if (document.fullscreenElement === overlay) {
                        await document.exitFullscreen();
                    }
                    return false;
                }
                scheduleLightboxZoomReclamp();
                debugLightbox('enter:native');
                return true;
            }
        } catch {
            // Shared links have no activation gesture. Native fullscreen may
            // be denied even though normal authorized photo playback works.
        }
        // Permanent desktop capability fallback, owned by this viewer:
        // retain desktop stage geometry rather than mobile-only media rules.
        // Retire only with supported-browser proof that native entry is assured.
        if (overlay.hidden) return false;
        overlay.classList.add('is-css-fullscreen');
        scheduleLightboxZoomReclamp();
        debugLightbox('enter:fallback-css');
        if (!lightboxSlideshowActive && !lightboxPresentationIntro) showLightboxHud();
        return false;
    }

        /**
     * Exit native or CSS fullscreen and stop the same slideshow owner.
     * @returns {Promise<void>} Restore the ordinary viewer and release its shell.
     */
    async function exitLightboxFullscreen() {
        restoreWindowedLightboxState();
        if (!isMobileTouchDevice && document.fullscreenElement) {
            try {
                await document.exitFullscreen();
            } catch {
                // Ignore fullscreen exit failures.
            }
        }
        scheduleLightboxZoomReclamp();
        clearLightboxStageFocus();
        debugLightbox('exit');
    }

    /**
     * Restore the same viewer state after native, CSS or mobile fullscreen exit.
     * @returns {void} Dispose the split map and pending work, stop playback,
     *     clear fullscreen/HUD classes and remeasure the retained photograph.
     */
    function restoreWindowedLightboxState() {
        stopLightboxSlideshow();
        lightboxResources.prioritizeManualOriginal('');
        overlay.classList.remove('is-fullscreen');
        overlay.classList.remove('is-css-fullscreen');
        overlay.classList.remove('is-mobile-fullscreen');
        mobileFullscreenRequested = false;
        syncLightboxAdjacentProgress();
        setLightboxQualityLoading();
        syncManualLightboxTransitionControl();
        if (lightboxModePreparation) {
            cancelLightboxModePreparation();
            clearLightboxNavigationPending();
        }
        if (!overlay.hidden) {
            const index = lightboxNavigation.index;
            if (displayedLightboxPhoto) syncPictureStrip(displayedLightboxPhoto.index);
            // Apply the windowed policy to a pending fullscreen choice. An
            // already committed preview keeps its context when promotion stops.
            const pending = lightboxNavigationRequiresFull
                && isCurrentLightboxImageRequest(index, lightboxNavigation.generation)
                && !['displayed', 'failed'].includes(lightboxNavigation.phase);
            const installed = image.dataset.lightboxImageId === lightboxNavigation.imageId;
            const full = image.dataset.lightboxFullSource === '1';
            const needsFull = lightboxNeedsFullSource();
            if (pending && (lightboxTransitionRetargeted || frozenLightboxStageOpacity !== null)) {
                if (!installed || (needsFull && !full)) {
                    reopenLightboxWithSourcePolicy(index, needsFull);
                } else {
                    restoreDisplayedLightboxNavigation();
                    void waitForLightboxPresentation(lightboxNavigation.signal).then(painted => {
                        if (painted) reportDisplayedLightboxPhotoOpened();
                    });
                }
            } else if (pending && !needsFull) {
                if (!installed) {
                    reopenLightboxWithSourcePolicy(index);
                } else if (!full) {
                    restoreDisplayedLightboxNavigation();
                }
            } else {
                preloadAdjacentImages(index, false);
            }
        }
        overlay.classList.remove('is-ui-visible');
        hideLightboxHelpPanel();
        closeLightboxMapSplit();
        document.documentElement.classList.remove('has-mobile-lightbox');
        document.body.classList.remove('has-mobile-lightbox');
        scheduleLightboxZoomReclamp();
        clearLightboxStageFocus();
    }

        /**
     * Synchronize native fullscreen changes without dismissing a CSS-only shell.
     * @returns {void} Restore the normal viewer and dispose its map after native
     *     exit, or synchronize native entry without dismissing a CSS-only shell.
     */
    function syncLightboxFullscreenState() {
        if (isMobileTouchDevice) {
            positionLightboxDescriptionDialog();
            return;
        }
        if (!document.fullscreenElement
            && overlay.classList.contains('is-fullscreen')
            && !overlay.classList.contains('is-css-fullscreen')) {
            if (overlay.classList.contains('is-presentation-exclusive')) {
                close();
                return;
            }
            // Escape can be consumed by browser chrome without a page keydown.
            // Use exactly the same cleanup as F and the fullscreen control.
            restoreWindowedLightboxState();
            positionLightboxDescriptionDialog();
            debugLightbox('sync:browser-exit');
            return;
        }
        if (document.fullscreenElement === overlay) {
            overlay.classList.add('is-fullscreen');
            overlay.classList.remove('is-css-fullscreen');
            overlay.classList.remove('is-mobile-fullscreen');
            syncManualLightboxTransitionControl();
            updateLightboxDescriptionOverlay();
            document.documentElement.classList.remove('has-mobile-lightbox');
            document.body.classList.remove('has-mobile-lightbox');
            if (!lightboxSlideshowActive) overlay.classList.remove('is-ui-visible');
            scheduleLightboxZoomReclamp();
            positionLightboxDescriptionDialog();
            debugLightbox('sync:browser-enter');
        }
    }

        /**
     * Handles clear lightbox hud timer behavior for the gallery UI.
         * @returns {void} Cancels and clears the pending fullscreen HUD hide timer.
     */
    function clearLightboxHudTimer() {
        if (fullscreenHideTimer) {
            clearTimeout(fullscreenHideTimer);
            fullscreenHideTimer = null;
        }
    }

    /**
     * Keep fullscreen controls visible during active viewer interactions.
     * @return {boolean} True while Help, tag editing, slider drag or split-map navigation needs the HUD.
     */
    function shouldKeepLightboxHudVisible() {
        const quickTagPopoverOpen = overlay.querySelector(
            '[data-quick-photo-tag-popover]:not([hidden])',
        ) !== null;
        const descriptionEditorOpen = descriptionEditDialog?.open === true;
        const splitMapNavigation = !lightboxSlideshowActive
            && !overlay.classList.contains('is-mobile-fullscreen')
            && overlay.classList.contains('is-map-split');
        const slideshowSpeedDragging = lightboxSlideshowActive
            && lightboxSlideshowSpeedPointerActive;
        return isLightboxFullscreen() && (
            lightboxHelpPanel?.hidden === false
            || quickTagPopoverOpen || descriptionEditorOpen
            || splitMapNavigation || slideshowSpeedDragging || manualLightboxTransition.interacting
        );
    }

    /**
     * Return a human-friendly current map title fallback.
     *
     * @param {HTMLElement|null} card Active lightbox card, when available.
     * @param {string} fallback Final fallback text.
     * @return {string} Human-friendly title for map dialogs and split views.
     */
    function currentLightboxMapTitle(card, fallback = '') {
        const explicitTitle = String(card?.dataset.title || overlay.dataset.currentTitle || '').trim();
        if (explicitTitle !== '') {
            return explicitTitle;
        }
        const galleryTitle = currentLightboxGalleryMapTitle('').trim();
        const counterText = displayedLightboxPhoto && cards.length > 0
            ? `${displayedLightboxPhoto.index + 1} / ${cards.length}` : '';
        if (galleryTitle && counterText) {
            return `${galleryTitle}, ${counterText}`;
        }
        if (galleryTitle) {
            return galleryTitle;
        }
        if (counterText) {
            return counterText;
        }
        return fallback;
    }

        /**
     * Hide the fullscreen controls immediately without stopping slideshow playback.
         * @returns {void} Hides the fullscreen controls and clears their auto-hide timer.
     */
    function hideLightboxHud() {
        clearLightboxHudTimer();
        if (shouldKeepLightboxHudVisible()) {
            overlay.classList.add('is-ui-visible');
            return;
        }
        overlay.classList.remove('is-ui-visible');
    }

        /**
     * Handles show lightbox hud behavior for the gallery UI.
         * @returns {void} Reveals fullscreen controls and schedules their later dismissal.
     */
    function showLightboxHud() {
        clearLightboxHudTimer();
        overlay.classList.add('is-ui-visible');
        if (isLightboxFullscreen()) {
            if (shouldKeepLightboxHudVisible()) {
                return;
            }
            fullscreenHideTimer = window.setTimeout(() => {
                if (!shouldKeepLightboxHudVisible()) {
                    overlay.classList.remove('is-ui-visible');
                }
            }, isMobileTouchDevice ? 2400 : 1800);
        } else {
            overlay.classList.remove('is-ui-visible');
        }
    }

        /**
     * Keeps desktop pointer movement behavior without reopening the mobile HUD during a swipe.
     *
     * @param {PointerEvent|MouseEvent} event Browser pointer movement event.
         * @returns {void} Reveals controls for meaningful pointer movement over the fullscreen viewer.
     */
    function showLightboxHudFromPointerMove(event) {
        if (isActiveMobileLightbox() && isMobileLightboxStageEvent(event)) {
            return;
        }
        // A replaced stage or a newly hidden control can retarget events
        // under a stationary cursor. Only physical movement renews slideshow HUD.
        if (lightboxSlideshowActive
            && (!event.isTrusted || (!event.movementX && !event.movementY))) {
            return;
        }
        showLightboxHud();
    }

        /**
     * Toggle mobile fullscreen controls from a deliberate stage tap.
         * @returns {void} Toggles fullscreen HUD visibility from a deliberate stage interaction.
     */
    function toggleLightboxHud() {
        if (overlay.classList.contains('is-ui-visible')) {
            if (lightboxHelpPanel?.hidden === false) hideLightboxHelpPanel();
            clearLightboxHudTimer();
            overlay.classList.remove('is-ui-visible');
            return;
        }
        showLightboxHud();
    }

        /**
     * Handles schedule hide lightbox hud behavior for the gallery UI.
         * @returns {void} Schedules HUD hiding unless the viewer state requires controls to remain visible.
     */
    function scheduleHideLightboxHud() {
        if (!isLightboxFullscreen() || shouldKeepLightboxHudVisible()) {
            return;
        }
        clearLightboxHudTimer();
        fullscreenHideTimer = window.setTimeout(() => {
            if (isLightboxFullscreen() && !shouldKeepLightboxHudVisible()) {
                overlay.classList.remove('is-ui-visible');
            }
        }, LIGHTBOX_HUD_AUTO_HIDE_DELAY_MILLISECONDS);
    }

        /**
     * Handles update lightbox viewport mode behavior for the gallery UI.
         * @returns {void} Synchronizes mobile viewer classes and viewport CSS dimensions.
     */
    function updateLightboxViewportMode() {
        const mobileLightboxActive = overlay.classList.contains('is-mobile-fullscreen');
        document.documentElement.classList.toggle('has-mobile-lightbox', mobileLightboxActive);
        document.body.classList.toggle('has-mobile-lightbox', mobileLightboxActive);
        if (mobileLightboxActive) {
            updateMobileLightboxViewport();
        }
    }

        /**
     * Reports whether the CSS-only mobile viewer is currently active.
     * @return {boolean} True when mobile Chrome style gestures should be trapped by the lightbox.
     */
    function isActiveMobileLightbox() {
        return isMobileTouchDevice && !overlay.hidden;
    }

        /**
     * Reports whether an event belongs to the photo stage instead of the surrounding document.
     *
     * @param {Event} event Browser event to inspect.
     * @return {boolean} True when the event started from the image swipe surface.
     */
    function isMobileLightboxStageEvent(event) {
        const target = event.target instanceof Element ? event.target : null;
        return Boolean(target?.closest('[data-lightbox-stage]'));
    }

        /**
     * Prevents mobile Chrome from scrolling or swiping the page behind the lightbox.
     *
     * @param {TouchEvent} event Browser touch movement event.
     * @returns {void} Suppress scrolling only in the active photo stage.
     */
    function preventMobileLightboxPageGesture(event) {
        if (!isActiveMobileLightbox()) return;
        const target = event.target instanceof Element ? event.target : null;
        // The photo page's touch guard must not intercept the independent
        // OFP modal's native scrolling or unrelated page/overlay controls.
        if (!target || !overlay.contains(target) || target.closest('.simbrief-ofp-dialog')) return;
        if (target.closest('.lightbox-meta, .lightbox-map-split, .lightbox-hud')) {
            return;
        }
        event.preventDefault();
    }

        /**
     * Handles clear touch gesture behavior for the gallery UI.
         * @returns {void} Releases the captured touch pointer and clears gesture state.
     */
    function clearTouchGesture() {
        if (touchGesture && touchGesture.pointerId !== null && touchGesture.captureElement) {
            try {
                touchGesture.captureElement.releasePointerCapture?.(touchGesture.pointerId);
            } catch {
                // Ignore pointer capture release failures from older mobile engines.
            }
        }
        touchGesture = null;
    }

        /**
     * Reset the CSS variables/classes used to render mobile swipe drag feedback.
     *
     * @param {boolean} animate Whether the stage should glide back to center.
         * @returns {void} Clears swipe drag state and optionally animates the stage back to center.
     */
    function resetMobileSwipeVisuals(animate = true) {
        if (mobileSwipeVisualTimer) {
            window.clearTimeout(mobileSwipeVisualTimer);
            mobileSwipeVisualTimer = 0;
        }
        overlay.classList.remove('is-swipe-dragging');
        overlay.style.setProperty('--lightbox-swipe-x', '0px');
        overlay.style.setProperty('--lightbox-swipe-progress', '0');
        if (!animate) {
            overlay.classList.remove('is-swipe-settling');
            return;
        }
        overlay.classList.add('is-swipe-settling');
        mobileSwipeVisualTimer = window.setTimeout(() => {
            mobileSwipeVisualTimer = 0;
            overlay.classList.remove('is-swipe-settling');
        }, MOBILE_SWIPE_SETTLE_DURATION_MILLISECONDS);
    }

        /**
     * Move the active mobile image under the user's finger without letting it leave the stage too far.
     *
     * @param {number} offsetX Horizontal drag distance in pixels.
     * @returns {void} Updates the CSS swipe translation and progress variables.
     */
    function setMobileSwipeOffset(offsetX) {
        const stageWidth = Math.max(1, stageLink?.clientWidth || overlay.clientWidth || window.innerWidth || 1);
        const maxOffset = Math.max(72, Math.min(180, stageWidth * 0.36));
        const visualOffset = Math.max(-maxOffset, Math.min(maxOffset, offsetX));
        const progress = Math.min(1, Math.abs(visualOffset) / maxOffset);
        overlay.style.setProperty('--lightbox-swipe-x', `${Math.round(visualOffset)}px`);
        overlay.style.setProperty('--lightbox-swipe-progress', progress.toFixed(3));
    }

    /**
     * Hand an accepted mobile swipe to the same transition policy as toolbar navigation.
     *
     * @param {number} dx Final horizontal movement in pixels.
     * @returns {void} Clears drag feedback and selects the adjacent photo immediately.
     */
    function commitMobileSwipe(dx) {
        const direction = dx < 0 ? 1 : -1;
        resetMobileSwipeVisuals(false);
        step(direction, {revealHud: false, telemetryTrigger: 'swipe'});
    }

        /**
     * Handles start touch gesture behavior for the gallery UI.
     *
     * @param {TouchEvent|PointerEvent} event Value supplied by the caller or event context.
     * @returns {void} Capture a navigation swipe candidate or release it to pinch.
     */
    function startTouchGesture(event) {
        if (!isActiveMobileLightbox() || initialLightboxLoadActive || cards.length <= 1 || lightboxZoomState.scale > LIGHTBOX_ZOOM_MIN_SCALE) {
            return;
        }
        if (event.touches && event.touches.length > 1) {
            clearTouchGesture();
            resetMobileSwipeVisuals(false);
            return;
        }
        if (event.type === 'pointerdown' && (event.pointerType === 'mouse' || event.button !== 0 || event.isPrimary === false)) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (!target?.closest('[data-lightbox-stage]') || isLightboxZoomControlTarget(target)) {
            return;
        }
        const point = lightboxGesturePoint(event);
        if (!point) {
            return;
        }
        event.preventDefault();
        resetMobileSwipeVisuals(false);
        const captureElement = event.currentTarget instanceof Element ? event.currentTarget : stageLink;
        touchGesture = {
            pointerId: event.type === 'pointerdown' ? event.pointerId : null,
            captureElement,
            startX: point.clientX,
            startY: point.clientY,
            lastX: point.clientX,
            lastY: point.clientY,
            startedAt: Date.now(),
            active: true,
            horizontalIntent: false,
            verticalIntent: false,
            moved: false,
        };
        if (touchGesture.pointerId !== null && captureElement) {
            try {
                captureElement.setPointerCapture?.(touchGesture.pointerId);
            } catch {
                // Pointer capture is best-effort on mobile browsers.
            }
        }
    }

        /**
     * Handles track touch gesture behavior for the gallery UI.
     *
     * @param {TouchEvent|PointerEvent} event Mobile pointer or touch event to read.
         * @returns {void} Updates the active mobile swipe candidate from the current input event.
     */
    function trackTouchGesture(event) {
        if (!touchGesture || !touchGesture.active) {
            return;
        }
        if (event.touches && event.touches.length > 1) {
            resetMobileSwipeVisuals();
            clearTouchGesture();
            return;
        }
        if (touchGesture.pointerId !== null && event.pointerId !== touchGesture.pointerId) {
            return;
        }
        const point = lightboxGesturePoint(event);
        if (!point) {
            return;
        }
        touchGesture.lastX = point.clientX;
        touchGesture.lastY = point.clientY;
        const dx = touchGesture.lastX - touchGesture.startX;
        const dy = touchGesture.lastY - touchGesture.startY;
        const absDx = Math.abs(dx);
        const absDy = Math.abs(dy);
        event.preventDefault();
        if (absDx > 6 || absDy > 6) {
            touchGesture.moved = true;
        }
        if (!touchGesture.horizontalIntent && !touchGesture.verticalIntent) {
            if (absDx > 8 && absDx > absDy * 0.8) {
                touchGesture.horizontalIntent = true;
                overlay.classList.add('is-swipe-dragging');
                hideLightboxHud();
            } else if (absDy > 24 && absDy > absDx * 1.6) {
                touchGesture.verticalIntent = true;
            }
        }
        if (touchGesture.horizontalIntent) {
            setMobileSwipeOffset(dx);
        }
    }

        /**
     * Handles finish touch gesture behavior for the gallery UI.
     *
     * @param {TouchEvent|PointerEvent} event Value supplied by the caller or event context.
     * @returns {void} Complete a swipe without activating it after pinch or pan.
     */
    function finishTouchGesture(event) {
        if (!touchGesture || !touchGesture.active) return;
        if (lightboxZoomPinch || lightboxZoomState.scale > LIGHTBOX_ZOOM_MIN_SCALE) {
            clearTouchGesture();
            resetMobileSwipeVisuals(false);
            return;
        }
        if (touchGesture.pointerId !== null && event.pointerId !== touchGesture.pointerId) {
            return;
        }
        const point = lightboxGesturePoint(event) || {clientX: touchGesture.lastX, clientY: touchGesture.lastY};
        const dx = point.clientX - touchGesture.startX;
        const dy = point.clientY - touchGesture.startY;
        const absDx = Math.abs(dx);
        const absDy = Math.abs(dy);
        const elapsed = Math.max(1, Date.now() - touchGesture.startedAt);
        const velocityX = absDx / elapsed;
        const stageWidth = Math.max(1, stageLink?.clientWidth || overlay.clientWidth || window.innerWidth || 1);
        const distanceThreshold = Math.max(30, Math.min(72, stageWidth * 0.12));
        const hadHorizontalIntent = touchGesture.horizontalIntent;
        const hadMovement = touchGesture.moved;
        clearTouchGesture();
        const isSwipe = (hadHorizontalIntent || absDx > distanceThreshold)
            && absDx >= distanceThreshold
            && absDx > absDy * 0.62
            && (absDx > distanceThreshold * 1.35 || velocityX >= 0.22);
        if (!isSwipe) {
            resetMobileSwipeVisuals(Boolean(hadMovement));
            if (hadMovement) {
                suppressNextStageClick = true;
            } else if (isActiveMobileLightbox()) {
                event.preventDefault();
                event.stopPropagation();
                suppressNextStageClick = true;
                toggleLightboxHud();
            }
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        suppressNextStageClick = true;
        hideLightboxHud();
        commitMobileSwipe(dx);
    }

        /**
     * Handles lightbox gesture point behavior for the gallery UI.
     *
     * @param {TouchEvent|PointerEvent} event Mobile pointer or touch event to read.
     * @returns {Touch|MouseEvent|null} First available touch point, mouse-like event, or null when coordinates are absent.
     */
    function lightboxGesturePoint(event) {
        if (event.changedTouches && event.changedTouches.length > 0) {
            return event.changedTouches[0];
        }
        if (event.touches && event.touches.length > 0) {
            return event.touches[0];
        }
        if (typeof event.clientX === 'number' && typeof event.clientY === 'number') {
            return event;
        }
        return null;
    }

        /**
     * Handles detect mobile touch device behavior for the gallery UI.
     * @returns {boolean} Whether coarse pointer input or touch points are available.
     */
    function detectMobileTouchDevice() {
        // hasTouch stores state or configuration for the gallery front-end flow.
        const hasTouch = navigator.maxTouchPoints > 0 || window.matchMedia?.('(pointer: coarse)').matches;
        if (!hasTouch) {
            return false;
        }
        // userAgent stores state or configuration for the gallery front-end flow.
        const userAgent = navigator.userAgent || '';
        return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini|Mobile/i.test(userAgent)
            || (/Macintosh/i.test(userAgent) && navigator.maxTouchPoints > 1);
    }

        /**
     * Handles debug lightbox behavior for the gallery UI.
     *
     * @param {string} message Bounded diagnostic message.
     * @param {Record<string,string|number|boolean|null>} [details={}] Small non-secret diagnostic fields.
         * @returns {void} Writes a bounded debug message only when lightbox debugging is enabled.
     */
    function debugLightbox(message, details = {}) {
        if (!isLightboxDebugEnabled) {
            return;
        }
        console.debug('[lightbox]', message, details);
    }

        /**
     * Handles detect lightbox debug flag behavior for the gallery UI.
     * @returns {boolean} Whether the URL query or guarded local setting enables diagnostics.
     */
    function detectLightboxDebugFlag() {
        if (new URLSearchParams(window.location.search).has('lightbox_debug')) {
            return true;
        }
        try {
            return window.localStorage.getItem('lightbox_debug') === '1';
        } catch {
            return false;
        }
    }


    // Function `setupGpsMaps` executes this focused behavior.
    /**
     * Handle setup gps maps.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {AbortSignal} signal Lifecycle signal that removes the map-action listener.
     * @returns {void} Installs the lifecycle-scoped click handler for photo and gallery map actions.
     */
    function setupGpsMaps(signal) {
        document.addEventListener('click', async (event) => {
            if (signal.aborted) {
                return;
            }
            if (!(event.target instanceof Element)) {
                return;
            }
            // Capture map popup photo actions before Leaflet can contain the click
            // inside its map DOM. Both body-level and fullscreen split maps therefore
            // enter the same navigation pipeline.
            const mapPhotoLink = event.target.closest('[data-map-open-photo], [data-map-photo-page-url]');
            if (mapPhotoLink) {
                event.preventDefault();
                event.stopPropagation();
                scheduleMapPhotoLinkNavigation(mapPhotoLink);
                return;
            }
            // Variable `photoButton` stores this steps working value.
            const photoButton = event.target.closest('[data-photo-map]');
            if (photoButton) {
                // The photo pin is rendered inside the clickable image card.
                // Stop the card click handler as early as possible so the pin
                // opens the map directly instead of opening the photo lightbox.
                event.preventDefault();
                event.stopPropagation();
                // Variable `card` stores this steps working value.
                const card = photoButton.closest('[data-lightbox-image]');
                await openPhotoMapFromJson(photoButton.dataset.mapPoint || lightboxMapPointForCard(card));
                return;
            }
            // Variable `galleryButton` stores this steps working value.
            const galleryButton = event.target.closest('[data-gallery-map-url]');
            if (galleryButton) {
                event.preventDefault();
                event.stopPropagation();
                await openGalleryMap(galleryButton.dataset.galleryMapUrl || '', galleryButton.dataset.galleryMapTitle || i18n('lightbox.gallery_map', 'Gallery map'));
            }
        }, {capture: true, signal});
    }

    // Function `openPhotoMapFromJson` executes this focused behavior.
    /**
     * Open photo map from json.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {string} json Serialized photo map-point or route payload from the card.
     * @returns {Promise<void>} Parses a card map payload and displays it when valid.
     */
    async function openPhotoMapFromJson(json) {
        if (!json) {
            return;
        }
        const mapConfig = document.querySelector('[data-lightbox-config]');
        const mapRefresh = lightboxOrderRefreshGeneration;
        try {
            // payload stores the marker or map payload read from a data attribute.
            const payload = JSON.parse(json);
            const mapPayload = await photoMapPayloadWithGalleryRoute(normalizeMapPayload(payload));
            if (controller.signal.aborted || mapRefresh !== lightboxOrderRefreshGeneration
                || mapConfig !== document.querySelector('[data-lightbox-config]')) {
                return;
            }
            openMapOverlay(mapPayload.title || i18n('lightbox.photo_location', 'Photo location'), mapPayload.points, mapPayload);
        } catch {
            // Invalid rendered JSON should not break the gallery UI.
        }
    }

        /**
     * Return the gallery-level map endpoint from the freshest rendered markup.
     *
     * Public gallery content can be replaced by admin-side AJAX tools. Reading the
     * current DOM avoids stale setup-time values when a gallery route was added or
     * changed without a full browser restart.
     * @return {string} Gallery map JSON endpoint, or an empty string.
     */
    function currentLightboxGalleryMapUrl() {
        const configUrl = String(document.querySelector('[data-lightbox-config]')?.dataset.lightboxGalleryMapUrl || '').trim();
        if (configUrl !== '') {
            return configUrl;
        }
        const overlayUrl = String(overlay?.dataset.lightboxGalleryMapUrl || '').trim();
        if (overlayUrl !== '') {
            return overlayUrl;
        }
        return String(document.querySelector('[data-gallery-map-url]')?.dataset.galleryMapUrl || lightboxGalleryMapUrl || '').trim();
    }

        /**
     * Return the gallery-level map title from the freshest rendered markup.
     *
     * @param {string} fallback Title used when no rendered title exists.
     * @return {string} Human-readable map title.
     */
    function currentLightboxGalleryMapTitle(fallback = i18n('lightbox.gallery_map', 'Gallery map')) {
        const configTitle = String(document.querySelector('[data-lightbox-config]')?.dataset.lightboxGalleryMapTitle || '').trim();
        if (configTitle !== '') {
            return configTitle;
        }
        const overlayTitle = String(overlay?.dataset.lightboxGalleryMapTitle || '').trim();
        if (overlayTitle !== '') {
            return overlayTitle;
        }
        return String(document.querySelector('[data-gallery-map-url]')?.dataset.galleryMapTitle || lightboxGalleryMapTitle || fallback).trim();
    }

        /**
     * Return whether a gallery-level route or marker map can be opened.
     * @return {boolean} True when a gallery map endpoint is present.
     */
    function hasLightboxGalleryMapPayload() {
        return currentLightboxGalleryMapUrl() !== '';
    }

        /**
     * Return whether the shared map UI can be opened from the current lightbox.
     * @return {boolean} True when EXIF maps are enabled or gallery route data exist.
     */
    function sharedLightboxMapUiAvailable() {
        return lightboxMapsEnabled || hasLightboxGalleryMapPayload();
    }

    // Function `fetchGalleryMapPayload` executes this focused behavior.
    /**
     * Fetch gallery map payload.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {string} url URL used by this workflow.
      * @param {string} title Fallback title for a payload without its own title.
     * @returns {Promise<NormalizedGalleryMapPayload|null>} Normalized route payload, or null for a missing endpoint or failed response.
     */
    async function fetchGalleryMapPayload(url = '', title = '') {
        const endpointUrl = String(url || currentLightboxGalleryMapUrl()).trim();
        if (!endpointUrl) {
            return null;
        }
        const nextConfig = document.querySelector('[data-lightbox-config]');
        if (galleryMapConfig !== nextConfig) {
            lightboxGalleryMapPayloadPromises.clear();
            galleryMapConfig = nextConfig;
        }
        if (lightboxGalleryMapPayloadPromises.has(endpointUrl)) {
            return lightboxGalleryMapPayloadPromises.get(endpointUrl);
        }
        const fetchPromise = fetch(endpointUrl, {
            headers: {'Accept': 'application/json'},
            cache: 'no-store',
            signal: controller.signal,
        }).then(async (response) => {
            if (!response.ok) {
                return null;
            }
            const payload = await response.json();
            if (controller.signal.aborted || lightboxGalleryMapPayloadPromises.get(endpointUrl) !== fetchPromise) {
                return null;
            }
            const mapPayload = normalizeMapPayload(payload);
            mapPayload.endpointUrl = endpointUrl;
            if (!mapPayload.title) {
                mapPayload.title = title || currentLightboxGalleryMapTitle(i18n('lightbox.gallery_map', 'Gallery map'));
            }
            return mapPayload;
        }).catch(() => null);
        lightboxGalleryMapPayloadPromises.set(endpointUrl, fetchPromise);
        fetchPromise.then((payload) => {
            if (!payload && lightboxGalleryMapPayloadPromises.get(endpointUrl) === fetchPromise) {
                lightboxGalleryMapPayloadPromises.delete(endpointUrl);
            }
        });
        return fetchPromise;
    }

    // Function `openGalleryMap` executes this focused behavior.
    /**
     * Open gallery map.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {string} url URL used by this workflow.
     * @param {string} title Fallback title for the map payload.
     * @returns {Promise<void>} Loads and displays the gallery map when it has renderable points.
     */
    async function openGalleryMap(url = '', title = '') {
        const payload = await fetchGalleryMapPayload(url, title || currentLightboxGalleryMapTitle(i18n('lightbox.gallery_map', 'Gallery map')));
        if (!payload || !payload.points.length) {
            return;
        }
        openMapOverlay(payload.title || title || currentLightboxGalleryMapTitle(i18n('lightbox.gallery_map', 'Gallery map')), payload.points, payload);
    }

    // Function `ensureLeaflet` executes this focused behavior.
    /**
     * Ensure leaflet.
     *
     * Used by browser-side gallery behavior.
     *
     * @returns {Promise<void>} Resolves when Leaflet is already available or its assets have loaded.
     */
    function ensureLeaflet() {
        if (window.L && document.querySelector('link[data-gallery-leaflet-css]')) {
            configureLeafletMarkerIcon();
            return Promise.resolve();
        }
        if (window.galleryLeafletLoading) {
            return window.galleryLeafletLoading;
        }

        // Leaflet depends on its stylesheet for tile-pane positioning and image
        // state during zoom/fullscreen transitions. The app keeps a local CSS
        // fallback below, but loading the official stylesheet first prevents
        // Chromium fullscreen from showing stale tile panes as a visible grid.
        window.galleryLeafletLoading = Promise.all([
            ensureLeafletStylesheet(),
            ensureLeafletScript(),
        ]).then(() => {
            configureLeafletMarkerIcon();
        }).catch((error) => {
            window.galleryLeafletLoading = null;
            throw error;
        });

        return window.galleryLeafletLoading;
    }

    // Function `ensureLeafletStylesheet` executes this focused behavior.
    /**
     * Ensure leaflet stylesheet.
     *
     * Used by browser-side gallery behavior.
     *
     * @returns {Promise<void>} Resolves after stylesheet load or failure; stylesheet failure is tolerated.
     */
    function ensureLeafletStylesheet() {
        // existingStylesheet stores state or configuration for the gallery front-end flow.
        const existingStylesheet = document.querySelector('link[data-gallery-leaflet-css]');
        if (existingStylesheet) {
            return Promise.resolve();
        }

        return new Promise((resolve) => {
            // Variable `stylesheet` stores this steps working value.
            const stylesheet = document.createElement('link');
            stylesheet.rel = 'stylesheet';
            stylesheet.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
            stylesheet.integrity = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';
            stylesheet.crossOrigin = '';
            stylesheet.dataset.galleryLeafletCss = 'true';
            stylesheet.onload = () => resolve();
            stylesheet.onerror = () => resolve();
            document.head.append(stylesheet);
        });
    }

    // Function `configureLeafletMarkerIcon` executes this focused behavior.
    /**
     * Handle configure leaflet marker icon.
     *
     * Used by browser-side gallery behavior.
     * @returns {void} Sets explicit Leaflet default marker asset URLs when Leaflet is available.
     */
    function configureLeafletMarkerIcon() {
        if (!window.L || !L.Icon || !L.Icon.Default) {
            return;
        }

        // Leaflet normally detects its default marker image URLs from leaflet.css.
        // The gallery markers below use L.divIcon() and are intentionally independent
        // from these PNG files. Keep explicit upstream URLs only for any legacy/default
        // L.Icon.Default usage elsewhere in the page.
        L.Icon.Default.mergeOptions({
            iconRetinaUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-icon-2x.png',
            iconUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-icon.png',
            shadowUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-shadow.png',
        });
    }

    // Function `getGalleryMapMarkerIcon` executes this focused behavior.
    /**
     * Return gallery map marker icon.
     *
     * Used by browser-side gallery behavior.
     *
      * @param {Partial<GalleryMapPoint>} point Normalized photo or route marker role fields.
     * @returns {L.DivIcon|undefined} Cached marker icon, or undefined when Leaflet is not loaded.
     */
    function getGalleryMapMarkerIcon(point = {}) {
        if (!window.L || !L.divIcon) {
            return undefined;
        }

        const markerRole = mapPointMarkerRole(point);
        window.galleryMapMarkerIcons = window.galleryMapMarkerIcons || {};
        if (!window.galleryMapMarkerIcons[markerRole]) {
            const isActivePhoto = markerRole === 'active-photo';
            const isRouteVia = markerRole === 'route-via';
            const iconSize = isActivePhoto ? [32, 46] : (isRouteVia ? [8, 8] : [26, 40]);
            const iconAnchor = isActivePhoto ? [16, 39] : (isRouteVia ? [4, 4] : [13, 31]);
            const popupAnchor = isActivePhoto ? [0, -35] : (isRouteVia ? [0, -7] : [0, -27]);
            window.galleryMapMarkerIcons[markerRole] = L.divIcon({
                className: `gallery-leaflet-marker gallery-leaflet-marker--${markerRole}`,
                html: '<span class="gallery-leaflet-marker-shadow" aria-hidden="true"></span><span class="gallery-leaflet-marker-tail" aria-hidden="true"></span><span class="gallery-leaflet-marker-pin" aria-hidden="true"></span>',
                iconAnchor,
                iconSize,
                popupAnchor,
            });
        }

        return window.galleryMapMarkerIcons[markerRole];
    }

        /**
     * Build a stable runtime key for one map view.
     *
     * @param {string} scope Caller scope, such as overlay or fullscreen-split.
      * @param {GalleryMapPayload} mapPayload Normalized map payload; defaults to an empty payload.
     * @param {GalleryMapPoint[]} points Normalized fallback point list.
     * @return {string} Runtime-only viewport key.
     */
    function mapViewportKey(scope, mapPayload = {}, points = []) {
        const endpoint = String(mapPayload.endpointUrl || mapPayload.endpoint_url || '').trim();
        if (endpoint !== '') {
            return `${scope}:endpoint:${endpoint}`;
        }

        const normalizedPoints = normalizeMapPoints(points.length ? points : (mapPayload.points || []));
        const geometryPoints = normalizeMapPoints(mapPayload.geometry?.points || []);
        const keyPoints = geometryPoints.length > 0 ? geometryPoints : normalizedPoints;
        const coordinates = keyPoints.map((point) => `${point.lat.toFixed(6)},${point.lng.toFixed(6)}`).join('|');
        const sourceType = String(mapPayload.sourceType || mapPayload.source_type || 'map');
        const renderPath = mapPayload.renderPath === true || mapPayload.render_path === true ? 'path' : 'points';
        return `${scope}:${sourceType}:${renderPath}:${coordinates}`;
    }

        /**
     * Return the saved center and zoom for a runtime map view.
     *
     * @param {string} viewKey Runtime viewport key.
     * @return {{center: Array, zoom: number} |null} Saved viewport, or null.
     */
    function savedMapViewport(viewKey) {
        const saved = galleryLeafletViewportState.get(viewKey);
        if (!saved || !Array.isArray(saved.center) || !Number.isFinite(saved.zoom)) {
            return null;
        }
        return saved;
    }

        /**
     * Persist the current user-chosen Leaflet viewport in runtime memory.
     *
     * @param {L.Map} map Leaflet map instance.
     * @param {string} viewKey Runtime viewport key.
     * @returns {void} Saves this map's current center and zoom in memory.
     */
    function saveMapViewport(map, viewKey) {
        if (!isUsableLeafletMap(map) || map.galleryViewportSuppressSave) {
            return;
        }
        const center = map.getCenter();
        const zoom = map.getZoom();
        if (!center || !Number.isFinite(center.lat) || !Number.isFinite(center.lng) || !Number.isFinite(zoom)) {
            return;
        }
        map.galleryViewportUserAdjusted = true;
        galleryLeafletViewportState.set(viewKey, {center: [center.lat, center.lng], zoom});
    }

        /**
     * Run a map viewport change without recording it as a user preference.
     *
     * @param {L.Map} map Leaflet map instance.
      * @param {function():void} callback Leaflet viewport operation to invoke synchronously.
         * @returns {void} Runs a map change while suppressing persistence of its synchronous move events.
     */
    function setMapViewportSilently(map, callback) {
        map.galleryViewportSuppressSave = true;
        try {
            callback();
        } finally {
            window.setTimeout(() => {
                if (map) {
                    map.galleryViewportSuppressSave = false;
                }
            }, MAP_VIEWPORT_SAVE_SUPPRESSION_TASK_DELAY_MILLISECONDS);
        }
    }

        /**
     * Fit one map to its available coordinates.
     *
     * @param {L.Map} map Leaflet map instance.
     * @param {Array<[number,number]>} bounds Map points in latitude/longitude order.
     * @param {LightboxMapFitOptions} options Options forwarded to Leaflet fitBounds.
         * @returns {void} Fits the map to one point or the supplied multi-point bounds.
     */
    function fitMapToBounds(map, bounds, options = {}) {
        if (bounds.length === 1) {
            map.setView(bounds[0], 15, {animate: false});
        } else if (bounds.length > 1) {
            map.fitBounds(bounds, {...options, animate: false});
        }
    }

        /**
     * Return the active photo GPS point that can be kept centered on the map.
     *
      * @param {GalleryMapPayload} mapPayload Normalized map metadata; defaults to an empty payload.
     * @param {GalleryMapPoint[]} points Normalized fallback point list.
     * @returns {GalleryMapPoint|null} Active photo point, or the sole point when exactly one exists.
     */
    function mapCurrentLocationPoint(mapPayload = {}, points = []) {
        const payloadActivePoints = normalizeMapPoints(mapPayload.activePoint ? [mapPayload.activePoint] : []);
        if (payloadActivePoints.length > 0) {
            return payloadActivePoints[0];
        }

        const normalizedPoints = normalizeMapPoints(points.length ? points : (mapPayload.points || []));
        const activePoint = normalizedPoints.find((point) => mapPointMarkerRole(point) === 'active-photo');
        if (activePoint) {
            return activePoint;
        }

        return normalizedPoints.length === 1 ? normalizedPoints[0] : null;
    }

        /**
     * Center the map on one point while preserving the current zoom level.
     *
     * @param {L.Map} map Leaflet map instance.
     * @param {GalleryMapPoint|null} point Normalized point with latitude and longitude.
         * @returns {void} Centers the map at the point while preserving its current zoom.
     */
    function centerMapOnCurrentLocation(map, point) {
        if (!point || !Number.isFinite(point.lat) || !Number.isFinite(point.lng)) {
            return;
        }
        const zoom = Number.isFinite(map.getZoom()) ? map.getZoom() : 15;
        map.setView([point.lat, point.lng], zoom, {animate: false});
    }

        /**
     * Save the current viewport with a forced center point and the map's current zoom.
     *
     * @param {L.Map} map Leaflet map instance.
     * @param {string} viewKey Runtime viewport key.
     * @param {GalleryMapPoint|null} point Normalized point with latitude and longitude.
         * @returns {void} Stores the current map zoom with the supplied photo point as its center.
     */
    function saveMapViewportWithCurrentLocation(map, viewKey, point) {
        if (!viewKey || !point || !Number.isFinite(point.lat) || !Number.isFinite(point.lng) || !Number.isFinite(map.getZoom())) {
            return;
        }
        map.galleryViewportUserAdjusted = true;
        galleryLeafletViewportState.set(viewKey, {center: [point.lat, point.lng], zoom: map.getZoom()});
    }

        /**
     * Apply the stored viewport, or the automatic map fit, with optional current-location centering.
     *
     * @param {L.Map} map Leaflet map instance.
     * @param {Array<[number,number]>} bounds Map points in latitude/longitude order.
     * @param {LightboxMapFitOptions} options Options forwarded to Leaflet fitBounds.
     * @param {string} viewKey Runtime viewport key.
     * @param {GalleryMapPoint|null} currentLocationPoint Active photo GPS point.
         * @returns {void} Applies the saved viewport or the automatic fit and optional current-point center.
     */
    function applyMapViewport(map, bounds, options, viewKey = '', currentLocationPoint = null) {
        const saved = viewKey ? savedMapViewport(viewKey) : null;
        const followCurrentLocation = galleryLeafletFollowCurrentLocationState.enabled && currentLocationPoint;

        if (saved && followCurrentLocation) {
            map.setView([currentLocationPoint.lat, currentLocationPoint.lng], saved.zoom, {animate: false});
            return;
        }
        if (saved) {
            map.setView(saved.center, saved.zoom, {animate: false});
            return;
        }

        fitMapToBounds(map, bounds, options);
        if (followCurrentLocation) {
            centerMapOnCurrentLocation(map, currentLocationPoint);
        }
    }

        /**
     * Add explicit reset, zoom in, zoom out, and current-location controls to one Leaflet map.
     *
     * @param {L.Map} map Leaflet map instance.
     * @param {Array<[number,number]>} bounds Map points in latitude/longitude order.
     * @param {LightboxMapFitOptions} options Options forwarded to Leaflet fitBounds.
      * @param {function():boolean} isCurrent Guard checking whether this map is still current.
     * @param {string} viewKey Runtime viewport key.
      * @param {GalleryMapPoint|null} currentLocationPoint Active photo GPS point.
     * @returns {void} Adds controls and records current-location preference in the map runtime.
     */
    function addMapViewportControls(map, bounds, options, isCurrent, viewKey, currentLocationPoint = null) {
        const ViewportControl = L.Control.extend({
            options: {position: 'topleft'},
            /**
             * Build and return the Leaflet viewport-control container.
             * @returns {HTMLElement} Leaflet control container with viewport buttons.
             */
            onAdd() {
                const container = L.DomUtil.create('div', 'gallery-map-viewport-control ui-surface ui-surface--media');
                const resetButton = createMapControlButton(i18n('lightbox.reset', 'Reset'), i18n('lightbox.reset_map_zoom', 'Reset map zoom'), () => {
                    if (!isUsableLeafletMap(map, isCurrent) || bounds.length === 0) {
                        return;
                    }
                    galleryLeafletViewportState.delete(viewKey);
                    map.galleryViewportUserAdjusted = false;
                    map.invalidateSize(false);
                    setMapViewportSilently(map, () => applyMapViewport(map, bounds, options, viewKey, currentLocationPoint));
                });
                const zoomInButton = createMapControlButton('+', i18n('lightbox.zoom_in', 'Zoom in'), () => map.zoomIn());
                const zoomOutButton = createMapControlButton('-', i18n('lightbox.zoom_out', 'Zoom out'), () => map.zoomOut());
                zoomInButton.classList.add('ui-button--icon');
                zoomOutButton.classList.add('ui-button--icon');
                const followControl = createMapCheckboxControl(
                    i18n('lightbox.keep_current_centered', 'Keep current centered'),
                    galleryLeafletFollowCurrentLocationState.enabled,
                    (checked) => {
                        galleryLeafletFollowCurrentLocationState.enabled = checked;
                        if (!checked || !isUsableLeafletMap(map, isCurrent) || !currentLocationPoint) {
                            return;
                        }
                        setMapViewportSilently(map, () => centerMapOnCurrentLocation(map, currentLocationPoint));
                        saveMapViewportWithCurrentLocation(map, viewKey, currentLocationPoint);
                    }
                );
                container.append(resetButton, zoomInButton, zoomOutButton, followControl);
                L.DomEvent.disableClickPropagation(container);
                L.DomEvent.disableScrollPropagation(container);
                return container;
            },
        });
        map.addControl(new ViewportControl());
    }

        /**
     * Create one Leaflet viewport control button.
     *
     * @param {string} label Visible button label.
     * @param {string} title Accessible button title.
      * @param {function():void} onClick Click handler invoked after suppressing the event.
     * @return {HTMLButtonElement} Prepared control button.
     */
    function createMapControlButton(label, title, onClick) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'ui-button ui-button--quiet';
        button.textContent = label;
        button.title = title;
        button.setAttribute('aria-label', title);
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            onClick();
        });
        return button;
    }

    /**
     * Create one Leaflet checkbox control.
     *
     * @param {string} labelText Visible label text.
     * @param {boolean} checked Whether the checkbox starts enabled.
     * @param {function(boolean):void} onChange Handler receiving the checked state.
     * @return {HTMLLabelElement} Prepared checkbox label.
     */
    function createMapCheckboxControl(labelText, checked, onChange) {
        const label = document.createElement('label');
        label.className = 'gallery-map-viewport-checkbox';
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.className = 'ui-switch';
        input.checked = checked;
        input.setAttribute('aria-label', labelText);
        const text = document.createElement('span');
        text.textContent = labelText;
        input.addEventListener('change', (event) => {
            event.stopPropagation();
            onChange(input.checked);
        });
        label.addEventListener('click', (event) => event.stopPropagation());
        label.append(input, text);
        return label;
    }

    // Function `ensureLeafletScript` executes this focused behavior.
    /**
     * Ensure leaflet script.
     *
     * Used by browser-side gallery behavior.
     *
     * @returns {Promise<void>} Resolves when the script is available; rejects if its load fails.
     */
    function ensureLeafletScript() {
        if (window.L) {
            return Promise.resolve();
        }

        return new Promise((resolve, reject) => {
            // Variable `existingScript` stores this steps working value.
            const existingScript = document.querySelector('script[data-gallery-leaflet-js]');
            if (existingScript) {
                existingScript.addEventListener('load', () => resolve(), {once: true});
                existingScript.addEventListener('error', () => {
                    existingScript.remove();
                    reject(new Error(i18n('lightbox.leaflet_failed', 'Leaflet failed to load.')));
                }, {once: true});
                return;
            }

            // Variable `script` stores this steps working value.
            const script = document.createElement('script');
            script.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
            script.integrity = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
            script.crossOrigin = '';
            script.dataset.galleryLeafletJs = 'true';
            script.onload = () => resolve();
            script.onerror = () => {
                script.remove();
                reject(new Error(i18n('lightbox.leaflet_failed', 'Leaflet failed to load.')));
            };
            document.head.append(script);
        });
    }

    // Function `afterNextPaint` executes this focused behavior.
    /**
     * Handle after next paint.
     *
     * Used by browser-side gallery behavior.
     *
     * @returns {Promise<void>} Resolves after two animation frames.
     */
    function afterNextPaint() {
        return new Promise((resolve) => {
            requestAnimationFrame(() => {
                requestAnimationFrame(resolve);
            });
        });
    }

    // Function `openMapOverlay` executes this focused behavior.
    /**
     * Open the existing modal map and assign it the topmost focus layer.
     * @param {string} title Localized map title.
     * @param {GalleryMapPoint[]} points Authorized marker payloads.
     * @param {GalleryMapPayload} mapPayload Route geometry and source metadata.
     * @returns {Promise<void>} Renders the map, or leaves an empty map closed.
     */
    async function openMapOverlay(title, points, mapPayload = {}) {
        if (!Array.isArray(points) || points.length === 0) {
            return;
        }
        await ensureLeaflet();
        // Variable `overlay` stores this steps working value.
        let overlay = document.querySelector('[data-map-overlay]');
        if (!overlay) {
            overlay = document.createElement('div');
            overlay.className = 'map-overlay';
            overlay.dataset.mapOverlay = 'true';
            overlay.innerHTML = `<div class="map-dialog ui-surface ui-surface--media ui-surface--elevated">
                <header class="map-dialog-header">
                    <h2 data-map-title></h2>
                    <button type="button" class="map-close ui-button ui-button--quiet" data-map-close>${escapeHtml(i18n('lightbox.close', 'Close'))}</button>
                </header>
                <div class="map-canvas" data-map-canvas></div>
                <p class="muted map-attribution-note">${escapeHtml(i18n('lightbox.map_attribution_note', 'Map tiles by OpenStreetMap contributors. Heavy production traffic should use a dedicated tile provider.'))}</p>
            </div>`;
            document.body.append(overlay);
        }
        bindMapOverlayClose(overlay);
        overlay.hidden = false;
        overlay.setAttribute('aria-label', String(title));
        openPublicModal(overlay);
        document.body.classList.add('has-map-overlay');
        overlay.querySelector('[data-map-title]').textContent = title;

        // Wait until the overlay is painted. Leaflet reads the canvas size at
        // startup, so initializing it in the same task that unhides the modal
        // can produce partially offset tiles in Chromium-based browsers.
        await afterNextPaint();

        // Variable `canvas` stores this steps working value.
        const canvas = overlay.querySelector('[data-map-canvas]');
        await waitForElementSize(canvas);
        if (overlay.galleryLeafletMap) {
            overlay.galleryLeafletMap.remove();
            overlay.galleryLeafletMap = null;
        }
        canvas.innerHTML = '';

        // Variable `map` stores this steps working value.
        const map = L.map(canvas, {
            fadeAnimation: false,
            markerZoomAnimation: false,
            zoomAnimation: false,
            zoomControl: false,
        });
        overlay.galleryLeafletMap = map;

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors',
        }).addTo(map);

        // Variable `bounds` stores this steps working value.
        const bounds = renderLeafletMapPayload(map, points, mapPayload);

        const viewKey = mapViewportKey('overlay', mapPayload, points);
        const currentLocationPoint = mapCurrentLocationPoint(mapPayload, points);
        addMapViewportControls(map, bounds, {padding: [30, 30]}, () => overlay.galleryLeafletMap === map, viewKey, currentLocationPoint);
        map.on('zoomend moveend', () => saveMapViewport(map, viewKey));
        setInitialMapViewport(map, bounds, {padding: [30, 30]}, () => overlay.galleryLeafletMap === map, viewKey, currentLocationPoint);
        stabilizeMapAfterLayout(map, bounds, {padding: [30, 30]}, () => overlay.galleryLeafletMap === map, viewKey, currentLocationPoint);
    }

        /**
     * Normalize marker arrays and route payloads into one renderer contract.
     *
      * @param {unknown} payload Raw JSON value from PHP or a data attribute.
     * @returns {NormalizedGalleryMapPayload} Normalized marker/route data with an empty shape when JSON is invalid.
     */
    function normalizeMapPayload(payload) {
        if (Array.isArray(payload)) {
            return {title: '', points: normalizeMapPoints(payload), geometry: null, sourceType: 'exif_point'};
        }
        if (!payload || typeof payload !== 'object') {
            return {title: '', points: [], geometry: null, sourceType: ''};
        }
        if ((payload.lat ?? payload.latitude) !== undefined && (payload.lng ?? payload.longitude) !== undefined) {
            return {
                title: String(payload.title || payload.name || ''),
                points: normalizeMapPoints([payload]),
                geometry: null,
                sourceType: String(payload.source_type || payload.map_source_type || 'exif_point'),
            };
        }
        const points = normalizeMapPoints(payload.points || payload.geometry?.points || []);
        const sourceType = String(payload.source_type || payload.map_source_type || payload.sourceType || '');
        const renderPath = payload.render_path === true || payload.renderPath === true || payload.is_path === true || payload.isPath === true;
        const geometry = payload.geometry && typeof payload.geometry === 'object' ? {
            ...payload.geometry,
            points: normalizeMapPoints(payload.geometry.points || points),
        } : null;
        return {
            title: String(payload.title || ''),
            points,
            geometry,
            sourceType,
            renderPath,
        };
    }

        /**
     * Normalize point coordinates before passing them to Leaflet.
     *
      * @param {unknown} points Candidate point list.
     * @returns {GalleryMapPoint[]} Points with finite numeric latitude and longitude.
     */
    function normalizeMapPoints(points) {
        if (!Array.isArray(points)) {
            return [];
        }
        return points.map((point) => {
            if (!point || typeof point !== 'object') {
                return null;
            }
            const lat = Number(point.lat ?? point.latitude);
            const lng = Number(point.lng ?? point.longitude);
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                return null;
            }
            return {...point, lat, lng};
        }).filter(Boolean);
    }

        /**
     * Render markers and optional flight route geometry into an existing map.
     *
     * @param {L.Map} map Leaflet map instance.
     * @param {GalleryMapPoint[]} points Already normalized marker points.
     * @param {GalleryMapPayload} mapPayload Normalized map metadata.
     * @returns {Array<[number,number]>} Bounds collected from valid route points in latitude/longitude order.
     */
    function renderLeafletMapPayload(map, points, mapPayload = {}) {
        const normalizedPoints = normalizeMapPoints(points);
        const bounds = [];
        const linePoints = normalizeMapPoints(mapPayload.geometry?.type === 'polyline' ? mapPayload.geometry.points : []);
        const routePoints = linePoints.length > 1
            ? linePoints
            : (shouldRenderPathForPayload(mapPayload, normalizedPoints) ? normalizedPoints : []);
        if (routePoints.length > 1) {
            L.polyline(routePoints.map((point) => [point.lat, point.lng]), {
                className: 'gallery-leaflet-route-line',
                color: '#2563eb',
                opacity: 0.92,
                smoothFactor: 1,
                weight: 4,
            }).addTo(map);
        }
        normalizedPoints.forEach((point, index) => {
            const markerRole = mapPointMarkerRole(point);
            const roleKey = {
                'route-start': 'lightbox.map_route_start',
                'route-end': 'lightbox.map_route_end',
                'route-via': 'lightbox.map_waypoint',
                route: 'lightbox.map_waypoint',
                photo: 'lightbox.photo_location',
                'active-photo': 'lightbox.photo_location',
            }[markerRole];
            const purpose = i18n(roleKey, 'Map point');
            const detail = String(point.title || point.name || index + 1);
            const markerLabel = `${purpose}: ${detail}`;
            const marker = L.marker([point.lat, point.lng], {
                icon: getGalleryMapMarkerIcon(point),
                title: markerLabel,
                alt: markerLabel,
                keyboard: true,
                pane: 'markerPane',
                zIndexOffset: markerRole === 'active-photo' ? 1200 : (markerRole === 'photo' ? 500 : (markerRole === 'route-via' ? 50 : 100)),
            }).addTo(map);
            marker.bindPopup(mapPopupHtml(point));
            bounds.push([point.lat, point.lng]);
        });
        if (bounds.length === 0 && routePoints.length > 0) {
            routePoints.forEach((point) => bounds.push([point.lat, point.lng]));
        }
        return bounds;
    }

        /**
     * Return true when a normalized payload should be rendered as a connected path.
     *
      * @param {GalleryMapPayload} mapPayload Normalized map metadata.
     * @param {GalleryMapPoint[]} normalizedPoints Already normalized marker points.
     * @returns {boolean} True when the point list represents route geometry.
     */
    function shouldRenderPathForPayload(mapPayload, normalizedPoints) {
        if (!Array.isArray(normalizedPoints) || normalizedPoints.length <= 1) {
            return false;
        }

        const sourceType = String(mapPayload?.sourceType || mapPayload?.source_type || mapPayload?.map_source_type || '');
        return sourceType === 'flight_path' || mapPayload?.renderPath === true || mapPayload?.geometry?.type === 'polyline';
    }

        /**
     * Return the visual marker role for one map point.
     *
     * @param {Partial<GalleryMapPoint>} point Normalized marker role fields.
     * @returns {'active-photo'|'route-start'|'route-end'|'route-via'|'route'|'photo'} Marker role used by CSS and icon caching.
     */
    function mapPointMarkerRole(point) {
        const pointType = String(point?.point_type || point?.type || '').trim();
        const sourceType = String(point?.source_type || point?.map_source_type || '').trim();
        if (point?.active_photo === true || pointType === 'active_photo_point') {
            return 'active-photo';
        }
        if (pointType === 'route_start') {
            return 'route-start';
        }
        if (pointType === 'route_end') {
            return 'route-end';
        }
        if (pointType === 'route_via') {
            return 'route-via';
        }
        if (pointType === 'route_point' || sourceType === 'flight_path') {
            return 'route';
        }
        return 'photo';
    }

        /**
     * Return whether two marker payloads represent the same photo.
     *
      * @param {Partial<GalleryMapPoint>} point Candidate gallery marker.
      * @param {Partial<GalleryMapPoint>} activePoint Active lightbox photo marker.
     * @return {boolean} True when the marker IDs match.
     */
    function mapPointsReferToSamePhoto(point, activePoint) {
        const pointId = String(point?.id ?? '').trim();
        const activeId = String(activePoint?.id ?? '').trim();
        return pointId !== '' && activeId !== '' && pointId === activeId;
    }

        /**
     * Layer the active photo marker onto a gallery route payload.
     *
     * @param {NormalizedGalleryMapPayload} galleryPayload Normalized gallery route payload.
     * @param {NormalizedGalleryMapPayload} photoPayload Normalized active photo payload.
     * @returns {NormalizedGalleryMapPayload} Gallery route payload with the active photo marker, or the unchanged photo payload when no route applies.
     */
    function mergeActivePhotoIntoGalleryRoute(galleryPayload, photoPayload) {
        if (!galleryPayload || !photoPayload?.points?.length || !shouldRenderPathForPayload(galleryPayload, galleryPayload.points || [])) {
            return photoPayload;
        }
        const activePoint = {
            ...photoPayload.points[0],
            active_photo: true,
            type: 'active_photo_point',
            point_type: 'active_photo_point',
        };
        let activePointMerged = false;
        const points = normalizeMapPoints(galleryPayload.points || []).map((point) => {
            if (!mapPointsReferToSamePhoto(point, activePoint)) {
                return point;
            }
            activePointMerged = true;
            return {
                ...point,
                ...activePoint,
                thumb: activePoint.thumb || point.thumb,
                image: activePoint.image || point.image,
                gallery: activePoint.gallery || point.gallery,
            };
        });
        if (!activePointMerged) {
            points.push(activePoint);
        }
        return {
            ...galleryPayload,
            title: photoPayload.title || galleryPayload.title,
            points,
            activePoint,
        };
    }

        /**
     * Combine the active photo GPS marker with a gallery route when one exists.
     *
     * @param {NormalizedGalleryMapPayload} photoPayload Normalized active photo payload.
     * @returns {Promise<NormalizedGalleryMapPayload>} Photo-only payload or combined route/photo payload.
     */
    async function photoMapPayloadWithGalleryRoute(photoPayload) {
        if (!photoPayload?.points?.length || !hasLightboxGalleryMapPayload()) {
            return photoPayload;
        }
        const galleryPayload = await fetchGalleryMapPayload(currentLightboxGalleryMapUrl(), currentLightboxGalleryMapTitle(i18n('lightbox.gallery_map', 'Gallery map')));
        if (!galleryPayload || !shouldRenderPathForPayload(galleryPayload, galleryPayload.points || [])) {
            return photoPayload;
        }
        return mergeActivePhotoIntoGalleryRoute(galleryPayload, photoPayload);
    }

        /**
     * Closes the persistent map overlay without changing the current photo viewer.
     * @param {boolean} cancelPhotoNavigation False only for dismissal by the owning popup selection.
     * @returns {void} Dismisses the map and restores focus to its opener.
     */
    function closeMapOverlay(cancelPhotoNavigation = true) {
        if (cancelPhotoNavigation) {
            cancelMapPhotoNavigation();
        }
        // mapOverlay stores state or configuration for the gallery front-end flow.
        const mapOverlay = document.querySelector('[data-map-overlay]');
        if (mapOverlay instanceof HTMLElement) {
            mapOverlay.hidden = true;
            closePublicModal(mapOverlay);
        }
        document.body.classList.remove('has-map-overlay');
    }

        /**
     * Ensures the persistent map overlay has exactly one close listener for the active viewer lifecycle.
     *
     * @param {HTMLElement} mapOverlay Persistent map overlay element.
         * @returns {void} Binds the overlay close handler to the current viewer lifecycle.
     */
    function bindMapOverlayClose(mapOverlay) {
        if (mapOverlay.galleryMapOverlayCloseController) {
            mapOverlay.galleryMapOverlayCloseController.abort();
        }
        const closeController = new AbortController();
        mapOverlay.galleryMapOverlayCloseController = closeController;
        controller.signal.addEventListener('abort', () => closeController.abort(), {once: true});
        mapOverlay.addEventListener('click', (event) => {
            if (!(event.target instanceof Element)) {
                return;
            }
            if (event.target === mapOverlay || event.target.closest('[data-map-close]')) {
                closeMapOverlay();
            }
        }, {signal: closeController.signal});
    }

        /**
     * Return the current photo map payload only when the gallery allows GPS maps.
     *
     * @param {HTMLElement|null} card Active lightbox source element.
     * @return {string} JSON marker payload, or an empty string when unavailable.
     */
    function lightboxMapPointForCard(card) {
        if (!lightboxMapsEnabled || !(card instanceof HTMLElement)) {
            return '';
        }
        if (card.dataset.mapPoint) {
            return card.dataset.mapPoint.trim();
        }
        if (!card.dataset.photoMapLocation) {
            return '';
        }
        try {
            const location = JSON.parse(card.dataset.photoMapLocation);
            if (!Number.isFinite(location?.lat) || !Number.isFinite(location?.lng)) {
                return '';
            }
            return JSON.stringify({
                id: Number(card.dataset.imageId),
                gallery_id: Number(card.dataset.galleryId),
                lat: location.lat,
                lng: location.lng,
                title: location.title ?? card.dataset.title ?? '',
                description: card.dataset.description ?? '',
                page_url: lightboxCardPageUrl(card),
                thumb: location.thumb ?? lightboxPreviewSource(card),
                type: 'photo_point',
            });
        } catch {
            return '';
        }
    }

        /**
     * Remove any live Leaflet instance and leave the split-map panel ready for new content.
         * @returns {void} Disconnects the split resize observer and removes its Leaflet map.
     */
    function clearLightboxSplitMapRuntime() {
        if (!overlay) return;
        const observer = overlay.galleryLeafletSplitResizeObserver;
        const map = overlay.galleryLeafletSplitMap;
        overlay.galleryLeafletSplitResizeObserver = null;
        overlay.galleryLeafletSplitMap = null;
        observer?.disconnect();
        map?.remove();
    }

        /**
     * Center and scale the fullscreen split image inside its current pane.
     *
     * Browser object-fit should handle this alone, but setting exact fit values
     * prevents wide photos from using stale intrinsic dimensions while the map
     * panel changes the available width.
     *
     * @param {HTMLElement|null} card Active lightbox source element.
         * @returns {void} Sets split-pane fit dimensions or clears them when the active layout is ineligible.
     */
    function updateFullscreenMapImageFit(card) {
        if (!stageLink || !(card instanceof HTMLElement) || !isLightboxFullscreen() || overlay.classList.contains('is-mobile-fullscreen') || !lightboxMapSplit || lightboxMapSplit.hidden) {
            clearFullscreenMapImageFit();
            return;
        }
        // naturalWidth stores the media width recorded during image indexing.
        const naturalWidth = Number.parseInt(card.dataset.imageWidth || '0', 10);
        // naturalHeight stores the media height recorded during image indexing.
        const naturalHeight = Number.parseInt(card.dataset.imageHeight || '0', 10);
        if (!naturalWidth || !naturalHeight) {
            clearFullscreenMapImageFit();
            return;
        }
        const rect = stageLink.getBoundingClientRect();
        const availableWidth = Math.max(1, rect.width);
        const availableHeight = Math.max(1, rect.height);
        const imageRatio = naturalWidth / naturalHeight;
        let fitWidth = availableWidth;
        let fitHeight = fitWidth / imageRatio;
        if (fitHeight > availableHeight) {
            fitHeight = availableHeight;
            fitWidth = fitHeight * imageRatio;
        }
        stageLink.style.setProperty('--lightbox-map-fit-width', `${Math.round(fitWidth)}px`);
        stageLink.style.setProperty('--lightbox-map-fit-height', `${Math.round(fitHeight)}px`);
    }

        /**
     * Clear split-map image fit values when the viewer leaves split-map layout.
         * @returns {void} Removes split-map fit variables from the photo stage.
     */
    function clearFullscreenMapImageFit() {
        if (!stageLink) {
            return;
        }
        stageLink.style.removeProperty('--lightbox-map-fit-width');
        stageLink.style.removeProperty('--lightbox-map-fit-height');
    }

        /**
     * Show the fullscreen map pane as unavailable for a photo without GPS EXIF.
     *
     * @param {string} title Current photo title shown in the split-map header.
     * @return {void} Keeps the split pane open with an explanatory unavailable state.
     */
    function openLightboxMapUnavailable(title) {
        if (!sharedLightboxMapUiAvailable() || !isLightboxFullscreen() || !lightboxMapSplit || !lightboxMapSplitCanvas) {
            return;
        }
        disposeLightboxMapSplit();
        const generation = lightboxMapSplitGeneration;
        lightboxMapSplit.hidden = false;
        lightboxMapSplit.classList.add('is-map-unavailable');
        lightboxMapSplit.setAttribute('aria-disabled', 'true');
        overlay.classList.add('is-map-split', 'is-map-split-disabled');
        replacePictureStripItems();
        scheduleLightboxZoomReclamp();
        if (lightboxMapSplitTitle) {
            lightboxMapSplitTitle.textContent = title || i18n('lightbox.map', 'Map');
        }
        lightboxMapSplitCanvas.innerHTML = `<div class="lightbox-map-unavailable" role="status"><strong>${escapeHtml(i18n('lightbox.no_gps_title', 'No GPS EXIF data'))}</strong><span>${escapeHtml(i18n('lightbox.no_gps_detail', 'This photo has no coordinates, so the fullscreen map is unavailable for this item.'))}</span></div>`;
        requestAnimationFrame(() => {
            if (isCurrentLightboxMapSplit(generation)) updateFullscreenMapImageFit(displayedLightboxPhoto?.card || null);
        });
    }

        /**
     * Toggle the current photo's map or gallery map in the appropriate viewer surface.
     *
     * @param {string} json Serialized map-point payload supplied by the active control, when present.
     * @return {Promise<void>} Opens or closes the selected map presentation and updates the HUD.
     */
    async function toggleCurrentLightboxMap(json = '') {
        if (!sharedLightboxMapUiAvailable()) {
            closeLightboxMapSplit();
            closeMapOverlay();
            return;
        }
        // card stores state or configuration for the gallery front-end flow.
        const card = displayedLightboxPhoto?.card || null;
        // mapPoint stores the active photo marker payload when one is available.
        const mapPoint = (json || lightboxMapPointForCard(card) || lightboxMapButton?.dataset.mapPoint || '').trim();
        if (isLightboxFullscreen()) {
            const mapTitle = currentLightboxMapTitle(card, i18n('lightbox.map', 'Map'));
            if (mapPoint) {
                await toggleLightboxPhotoMapSplit(mapPoint, mapTitle);
            } else if (hasLightboxGalleryMapPayload()) {
                await toggleLightboxGalleryMapSplit(currentLightboxMapTitle(card, currentLightboxGalleryMapTitle(i18n('lightbox.map', 'Map'))));
            } else {
                toggleLightboxMapSplit('', mapTitle);
            }
            showLightboxHud();
            return;
        }
        // mapOverlay stores state or configuration for the gallery front-end flow.
        const mapOverlay = document.querySelector('[data-map-overlay]');
        if (mapOverlay instanceof HTMLElement && !mapOverlay.hidden) {
            closeMapOverlay();
            return;
        }
        if (mapPoint) {
            await openPhotoMapFromJson(mapPoint);
            return;
        }
        if (hasLightboxGalleryMapPayload()) {
            await openGalleryMap(currentLightboxGalleryMapUrl(), currentLightboxGalleryMapTitle(i18n('lightbox.gallery_map', 'Gallery map')));
        }
    }

        /**
     * Handles toggle lightbox map split behavior for the gallery UI.
     *
     * @param {string} json Serialized marker or route payload from the DOM.
     * @param {string} title Current viewer title fallback.
         * @returns {void} Toggles the photo map in the fullscreen split pane.
     */
    function toggleLightboxMapSplit(json, title) {
        if (!sharedLightboxMapUiAvailable() || !isLightboxFullscreen()) {
            return;
        }
        if (lightboxMapSplit && (lightboxMapSplitOpening || !lightboxMapSplit.hidden)) {
            closeLightboxMapSplit();
            return;
        }
        if (json && json.trim()) {
            openLightboxMapSplit(json, title);
            return;
        }
        openLightboxMapUnavailable(title);
    }

        /**
     * Toggle the active photo map, merged with the gallery route when available.
     *
     * @param {string} json Serialized active photo map point.
     * @param {string} title Current photo title.
         * @returns {Promise<void>} Opens or closes the current photo map in the fullscreen split pane.
     */
    async function toggleLightboxPhotoMapSplit(json, title) {
        if (!sharedLightboxMapUiAvailable() || !isLightboxFullscreen()) {
            return;
        }
        if (lightboxMapSplit && (lightboxMapSplitOpening || !lightboxMapSplit.hidden)) {
            closeLightboxMapSplit();
            return;
        }
        await openLightboxPhotoMapSplit(json, title);
    }

        /**
     * Open the active photo map, merged with the gallery route when available.
     *
     * @param {string} json Serialized active photo map point.
     * @param {string} title Current photo title.
     * @returns {Promise<void>} Render only while the requesting split is current.
     */
    async function openLightboxPhotoMapSplit(json, title) {
        if (!json || !json.trim()) {
            openLightboxMapUnavailable(title);
            return;
        }
        const generation = ++lightboxMapSplitGeneration;
        lightboxMapSplitOpening = true;
        const mapPayload = await photoMapPayloadWithGalleryRoute(parseMapPayload(json));
        if (!isCurrentLightboxMapSplit(generation)) return;
        await openLightboxMapSplit(JSON.stringify(mapPayload), title, generation);
    }

        /**
     * Toggle the gallery-level route or map payload inside fullscreen split mode.
     *
     * @param {string} title Current viewer title fallback.
         * @returns {Promise<void>} Opens or closes the gallery map in the fullscreen split pane.
     */
    async function toggleLightboxGalleryMapSplit(title) {
        if (!sharedLightboxMapUiAvailable() || !isLightboxFullscreen() || !hasLightboxGalleryMapPayload()) {
            return;
        }
        if (lightboxMapSplit && (lightboxMapSplitOpening || !lightboxMapSplit.hidden)) {
            closeLightboxMapSplit();
            return;
        }
        await openLightboxGalleryMapSplit(title);
    }

        /**
     * Open the gallery-level route or map payload inside fullscreen split mode.
     *
     * @param {string} title Current viewer title fallback.
     * @returns {Promise<void>} Render only while the requesting split is current.
     */
    async function openLightboxGalleryMapSplit(title) {
        const generation = ++lightboxMapSplitGeneration;
        lightboxMapSplitOpening = true;
        const payload = await fetchGalleryMapPayload(currentLightboxGalleryMapUrl(), currentLightboxGalleryMapTitle(title || i18n('lightbox.gallery_map', 'Gallery map')));
        if (!isCurrentLightboxMapSplit(generation)) return;
        if (!payload || !payload.points.length) {
            openLightboxMapUnavailable(title || i18n('lightbox.map', 'Map'));
            return;
        }
        await openLightboxMapSplit(JSON.stringify(payload), payload.title || title || currentLightboxGalleryMapTitle(i18n('lightbox.gallery_map', 'Gallery map')), generation);
    }

        /**
     * Render a normalized photo or gallery map in the fullscreen split pane.
     *
     * @param {string} json Serialized map payload to normalize and render.
     * @param {string} title Accessible and visible split-map title.
     * @param {number|null} generation Existing presentation identity, or null for a direct open.
     * @return {Promise<void>} Loads the map runtime and renders its points when the payload is usable.
     */
    async function openLightboxMapSplit(json, title, generation = null) {
        if (!sharedLightboxMapUiAvailable() || overlay.hidden || !isLightboxFullscreen()) {
            return;
        }
        // mapPayload stores the normalized point or route data for the split pane.
        const mapPayload = parseMapPayload(json);
        const points = mapPayload.points;
        generation ??= ++lightboxMapSplitGeneration;
        if (!isCurrentLightboxMapSplit(generation)) return;
        if (!points.length || !lightboxMapSplit || !lightboxMapSplitCanvas) {
            closeLightboxMapSplit();
            return;
        }
        lightboxMapSplitOpening = true;
        try {
            await ensureLeaflet();
        } catch {
            if (isCurrentLightboxMapSplit(generation)) closeLightboxMapSplit();
            return;
        }
        if (!isCurrentLightboxMapSplit(generation)) return;
        if (overlay.galleryLeafletSplitMap) cancelMapPhotoNavigation();
        clearLightboxSplitMapRuntime();
        lightboxMapSplit.hidden = false;
        lightboxMapSplit.classList.remove('is-map-unavailable');
        lightboxMapSplit.removeAttribute('aria-disabled');
        if (lightboxMapSplitTitle) lightboxMapSplitTitle.textContent = title || i18n('lightbox.map', 'Map');
        overlay.classList.add('is-map-split');
        replacePictureStripItems();
        overlay.classList.remove('is-map-split-disabled');
        scheduleLightboxZoomReclamp();
        requestAnimationFrame(() => {
            if (isCurrentLightboxMapSplit(generation)) updateFullscreenMapImageFit(displayedLightboxPhoto?.card || null);
        });
        await waitForElementSize(lightboxMapSplitCanvas, () => isCurrentLightboxMapSplit(generation));
        if (!isCurrentLightboxMapSplit(generation)) return;
        lightboxMapSplitCanvas.innerHTML = '';
        // map stores state or configuration for the gallery front-end flow.
        const map = L.map(lightboxMapSplitCanvas, {
            fadeAnimation: false,
            markerZoomAnimation: false,
            zoomAnimation: false,
            zoomControl: false,
        });
        overlay.galleryLeafletSplitMap = map;
        lightboxMapSplitOpening = false;
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors',
        }).addTo(map);
        // bounds stores state or configuration for the gallery front-end flow.
        const bounds = renderLeafletMapPayload(map, points, mapPayload);
        const viewKey = mapViewportKey('fullscreen-split', mapPayload, points);
        const currentLocationPoint = mapCurrentLocationPoint(mapPayload, points);
        const ownsMap = () => isCurrentLightboxMapSplit(generation) && overlay.galleryLeafletSplitMap === map;
        addMapViewportControls(map, bounds, {padding: [24, 24]}, ownsMap, viewKey, currentLocationPoint);
        map.on('zoomend moveend', () => {
            if (ownsMap()) saveMapViewport(map, viewKey);
        });
        setInitialMapViewport(map, bounds, {padding: [24, 24]}, ownsMap, viewKey, currentLocationPoint);
        stabilizeMapAfterLayout(map, bounds, {padding: [24, 24]}, ownsMap, viewKey, currentLocationPoint);
        overlay.galleryLeafletSplitResizeObserver = new ResizeObserver(() => {
            if (isUsableLeafletMap(map, ownsMap)) map.invalidateSize(false);
        });
        overlay.galleryLeafletSplitResizeObserver.observe(lightboxMapSplitCanvas);
        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                if (!ownsMap()) return;
                updateFullscreenMapImageFit(displayedLightboxPhoto?.card || null);
                if (isUsableLeafletMap(map)) map.invalidateSize(false);
            });
        });
    }

        /**
     * Handles is usable leaflet map behavior for the gallery UI.
     *
      * @param {L.Map|null} map Leaflet map candidate whose panes are checked.
      * @param {function():boolean} isCurrent Guard confirming the map still owns its surface.
     * @returns {boolean} Whether a map container remains connected and its owner is current.
     */
    function isUsableLeafletMap(map, isCurrent = () => true) {
        return Boolean(
            map &&
            isCurrent() &&
            map._container &&
            map._container.isConnected &&
            map._mapPane
        );
    }

    // Function `setInitialMapViewport` executes this focused behavior.
    /**
     * Set initial map viewport.
     *
     * Used by browser-side gallery behavior.
     *
      * @param {L.Map} map Leaflet map instance.
      * @param {Array<[number,number]>} bounds Map points in latitude/longitude order.
      * @param {LightboxMapFitOptions} options Leaflet viewport fit options.
      * @param {function():boolean} isCurrent Guard confirming this map is still current.
     * @param {string} viewKey View key value.
     * @param {GalleryMapPoint|null} currentLocationPoint Current location point to center when enabled.
     * @returns {void} Schedules the saved or automatic viewport after the map becomes usable.
     */
    function setInitialMapViewport(map, bounds, options, isCurrent = () => true, viewKey = '', currentLocationPoint = null) {
        requestAnimationFrame(() => {
            if (!isUsableLeafletMap(map, isCurrent) || bounds.length === 0) {
                return;
            }
            try {
                map.invalidateSize(false);
                setMapViewportSilently(map, () => applyMapViewport(map, bounds, options, viewKey, currentLocationPoint));
            } catch {
                // Leaflet can briefly expose a stale map pane while overlays are
                // being recreated. Later stabilization passes will retry.
            }
        });
    }

    // Function `stabilizeMapAfterLayout` executes this focused behavior.
    /**
     * Handle stabilize map after layout.
     *
     * Used by browser-side gallery behavior.
     *
      * @param {L.Map} map Leaflet map instance.
      * @param {Array<[number,number]>} bounds Map points in latitude/longitude order.
      * @param {LightboxMapFitOptions} options Leaflet viewport fit options.
      * @param {function():boolean} isCurrent Guard confirming this map is still current.
     * @param {string} viewKey View key value.
     * @param {GalleryMapPoint|null} currentLocationPoint Current location point to center when enabled.
     * @returns {void} Schedules bounded viewport reapplication while this map remains current.
     */
    function stabilizeMapAfterLayout(map, bounds, options, isCurrent = () => true, viewKey = '', currentLocationPoint = null) {
        // refreshDelays stores state or configuration for the gallery front-end flow.
        const refreshDelays = [0, 60, 150, 350];
        refreshDelays.forEach((delay) => {
            window.setTimeout(() => {
                if (!isUsableLeafletMap(map, isCurrent)) {
                    return;
                }
                if (map.galleryViewportUserAdjusted) {
                    map.invalidateSize(false);
                    return;
                }
                setInitialMapViewport(map, bounds, options, isCurrent, viewKey, currentLocationPoint);
            }, delay);
        });
    }

        /**
     * Handles wait for element size behavior for the gallery UI.
     *
      * @param {HTMLElement} element Map canvas whose visible dimensions are awaited.
      * @param {function():boolean} isCurrent Whether the requesting presentation still owns layout.
      * @returns {Promise<void>} Resolves on visible layout, invalidation, or exhaustion of paint attempts.
     */
    async function waitForElementSize(element, isCurrent = () => true) {
        for (let attempt = 0; attempt < 12 && isCurrent(); attempt += 1) {
            // rect stores state or configuration for the gallery front-end flow.
            const rect = element.getBoundingClientRect();
            // computed stores state or configuration for the gallery front-end flow.
            const computed = window.getComputedStyle(element);
            if (rect.width > 0 && rect.height > 0 && computed.display !== 'none' && computed.visibility !== 'hidden') {
                return;
            }
            await afterNextPaint();
        }
    }

    /**
     * Check whether asynchronous split-map work still belongs to this viewer.
     * @param {number} generation Render identity captured before awaiting work.
     * @returns {boolean} True only for the current, open fullscreen viewer.
     */
    function isCurrentLightboxMapSplit(generation) {
        return generation === lightboxMapSplitGeneration
            && !controller.signal.aborted
            && !overlay.hidden
            && isLightboxFullscreen();
    }

    /**
     * Invalidate the split presentation and release resources even during partial setup.
     *
     * @param {boolean} cancelPhotoNavigation Whether to cancel the active popup selection.
     * @returns {void} Releases split-owned work without reading late-initialized DOM bindings.
     */
    function disposeLightboxMapSplit(cancelPhotoNavigation = true) {
        lightboxMapSplitGeneration += 1;
        lightboxMapSplitOpening = false;
        if (cancelPhotoNavigation) {
            cancelMapPhotoNavigation();
        }
        clearLightboxSplitMapRuntime();
    }

    /**
     * Close the split map and invalidate pending payload/runtime/layout work.
     * @param {boolean} cancelPhotoNavigation False only for dismissal by the owning popup selection.
     * @returns {void} Dispose map resources, hide its controls and restore sizing.
     */
    function closeLightboxMapSplit(cancelPhotoNavigation = true) {
        const wasSplit = overlay.classList.contains('is-map-split');
        disposeLightboxMapSplit(cancelPhotoNavigation);
        clearFullscreenMapImageFit();
        if (lightboxMapSplit) {
            lightboxMapSplit.hidden = true;
            lightboxMapSplit.classList.remove('is-map-unavailable');
            lightboxMapSplit.removeAttribute('aria-disabled');
        }
        overlay.classList.remove('is-map-split', 'is-map-split-disabled');
        if (wasSplit && displayedLightboxPhoto) syncPictureStrip(displayedLightboxPhoto.index);
        if (!controller.signal.aborted) scheduleLightboxZoomReclamp();
        if (lightboxMapSplitCanvas) {
            lightboxMapSplitCanvas.innerHTML = '';
        }
    }

        /**
     * Parse a serialized map marker or route payload.
     *
      * @param {string} json Serialized marker or route payload from the DOM.
     * @returns {NormalizedGalleryMapPayload} Normalized marker/route data with an empty shape when JSON is invalid.
     */
    function parseMapPayload(json) {
        try {
            // parsed stores state or configuration for the gallery front-end flow.
            const parsed = JSON.parse(json);
            return normalizeMapPayload(parsed);
        } catch {
            return normalizeMapPayload(null);
        }
    }

    /**
     * Prepare the active map surface for a popup photo navigation.
     *
     * A body-level map overlay must close so the normal lightbox becomes visible.
     * The fullscreen split map is different: it is part of the active viewer and must
     * remain mounted while the photo pane changes. Tearing it down exposes the stage
     * underneath the pointer and can turn a rapid second click into a fullscreen toggle.
     *
     * @param {boolean} preserveMapSplit Keep the fullscreen split map mounted.
     * @returns {void} Closes transient map surfaces while retaining an owned fullscreen split map.
     */
    function closeMapSurfaceForPhotoNavigation(preserveMapSplit = false) {
        if (overlay instanceof HTMLElement && cards.length > 0 && !preserveMapSplit && lightboxMapSplit instanceof HTMLElement && (lightboxMapSplitOpening || !lightboxMapSplit.hidden)) {
            closeLightboxMapSplit(false);
        }
        closeMapOverlay(false);
    }

    /**
     * Abort the latest popup intent so a deferred callback discards it.
     * Shared metadata range requests keep running for other views.
     *
     * @returns {void} Clears the navigation owner and aborts its controller when present.
     */
    function cancelMapPhotoNavigation() {
        const navigation = mapPhotoNavigationController;
        mapPhotoNavigationController = null;
        navigation?.abort();
    }

    /**
     * Check ownership before deferred work, photo commits, and page fallbacks.
     * @param {MapPhotoNavigationTarget} target Snapshot of the viewer/map that originated the selection.
     * @param {AbortController} navigation Latest selection's cancellation scope.
     * @return {boolean} Whether the originating interaction is still active.
     */
    function mapPhotoNavigationIsCurrent(target, navigation) {
        return mapPhotoNavigationController === navigation
            && !navigation.signal.aborted
            && !controller.signal.aborted
            && (!target.viewerOpen || (overlay instanceof HTMLElement && !overlay.hidden))
            && (!target.preserveMapSplit || (isLightboxFullscreen() && !lightboxMapSplit.hidden));
    }

    /**
     * Snapshot one map popup photo target before Leaflet is allowed to tear down the popup DOM.
     *
     * @param {Element} mapPhotoLink Popup link carrying image and gallery metadata.
     * @return {{imageId: number, galleryId: number, pageUrl: string, smartGalleryContext: boolean, viewerOpen: boolean, preserveMapSplit: boolean}} Stable navigation target.
     */
    function mapPhotoNavigationTarget(mapPhotoLink) {
        const viewerOpen = overlay instanceof HTMLElement && !overlay.hidden && cards.length > 0;
        return {
            imageId: Number.parseInt(mapPhotoLink.dataset.mapOpenPhoto || '0', 10),
            galleryId: Number.parseInt(mapPhotoLink.dataset.mapPhotoGalleryId || '0', 10),
            pageUrl: String(mapPhotoLink.dataset.mapPhotoPageUrl || mapPhotoLink.getAttribute('href') || '').trim(),
            smartGalleryContext: mapPhotoLink.dataset.mapSmartGalleryContext === '1',
            viewerOpen,
            preserveMapSplit: Boolean(
                viewerOpen && isLightboxFullscreen()
                && lightboxMapSplit instanceof HTMLElement
                && !lightboxMapSplit.hidden
            ),
        };
    }

    /**
     * Navigate one map popup photo target through the active lightbox when possible.
     *
     * Body-level maps are dismissed separately by scheduleMapPhotoLinkNavigation().
     * Fullscreen split maps remain mounted and the selected photo is committed directly
     * into the existing photo pane, without rebuilding the map or exposing the stage.
     *
     * @param {{imageId: number, galleryId: number, pageUrl: string, smartGalleryContext: boolean, viewerOpen: boolean, preserveMapSplit: boolean}} target Stable popup target.
     * @param {AbortController} navigation Selection owner, invalidated on close or supersession.
     * @return {Promise<void>} Resolves after navigation, genuine-failure fallback, or silent cancellation.
     */
    async function openMapPhotoTarget(target, navigation) {
        if (!mapPhotoNavigationIsCurrent(target, navigation)) {
            return;
        }
        const imageId = Number.parseInt(String(target?.imageId || '0'), 10);
        const galleryId = Number.parseInt(String(target?.galleryId || '0'), 10);
        const pageUrl = String(target?.pageUrl || '').trim();
        let targetIndex = -1;

        try {
            const smartGalleryTarget = target?.smartGalleryContext === true;
            if (imageId > 0 && overlay instanceof HTMLElement && (!overlay.hidden || smartGalleryTarget)) {
                // cards owns both visible and detached metadata for the active ordered result set.
                targetIndex = cards.findIndex((candidate) => candidate && String(candidate.dataset.imageId || '') === String(imageId));
                const activeGalleryId = Number.parseInt(String(displayedLightboxPhoto?.card.dataset.galleryId || '0'), 10);
                if (targetIndex < 0 && (smartGalleryTarget || (galleryId > 0 && activeGalleryId === galleryId))) {
                    targetIndex = await fetchLightboxTargetIndex(imageId, navigation.signal);
                }
            }
        } catch (error) {
            if (error?.name === 'AbortError') {
                return;
            }
            targetIndex = -1;
        }

        if (!mapPhotoNavigationIsCurrent(target, navigation)) {
            return;
        }
        try {
            if (targetIndex >= 0 && cards[targetIndex]?.dataset.imageId === String(imageId)) {
                if (targetIndex !== lightboxNavigation.index || lightboxNavigation.phase === 'failed') {
                    openAt(targetIndex, {
                        forceImmediateSwap: target.preserveMapSplit === true,
                        preserveMapSplit: target.preserveMapSplit === true,
                        mapPhotoNavigation: navigation,
                        telemetryTrigger: 'click',
                    });
                }
                return;
            }
        } catch {
            // Canonical page navigation below is the final fail-safe.
        }

        if (pageUrl !== '' && mapPhotoNavigationIsCurrent(target, navigation)) {
            window.location.assign(pageUrl);
        }
    }

    /**
     * Schedule one popup link navigation after the current Leaflet event dispatch.
     *
     * Body-level map overlays close after the Leaflet event dispatch so the normal
     * lightbox is revealed. Fullscreen split maps deliberately stay mounted: the popup
     * action changes only the photo pane and keeps the map interaction surface stable.
     *
     * @param {Element} mapPhotoLink Popup link carrying image and gallery metadata.
     * @returns {void} Defers the owned popup selection until Leaflet finishes event dispatch.
     */
    function scheduleMapPhotoLinkNavigation(mapPhotoLink) {
        cancelMapPhotoNavigation();
        const target = mapPhotoNavigationTarget(mapPhotoLink);
        const navigation = new AbortController();
        mapPhotoNavigationController = navigation;
        window.setTimeout(() => {
            if (!mapPhotoNavigationIsCurrent(target, navigation)) {
                return;
            }
            try {
                closeMapSurfaceForPhotoNavigation(target.preserveMapSplit === true);
            } catch {
                // Target resolution still proceeds and retains the canonical fallback.
            }
            void openMapPhotoTarget(target, navigation).finally(() => {
                if (mapPhotoNavigationController === navigation) {
                    mapPhotoNavigationController = null;
                }
            });
        }, MAP_POPUP_NAVIGATION_DISPATCH_DELAY_MILLISECONDS);
    }


    // Function `mapPopupHtml` executes this focused behavior.
    /**
     * Handle map popup html.
     *
     * Used by browser-side gallery behavior.
     *
      * @param {GalleryMapPoint} point Authorized normalized marker data used by the popup.
     * @return {string} Text result for the caller.
     */
    function mapPopupHtml(point) {
        // Variable `title` stores this steps working value.
        const title = escapeHtml(point.title || point.name || i18n('lightbox.map_point', 'Map point'));
        // Variable `description` stores this steps working value.
        const description = point.description ? `<p>${escapeHtml(point.description)}</p>` : '';
        // Variable `thumb` stores this steps working value.
        const thumb = point.thumb ? `<img decoding="async" loading="lazy" src="${escapeAttribute(point.thumb)}" alt="">` : '';
        // photoPageUrl is the canonical gallery route for this photo; raw media remains a last-resort legacy fallback.
        const photoPageUrl = String(point.page_url || point.pageUrl || point.image || '').trim();
        // imageId lets popup clicks switch the already-open lightbox without leaving fullscreen or reloading the page.
        const imageId = Number.parseInt(String(point.id || '0'), 10);
        // galleryId distinguishes current-gallery photos from recursive subgallery markers.
        const galleryId = Number.parseInt(String(point.gallery_id || point.galleryId || '0'), 10);
        // smartGalleryId marks aggregate Smart Gallery points whose photo action must retain the current virtual-gallery ordering.
        const smartGalleryId = Number.parseInt(String(point.smart_gallery_id || point.smartGalleryId || '0'), 10);
        const sourceGalleryTitle = String(point.source_gallery_title || point.sourceGalleryTitle || '').trim();
        const sourceGalleryBreadcrumb = String(point.source_gallery_breadcrumb || point.sourceGalleryBreadcrumb || sourceGalleryTitle).trim();
        const sourceGalleryUrl = String(point.source_gallery_url || point.sourceGalleryUrl || '').trim();
        const sourceGallery = sourceGalleryTitle !== '' && sourceGalleryUrl !== ''
            ? `<p class="map-popup-source-gallery">&#128193; <a href="${escapeAttribute(sourceGalleryUrl)}" title="${escapeAttribute(sourceGalleryBreadcrumb)}">${escapeHtml(sourceGalleryBreadcrumb)}</a></p>`
            : '';
        const image = photoPageUrl
            ? `<p><a href="${escapeAttribute(photoPageUrl)}" data-map-photo-page-url="${escapeAttribute(photoPageUrl)}"${imageId > 0 ? ` data-map-open-photo="${imageId}" data-map-photo-gallery-id="${galleryId > 0 ? galleryId : 0}"${smartGalleryId > 0 ? ' data-map-smart-gallery-context="1"' : ''}` : ''}>${escapeHtml(i18n('lightbox.open_photo', 'Open photo'))}</a></p>`
            : '';
        return `<div class="map-popup">${thumb}<h3>${title}</h3>${description}${sourceGallery}${image}</div>`;
    }

    // Function `escapeHtml` executes this focused behavior.
    /**
     * Escape html.
     *
     * Used by browser-side gallery behavior.
     *
      * @param {unknown} value Value converted to text before escaping.
     * @returns {string} Escaped text safe for insertion into HTML text content.
     */
    function escapeHtml(value) {
        return String(value).replace(/[&<>"]/g, (character) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[character]));
    }

    // Function `escapeAttribute` executes this focused behavior.
    /**
     * Escape attribute.
     *
     * Used by browser-side gallery behavior.
     *
      * @param {unknown} value Value converted to text before escaping.
     * @returns {string} Text safe for insertion into a quoted HTML attribute.
     */
    function escapeAttribute(value) {
        return escapeHtml(value).replace(/'/g, '&#039;');
    }

    // The vote module owns the fetch call. The lightbox only updates viewer-specific state.
    document.addEventListener('php-gallery:vote-updated', (event) => {
        if (controller.signal.aborted) {
            return;
        }
        const result = event.detail || {};
        if (overlay && overlay.dataset.currentImageId === String(result.image_id)) {
            if (lightboxVotePanel) {
                lightboxVotePanel.querySelectorAll('[data-score-for]').forEach((node) => {
                    node.textContent = String(result.score);
                });
            }
            updateLightboxVoteButtons(lightboxVotePanel, String(result.vote));
        }
    }, {signal: controller.signal});
}
