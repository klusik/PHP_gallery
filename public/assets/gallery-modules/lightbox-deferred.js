/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/lightbox-deferred.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Defers the heavier public lightbox viewer until the page is visible and idle,
 *   or until the visitor explicitly opens a photo or map.
 *
 * Responsibilities:
 *   - Keep the first public-gallery render responsive
 *   - Preserve the existing lightbox implementation and server-rendered markup
 *   - Provide the same setup and teardown API used by the refresh lifecycle
 *   - Avoid eager querySelector and listener setup over large photo grids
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
 *   2026-08-11
 */

import { i18n } from './admin-core.js?v=20261214-stage5b-qualification-r3';
import {openPublicModal, closePublicModal} from './public-modal-lifecycle.js?v=20261030-smart-paint-v5';
import {galleryPresentationOptions, galleryPresentationRequested} from './gallery-presentation.js?v=20261024-short-presentation-v1';

/**
 * Delay between page load and asking the browser for an idle callback.
 * Type: number.
 * Units: milliseconds.
 * Scope: one deferred lightbox setup generation.
 * Consumers: scheduleIdleLightboxActivation().
 * Rationale: let initial page-load work settle before scheduling full viewer setup. Value: 700.
 */
const LIGHTBOX_AFTER_LOAD_DELAY_MILLISECONDS = 700;
/**
 * Fallback delay before activating the lightbox when requestIdleCallback is unavailable.
 * Type: number.
 * Units: milliseconds.
 * Scope: one deferred lightbox setup generation in browsers without requestIdleCallback.
 * Consumers: scheduleIdleLightboxActivation().
 * Rationale: preserve deferred activation without requiring the idle callback API. Value: 1600.
 */
const LIGHTBOX_IDLE_FALLBACK_DELAY_MILLISECONDS = 1600;
/**
 * Maximum wait allowed for the browser to provide an idle callback for lightbox setup.
 * Type: number.
 * Units: milliseconds.
 * Scope: one deferred lightbox setup generation.
 * Consumers: scheduleIdleLightboxActivation().
 * Rationale: ensure viewer setup eventually runs when the page stays busy. Value: 4500.
 */
const LIGHTBOX_IDLE_CALLBACK_TIMEOUT_MILLISECONDS = 4500;

const lightboxModuleUrl = (() => {
    const moduleUrl = new URL('./lightbox.js', import.meta.url);
    const entrypointRevision = String(document.querySelector('script[data-gallery-asset-revision]')?.dataset.galleryAssetRevision || '').trim();
    const deferredRevision = new URL(import.meta.url).searchParams.get('v') || '';
    const assetRevision = entrypointRevision || deferredRevision;
    if (assetRevision !== '') {
        moduleUrl.searchParams.set('v', assetRevision);
    }
    return moduleUrl.href;
})();

const deferredLightboxState = {
    controller: null,
    idleHandle: 0,
    idleTimer: 0,
    setupToken: 0,
    modulePromise: null,
    module: null,
    active: false,
    initialImageConsumed: false,
    presentationConsumed: false,
    presentationPending: false,
};

/**
 * Loads the full lightbox module once.
 *
 * @return {Promise<object>} Loaded lightbox module namespace.
 */
function loadLightboxModule() {
    if (!deferredLightboxState.modulePromise) {
        deferredLightboxState.modulePromise = import(lightboxModuleUrl).then((module) => {
            deferredLightboxState.module = module;
            return module;
        });
    }
    return deferredLightboxState.modulePromise;
}

/**
 * Cancels only the lightweight deferred activation listeners and timers.
 * @return {void} Aborts the setup listener and cancels any pending idle callback or timeout.
 */
function cancelDeferredActivation() {
    if (deferredLightboxState.controller) {
        deferredLightboxState.controller.abort();
        deferredLightboxState.controller = null;
    }
    if (deferredLightboxState.idleHandle) {
        if ('cancelIdleCallback' in window) {
            window.cancelIdleCallback(deferredLightboxState.idleHandle);
        }
        deferredLightboxState.idleHandle = 0;
    }
    if (deferredLightboxState.idleTimer) {
        window.clearTimeout(deferredLightboxState.idleTimer);
        deferredLightboxState.idleTimer = 0;
    }
}


/**
 * Return the total number of photos declared by the current gallery markup.
 *
 * @return {number} Visitor-visible lightbox image count, or 0 when unavailable.
 */
function deferredLightboxTotal() {
    const config = document.querySelector('[data-lightbox-config]');
    return Math.max(0, Number.parseInt(config?.dataset.lightboxTotal || '0', 10) || 0);
}

/**
 * Return the zero-based lightbox index declared on a clicked photo card.
 *
 * @param {Element|null} target Clicked activation target.
 * @return {number} Zero-based index, or 0 when the markup does not expose one.
 */
function deferredLightboxIndex(target) {
    if (!(target instanceof HTMLElement)) {
        return 0;
    }
    const index = Number.parseInt(target.dataset.lightboxIndex || '0', 10);
    return Number.isInteger(index) && index >= 0 ? index : 0;
}

