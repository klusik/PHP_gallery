/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/usage.js (canonical); public/assets/telemetry.js (compatibility copy)
 * Module Type: Browser Module
 *
 * Purpose:
 *   Collects bounded anonymous browser and photo-interaction telemetry.
 *
 * Responsibilities:
 *   - Preserve one photo-open state machine and bounded activation-origin vocabulary
 *   - Batch configured session, page, media and performance events
 *   - Keep canonical usage.js and compatibility telemetry.js byte-identical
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
 *   2026-05-04
 */

(/**
 * Install one privacy-safe usage collector for the current document.
 * @return {void} Registers bounded event collectors only when telemetry is enabled.
 */
function () {
    'use strict';

    const config = window.PHPGalleryTelemetry || {};
    if (!config.enabled || !config.endpoint) {
        return;
    }
    if (config.respectDnt && navigator.doNotTrack === '1') {
        return;
    }

    const sessionKey = 'php_gallery_telemetry_session_id';
    let sessionId = sessionStorage.getItem(sessionKey);
    if (!sessionId && window.crypto && typeof window.crypto.randomUUID === 'function') {
        sessionId = window.crypto.randomUUID();
        sessionStorage.setItem(sessionKey, sessionId);
    }
    if (!sessionId) {
        sessionId = String(Date.now()) + ':' + String(Math.random()).slice(2);
        sessionStorage.setItem(sessionKey, sessionId);
    }

    const queue = [];
    const maxBatchSize = 20;
    /**
     * Delay ordinary telemetry batches to coalesce nearby events.
     * Type: number. Units: milliseconds. Scope: one queued telemetry batch.
     * Consumers: scheduleFlush() timer.
     * Rationale: preserve batching while bounding delivery delay.
     */
    const TELEMETRY_BATCH_FLUSH_DELAY_MILLISECONDS = 750;
    /**
     * Defer navigation measurement until the current load dispatch has settled.
     * Type: number. Units: milliseconds. Scope: one completed document navigation.
     * Consumers: schedulePerformanceNavigation() task timer.
     * Rationale: read finalized navigation timing after load handlers return.
     */
    const TELEMETRY_NAVIGATION_DISPATCH_DELAY_MILLISECONDS = 0;
    /**
     * Batch finalized navigation measurements with nearby telemetry events.
     * Type: number. Units: milliseconds. Scope: initial navigation measurement events.
     * Consumers: schedulePerformanceNavigation() flush timer.
     * Rationale: preserve existing coalescing rather than sending a separate immediate request.
     */
    const TELEMETRY_NAVIGATION_FLUSH_DELAY_MILLISECONDS = 500;

    let flushTimer = null;
    let currentPhotoId = null;
    let currentPhotoGalleryId = null;
    let currentPhotoStartedAt = null;
    let currentPhotoMode = 'normal';
    let sessionStarted = sessionStorage.getItem(sessionKey + '_started') === '1';

    /**
     * Handle browser family.
     *
     * Used by browser-side gallery behavior.
     *
     * @return {string} Text result for the caller.
     */
    function browserFamily() {
        const agentData = navigator.userAgentData;
        if (agentData && Array.isArray(agentData.brands)) {
            const brands = agentData.brands.map((brand) => String(brand.brand).toLowerCase());
            if (brands.some((brand) => brand.includes('edge'))) {
                return 'edge';
            }
            if (brands.some((brand) => brand.includes('chrome') || brand.includes('chromium'))) {
                return 'chrome';
            }
        }
        const userAgent = navigator.userAgent.toLowerCase();
        if (userAgent.includes('edg/')) {
            return 'edge';
        }
        if (userAgent.includes('firefox/')) {
            return 'firefox';
        }
        if (userAgent.includes('opr/') || userAgent.includes('opera')) {
            return 'opera';
        }
        if (userAgent.includes('safari/') && !userAgent.includes('chrome/')) {
            return 'safari';
        }
        if (userAgent.includes('chrome/')) {
            return 'chrome';
        }
        return 'unknown';
    }

    /**
     * Handle browser major bucket.
     *
     * Used by browser-side gallery behavior.
     *
     * @return {number|null} Browser major version or null when it cannot be identified.
     */
    function browserMajorBucket() {
        const userAgent = navigator.userAgent.toLowerCase();
        const match = userAgent.match(/(?:chrome|firefox|version|edg|opr)\/(\d+)/);
        return match ? Number(match[1]) : null;
    }

    /**
     * Handle os family.
     *
     * Used by browser-side gallery behavior.
     *
     * @return {string} Text result for the caller.
     */
    function osFamily() {
        const platform = String(navigator.userAgentData?.platform || navigator.platform || '').toLowerCase();
        const userAgent = navigator.userAgent.toLowerCase();
        if (platform.includes('win') || userAgent.includes('windows')) {
            return 'windows';
        }
        if (platform.includes('mac') || userAgent.includes('mac os')) {
            return 'macos';
        }
        if (userAgent.includes('iphone') || userAgent.includes('ipad')) {
            return 'ios';
        }
        if (userAgent.includes('android')) {
            return 'android';
        }
        if (platform.includes('linux') || userAgent.includes('linux')) {
            return 'linux';
        }
        return 'unknown';
    }

    /**
     * Handle device type.
     *
     * Used by browser-side gallery behavior.
     *
     * @return {string} Text result for the caller.
     */
    function deviceType() {
        const userAgent = navigator.userAgent.toLowerCase();
        if (/bot|crawler|spider|slurp|headlesschrome|phantomjs/.test(userAgent)) {
            return 'bot';
        }
        if (userAgent.includes('ipad') || userAgent.includes('tablet')) {
            return 'tablet';
        }
        if (userAgent.includes('mobile') || userAgent.includes('iphone') || userAgent.includes('android')) {
            return 'phone';
        }
        return 'desktop';
    }

    /**
     * Handle base event.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {string} eventName Event name value.
     * @return {{event_name:string,source:string,session_id:string,occurred_at:string,route_name:string,page_kind:string,gallery_id:number|null,image_id:number|null,referrer_category:string,browser_family:string,browser_major_bucket:number|null,os_family:string,device_type:string,viewport_width:number|null,locale:string|null}} Client event with bounded browser and page metadata.
     */
    function baseEvent(eventName) {
        return {
            event_name: eventName,
            source: 'client',
            session_id: sessionId,
            occurred_at: new Date().toISOString(),
            route_name: config.routeName || 'unknown',
            page_kind: config.pageKind || 'unknown',
            gallery_id: config.galleryId || null,
            image_id: config.imageId || null,
            referrer_category: config.referrerCategory || 'unknown',
            browser_family: browserFamily(),
            browser_major_bucket: browserMajorBucket(),
            os_family: osFamily(),
            device_type: deviceType(),
            viewport_width: window.innerWidth || null,
            locale: navigator.language || null
        };
    }

    /**
     * Handle enqueue.
     *
     * @param {Record<string, unknown>} event Client telemetry event to append to the current batch.
     * @returns {void} Applies per-event sampling and queues or immediately flushes the event.
     */
    function enqueue(event) {
        const sampleRate = Number(config.sampleRate ?? 1);
        if (!(sampleRate > 0) || (sampleRate < 1 && Math.random() >= sampleRate)) {
            return;
        }
        event.sampled_rate = Math.min(1, sampleRate) * (event.sampled_rate ?? 1);
        queue.push(event);
        if (queue.length >= maxBatchSize) {
            flush();
            return;
        }
        scheduleFlush();
    }

    /**
     * Schedule flush.
     *
     * Used by browser-side gallery behavior.
     * @returns {void} Schedules at most one delayed batch flush.
     */
    function scheduleFlush() {
        if (flushTimer !== null) {
            return;
        }
        flushTimer = window.setTimeout(function () {
            flushTimer = null;
            flush();
        }, TELEMETRY_BATCH_FLUSH_DELAY_MILLISECONDS);
    }

    /**
     * Send the current event batch through sendBeacon or a same-origin keepalive request.
     * @returns {void} Clears the timer and sends queued events when any exist.
     */
    function flush() {
        if (flushTimer !== null) {
            window.clearTimeout(flushTimer);
            flushTimer = null;
        }
        if (!queue.length) {
            return;
        }
        const events = queue.splice(0, queue.length);
        const payload = JSON.stringify({events: events});
        if (navigator.sendBeacon) {
            const accepted = navigator.sendBeacon(config.endpoint, new Blob([payload], {type: 'application/json'}));
            if (accepted) {
                return;
            }
        }
        fetch(config.endpoint, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: payload,
            keepalive: true,
            credentials: 'same-origin'
        }).catch(() => {
            if (queue.length < maxBatchSize) {
                queue.unshift(...events.slice(0, maxBatchSize - queue.length));
            }
        });
    }

    /**
     * Handle visible width bucket.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {number} width Width value.
     * @return {string} Text result for the caller.
     */
    function visibleWidthBucket(width) {
        if (!width || width <= 0) {
            return 'unknown';
        }
        if (width <= 300) {
            return '0_300';
        }
        if (width <= 600) {
            return '301_600';
        }
        if (width <= 800) {
            return '601_800';
        }
        if (width <= 1200) {
            return '801_1200';
        }
        return '1201_plus';
    }

    /** Return the bounded browser-performance sampling rate.
     * @returns {number} Configured probability clamped between zero and one.
     */
    function performanceSamplingRate() {
        return Math.min(1, Math.max(0, Number(config.performanceSampleRate ?? 0.25)));
    }

    /** Return whether one optional browser-performance observation should be emitted.
     * @returns {boolean} Whether performance telemetry is enabled and passes sampling.
     */
    function performanceTelemetrySampled() {
        if (config.performanceEnabled === false) {
            return false;
        }
        const sampleRate = performanceSamplingRate();
        return sampleRate > 0 && (sampleRate >= 1 || Math.random() < sampleRate);
    }

    /**
     * Start page events.
     *
     * Used by browser-side gallery behavior.
     * @returns {void} Emits session start once and the current page view event.
     */
    function startPageEvents() {
        if (!sessionStarted) {
            sessionStarted = true;
            sessionStorage.setItem(sessionKey + '_started', '1');
            enqueue(baseEvent('public.session.started'));
        }
        enqueue(baseEvent(config.pageKind === 'gallery' ? 'public.gallery.viewed' : 'public.page.viewed'));
    }

    /**
     * Normalize the bounded origin bucket for one semantic photo activation.
     *
     * This value is intentionally low-cardinality and must never contain DOM
     * selectors, URLs, free-form labels, or user-provided content.
     *
     * @param {string} trigger Candidate activation origin.
     * @return {string} Privacy-safe activation origin bucket.
     */
    function photoOpenTrigger(trigger) {
        const normalized = String(trigger || 'unknown').toLowerCase();
        return ['click', 'keyboard', 'swipe', 'slideshow', 'history', 'direct', 'fallback', 'unknown'].includes(normalized)
            ? normalized
            : 'unknown';
    }

    /**
     * Start one semantic photo activation.
     *
     * Repeated observations of the same currently active image are no-ops. A
     * true A -> B transition closes A exactly once before B is opened.
     *
     * @param {*} imageId Image identifier.
     * @param {*} galleryId Gallery identifier.
     * @param {*} mode Lightbox display mode.
     * @param {*} trigger Privacy-safe activation origin bucket.
     * @return {boolean} True when a new semantic activation was emitted.
     */
    window.PHPGalleryTelemetryPhotoOpened = function (imageId, galleryId, mode, trigger) {
        const normalizedImageId = Number(imageId || 0);
        if (!Number.isFinite(normalizedImageId) || normalizedImageId <= 0) {
            return false;
        }
        if (currentPhotoId === normalizedImageId && currentPhotoStartedAt !== null) {
            return false;
        }
        window.PHPGalleryTelemetryPhotoClosed();
        currentPhotoId = normalizedImageId;
        currentPhotoGalleryId = galleryId || config.galleryId || null;
        currentPhotoStartedAt = performance.now();
        currentPhotoMode = mode === 'fullscreen' ? 'fullscreen' : 'normal';
        const event = baseEvent('public.photo.opened');
        event.image_id = normalizedImageId;
        event.gallery_id = currentPhotoGalleryId;
        event.page_kind = 'photo';
        event.context = {
            lightbox_mode: currentPhotoMode,
            trigger: photoOpenTrigger(trigger),
        };
        enqueue(event);
        flush();
        return true;
    };

    /**
     * Close the current semantic photo activation once and flush capped time.
     *
     * @return {boolean} True when an active interval was closed.
     */
    window.PHPGalleryTelemetryPhotoClosed = function () {
        if (currentPhotoId === null || currentPhotoStartedAt === null) {
            return false;
        }
        const durationMs = Math.min(
            Math.max(0, Math.round(performance.now() - currentPhotoStartedAt)),
            Number(config.maxPhotoViewSeconds || 900) * 1000
        );
        const event = baseEvent('public.photo.visible_time');
        event.image_id = currentPhotoId;
        event.gallery_id = currentPhotoGalleryId;
        event.page_kind = 'photo';
        event.duration_ms = durationMs;
        event.context = {lightbox_mode: currentPhotoMode};
        enqueue(event);
        flush();
        currentPhotoId = null;
        currentPhotoGalleryId = null;
        currentPhotoStartedAt = null;
        currentPhotoMode = 'normal';
        return true;
    };

    window.PHPGalleryTelemetryImageDecoded = function (imageId, galleryId, elapsedMs, mediaVariant, cacheResult, displayWidth, naturalWidth) {
        if (!performanceTelemetrySampled()) {
            return false;
        }
        const event = baseEvent('client.performance.image_decode');
        event.image_id = imageId || null;
        event.gallery_id = galleryId || config.galleryId || null;
        event.page_kind = 'photo';
        event.value_ms = Math.max(0, Math.round(elapsedMs || 0));
        event.media_variant = mediaVariant || 'unknown';
        event.cache_result = cacheResult || 'unknown';
        event.context = {
            display_width_bucket: visibleWidthBucket(displayWidth),
            natural_width_bucket: visibleWidthBucket(naturalWidth),
        };
        event.sampled_rate = performanceSamplingRate();
        enqueue(event);
        return true;
    };

    window.PHPGalleryTelemetryImageDisplayed = function (imageId, galleryId, elapsedMs, mediaVariant, cacheResult, displayWidth, naturalWidth) {
        if (!performanceTelemetrySampled()) {
            return false;
        }
        const event = baseEvent('client.performance.image_display');
        event.image_id = imageId || null;
        event.gallery_id = galleryId || config.galleryId || null;
        event.page_kind = 'photo';
        event.value_ms = Math.max(0, Math.round(elapsedMs || 0));
        event.media_variant = mediaVariant || 'unknown';
        event.cache_result = cacheResult || 'unknown';
        event.context = {
            display_width_bucket: visibleWidthBucket(displayWidth),
            natural_width_bucket: visibleWidthBucket(naturalWidth),
        };
        event.sampled_rate = performanceSamplingRate();
        enqueue(event);
        return true;
    };

    /**
     * Enqueue a decoded-cache observation without persisting media URLs.
     * @param {string} eventName Canonical cache event name.
     * @param {number|null} imageId Active image identity.
     * @param {number|null} galleryId Active gallery identity.
     * @param {string} sourceKind Bounded decoded-cache source kind.
     * @param {string|undefined} lookupPhase Preview, full-source or eviction phase.
     * @return {boolean} Whether cache telemetry is enabled and the event was queued.
     */
    window.PHPGalleryTelemetryCacheEvent = function (eventName, imageId, galleryId, sourceKind, lookupPhase) {
        if (config.cacheEnabled === false) {
            return false;
        }
        const event = baseEvent(eventName);
        event.image_id = imageId || null;
        event.gallery_id = galleryId || config.galleryId || null;
        event.cache_result = eventName === 'cache.lightbox.hit'
            ? 'hit'
            : (eventName === 'cache.lightbox.miss' ? 'miss' : (eventName === 'cache.lightbox.evicted' ? 'evicted' : 'unknown'));
        event.context = {
            source_kind: sourceKind === 'decoded_lightbox' ? sourceKind : 'unknown',
            lookup_phase: ['current_preview', 'current_full', 'eviction'].includes(lookupPhase) ? lookupPhase : 'unknown',
        };
        enqueue(event);
        return true;
    };


    /**
     * Handle card from telemetry click.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {Event} event Browser or application event.
     * @return {Element|null} Lightbox card/source owned by the clicked target, or null when excluded.
     */
    function cardFromTelemetryClick(event) {
        if (!(event.target instanceof Element)) {
            return null;
        }
        if (event.target.closest('form, [data-admin-inline-editor], [data-photo-map], [data-gallery-map-url]')) {
            return null;
        }
        return event.target.closest('[data-lightbox-image], [data-lightbox-source]');
    }

    /**
     * Handle setup lightbox fallback observers.
     *
     * Used by browser-side gallery behavior.
     * @returns {void} Installs fallback photo-open listeners only when the native lightbox collector does not own them.
     */
    function setupLightboxFallbackObservers() {
        document.addEventListener('click', function (event) {
            if (window.PHPGalleryTelemetryLightboxOwner === 'native') {
                return;
            }
            const card = cardFromTelemetryClick(event);
            if (!card) {
                return;
            }
            const imageId = Number(card.dataset.imageId || 0);
            if (imageId <= 0) {
                return;
            }
            window.PHPGalleryTelemetryPhotoOpened(
                imageId,
                Number(card.dataset.galleryId || config.galleryId || 0),
                document.fullscreenElement ? 'fullscreen' : 'normal',
                'fallback'
            );
        }, true);

        document.addEventListener('click', function (event) {
            if (window.PHPGalleryTelemetryLightboxOwner === 'native' || !(event.target instanceof Element)) {
                return;
            }
            if (event.target.closest('[data-lightbox-action="close"]')) {
                window.PHPGalleryTelemetryPhotoClosed();
            }
        }, true);

        const overlay = document.querySelector('[data-lightbox]');
        if (!overlay || !window.MutationObserver) {
            return;
        }
        const observer = new MutationObserver(function () {
            if (window.PHPGalleryTelemetryLightboxOwner !== 'native' && overlay.hidden) {
                window.PHPGalleryTelemetryPhotoClosed();
            }
        });
        observer.observe(overlay, {attributes: true, attributeFilter: ['hidden']});
    }

    /**
     * Collect performance navigation.
     *
     * Used by browser-side gallery behavior.
     * @return {void} Queues only positive finalized navigation timings.
     */
    function collectPerformanceNavigation() {
        const navigation = performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
        if (!navigation) {
            return;
        }
        if (!performanceTelemetrySampled()) {
            return;
        }
        const event = baseEvent('client.performance.page_load');
        const elapsed = Number(navigation.loadEventEnd) - Number(navigation.startTime || 0);
        // A missing/unfinished navigation entry is not a measured zero-ms load.
        if (!Number.isFinite(elapsed) || elapsed <= 0) {
            return;
        }
        event.value_ms = Math.max(1, Math.round(elapsed));
        event.sampled_rate = performanceSamplingRate();
        enqueue(event);
    }

    window.addEventListener('error', function () {
        const sampleRate = Number(config.errorSampleRate ?? 1);
        if (!(sampleRate > 0) || (sampleRate < 1 && Math.random() >= sampleRate)) {
            return;
        }
        const event = baseEvent('client.error.javascript');
        event.error_kind = 'javascript_error';
        event.sampled_rate = Math.min(1, sampleRate);
        enqueue(event);
    });

    window.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            window.PHPGalleryTelemetryPhotoClosed();
            flush();
        }
    });

    window.addEventListener('pagehide', function () {
        window.PHPGalleryTelemetryPhotoClosed();
        flush();
    });

    startPageEvents();
    setupLightboxFallbackObservers();
    /**
     * Schedule after load handlers settle, including scripts loaded after window.load.
     * @return {void} Queues measurement and the existing delayed batch flush.
     */
    function schedulePerformanceNavigation() {
        // Defer measurement until all handlers for the current load event finish.
        // Type: integer. Units: milliseconds. Scope: one document navigation.
        // Consumers: finalized navigation timing collector.
        // Rationale: the next task sees loadEventEnd after the load handler returns.
        window.setTimeout(
            /**
             * Measure a finalized navigation and schedule its ordinary telemetry batch.
             * @return {void} Queues a measurement and its delayed flush.
             */
            function () {
                collectPerformanceNavigation();
                // Keep the existing batch delay rather than send an extra immediate request.
                // Type: integer. Units: milliseconds. Scope: the queued telemetry batch.
                // Consumers: the collector flush callback.
                // Rationale: a short batching interval coalesces initial page and timing events.
                window.setTimeout(flush, TELEMETRY_NAVIGATION_FLUSH_DELAY_MILLISECONDS);
            }, TELEMETRY_NAVIGATION_DISPATCH_DELAY_MILLISECONDS);

    }
    if (document.readyState === 'complete') {
        schedulePerformanceNavigation();
    } else {
        window.addEventListener('load', schedulePerformanceNavigation, {once: true});
    }
})();