/**
 * Show a small initial progress indicator while the real lightbox module loads.
 *
 * @param {Element|null} target Clicked activation target.
 * @returns {void} Shows the modal loader and gives it keyboard ownership.
 */
function showDeferredLightboxLoader(target) {
    if (!(target instanceof HTMLElement) || !target.matches('[data-lightbox-image], [data-lightbox-source]')) {
        return;
    }
    const overlay = document.querySelector('[data-lightbox]');
    if (!(overlay instanceof HTMLElement) || !overlay.hidden) {
        return;
    }
    const loader = overlay.querySelector('[data-lightbox-initial-loader]');
    const loaderFill = overlay.querySelector('[data-lightbox-initial-loader-fill]');
    const loaderCount = overlay.querySelector('[data-lightbox-initial-loader-count]');
    const counter = overlay.querySelector('[data-lightbox-counter]');
    if (!(loader instanceof HTMLElement)) {
        return;
    }
    const total = deferredLightboxTotal();
    const index = deferredLightboxIndex(target);
    loader.hidden = false;
    loader.setAttribute('aria-busy', 'true');
    overlay.classList.add('is-initial-loading');
    overlay.hidden = false;
    openPublicModal(overlay, target);
    document.body.classList.add('has-lightbox');
    if (loaderFill instanceof HTMLElement) {
        const progress = total > 0 ? Math.max(8, Math.min(35, ((index + 1) / total) * 100)) : 12;
        loaderFill.style.setProperty('--lightbox-initial-loader-progress', `${Math.round(progress)}%`);
    }
    if (loaderCount instanceof HTMLElement) {
        const template = loader.dataset.lightboxLoadingCountTemplate || i18n('lightbox.preparing_photo', 'Preparing photo {current} of {total}');
        loaderCount.textContent = total > 0
            ? template.split('{current}').join(String(index + 1)).split('{total}').join(String(total))
            : '';
    }
    if (counter instanceof HTMLElement && total > 0) {
        counter.textContent = `${index + 1} / ${total}`;
    }
}


/**
 * Hide the bootstrap progress indicator if full viewer activation fails.
 * @returns {void} Releases the loader's focus and background isolation.
 */
function hideDeferredLightboxLoader() {
    const overlay = document.querySelector('[data-lightbox]');
    if (!(overlay instanceof HTMLElement) || !overlay.classList.contains('is-initial-loading')) {
        return;
    }
    const loader = overlay.querySelector('[data-lightbox-initial-loader]');
    if (loader instanceof HTMLElement) {
        loader.hidden = true;
        loader.removeAttribute('aria-busy');
    }
    overlay.classList.remove('is-initial-loading');
    overlay.hidden = true;
    closePublicModal(overlay);
    document.body.classList.remove('has-lightbox');
}

/**
 * Replays the visitor interaction that caused the full lightbox to load.
 *
 * @param {Element|null} target Element that should receive the second click.
 * @return {void} Replays the triggering click after the full lightbox module loads, when still valid.
 */
function replayDeferredClick(target) {
    if (!(target instanceof HTMLElement) || !target.isConnected) {
        return;
    }
    window.requestAnimationFrame(() => {
        if (target.isConnected) {
            target.click();
        }
    });
}

/**
 * Starts the full lightbox implementation when it is still relevant.
 *
 * @param {number} setupToken Token for the current server-rendered page state.
 * @param {Element|null} replayTarget Optional element to click again after setup.
 * @returns {Promise<void>} Activate only the current page and replay its action.
 */
async function activateFullLightbox(setupToken, replayTarget = null) {
    const module = await loadLightboxModule();
    if (setupToken !== deferredLightboxState.setupToken) {
        return;
    }
    cancelDeferredActivation();
    if (!deferredLightboxState.active) {
        module.setupGalleryLightbox();
        deferredLightboxState.active = true;
    }
    replayDeferredClick(replayTarget);
}

/**
 * Returns the closest element that should bootstrap the real lightbox or map code.
 *
 * @param {EventTarget|null} target Original event target.
 * @return {Element|null} Matching card or button.
 */
function deferredActivationTarget(target) {
    if (!(target instanceof Element)) {
        return null;
    }
    if (target.closest(
        'form, details.viewer-collection-add, [data-admin-inline-editor], '
        + '[data-public-admin-card-action], [data-gallery-side-panel-link]'
    )) {
        return null;
    }
    return target.closest(
        '[data-photo-map], [data-gallery-map-url], [data-lightbox-image], '
        + '[data-lightbox-source], [data-gallery-presentation-start]'
    );
}

/**
 * Schedules full viewer setup after the page load and an idle period.
 *
 * @param {number} setupToken Token for the current server-rendered page state.
 * @return {void} Registers activation for the current page lifecycle.
 */
function scheduleIdleLightboxActivation(setupToken) {
    /**
     * Request idle activation if the current page still owns the setup token.
     */
    const scheduleIdle = () => {
        if (setupToken !== deferredLightboxState.setupToken) {
            return;
        }
        /**
         * Start the viewer from an idle callback or its fallback timer.
         *
         * @return {Promise<void>} Resolves after lightbox activation settles; activation rejection is absorbed here.
         */
        const run = () => activateFullLightbox(setupToken).catch(() => {});
        if ('requestIdleCallback' in window) {
            deferredLightboxState.idleHandle = window.requestIdleCallback(run, {timeout: LIGHTBOX_IDLE_CALLBACK_TIMEOUT_MILLISECONDS});
            return;
        }
        deferredLightboxState.idleTimer = window.setTimeout(run, LIGHTBOX_IDLE_FALLBACK_DELAY_MILLISECONDS);
    };

    /**
     * Allow the load event to settle before requesting an idle callback.
     */
    const scheduleAfterLoad = () => {
        deferredLightboxState.idleTimer = window.setTimeout(scheduleIdle, LIGHTBOX_AFTER_LOAD_DELAY_MILLISECONDS);
    };

    if (document.readyState === 'complete') {
        scheduleAfterLoad();
        return;
    }
    window.addEventListener('load', scheduleAfterLoad, {once: true, signal: deferredLightboxState.controller.signal});
}

/**
 * Sets up public lightbox behavior without immediately loading the full viewer code.
 *
 * The full viewer still starts automatically after the page is loaded and idle,
 * which keeps keyboard navigation and deep-link behavior available after the
 * initial render settles. A direct photo or map click starts it immediately.
 * @returns {void} Bind deferred actions and consume an eligible launch link once.
 */
export function setupGalleryLightbox() {
    teardownGalleryLightbox();
    window.PHPGalleryTelemetryLightboxOwner = 'native';

    if (!document.querySelector('[data-lightbox-image], [data-lightbox-source], [data-photo-map], [data-gallery-map-url]')) {
        return;
    }

    const setupToken = deferredLightboxState.setupToken + 1;
    deferredLightboxState.setupToken = setupToken;
    deferredLightboxState.controller = new AbortController();

    document.addEventListener('click', (event) => {
        const target = deferredActivationTarget(event.target);
        if (!target) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        if (target.matches('[data-gallery-presentation-start]')) {
            if (deferredLightboxState.presentationPending) return;
            deferredLightboxState.presentationPending = true;
            const intent = galleryPresentationOptions();
            // Native fullscreen needs this original trusted click, before the
            // deferred import. Audio waits for the decoded first-photo reveal.
            if (intent.fullscreen && document.documentElement.requestFullscreen) {
                void document.documentElement.requestFullscreen().catch(() => {});
            }
        }
        showDeferredLightboxLoader(target);
        activateFullLightbox(setupToken, target).catch(async () => {
            hideDeferredLightboxLoader();
            // A playlist can be playing before the Lightbox opens.
            if (document.querySelector('[data-gallery-music-playlist]')) {
                await import('./gallery-music-player.js?v=20261216-p2c-localization-v1')
                    .then(({stopGalleryMusicViewer}) => stopGalleryMusicViewer())
                    .catch(() => {});
            }
        }).finally(() => {
            deferredLightboxState.presentationPending = false;
        });
    }, {capture: true, signal: deferredLightboxState.controller.signal});

    document.addEventListener('publicGalleryPhotoOrderChanged', () => {
        activateFullLightbox(setupToken).catch(() => {});
    }, {signal: deferredLightboxState.controller.signal});

    scheduleIdleLightboxActivation(setupToken);
    if (!deferredLightboxState.presentationConsumed
        && galleryPresentationRequested()
        && document.querySelector('[data-lightbox]')) {
        deferredLightboxState.presentationConsumed = true;
        void activateFullLightbox(setupToken).then(() => {
            if (setupToken === deferredLightboxState.setupToken) {
                deferredLightboxState.module.startGalleryPresentation();
            }
        }).catch(() => hideDeferredLightboxLoader());
    }

    if (!deferredLightboxState.initialImageConsumed) {
        const grid = document.querySelector('[data-lightbox-open-image-id]');
        const imageId = grid?.dataset.lightboxOpenImageId;
        if (imageId) {
            deferredLightboxState.initialImageConsumed = true;
            const identity = `[data-image-id="${CSS.escape(imageId)}"]`;
            document.querySelector(`[data-lightbox-image]${identity}, [data-lightbox-source]${identity}`)?.click();
        }
    }
}

/**
 * Releases deferred and full lightbox lifecycle state before public content changes.
 * @return {void} Invalidates pending activation work and tears down the loaded lightbox module.
 */
export function teardownGalleryLightbox() {
    deferredLightboxState.setupToken += 1;
    cancelDeferredActivation();
    deferredLightboxState.active = false;
    if (deferredLightboxState.module && typeof deferredLightboxState.module.teardownGalleryLightbox === 'function') {
        deferredLightboxState.module.teardownGalleryLightbox();
    }
}

/**
 * Loads tag suggestions only on admin forms that actually render tag inputs.
 *
 * @param {Document|Element} root Search root for tag inputs; defaults to the current document.
 * @return {void} Loads and initializes tag suggestions only when the root contains a tag input.
 */
export function setupTagSuggestions(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    if (!scope.querySelector('[data-tag-input]')) {
        return;
    }
    loadLightboxModule()
        .then((module) => module.setupTagSuggestions(scope))
        .catch(() => {});
}
