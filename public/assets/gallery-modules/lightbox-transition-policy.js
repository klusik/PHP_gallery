/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/lightbox-transition-policy.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Own session-only manual fullscreen settings and transition timing policy.
 *
 * Responsibilities:
 *   - Keep the manual transition duration local to one viewer session
 *   - Keep the compact range accessible and synchronized with fullscreen state
 *   - Apply configured duration, immediate, and reduced-motion behavior
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

/**
 * Manual transition choices and translated labels are rendered by the PHP view.
 * Type: array of integer milliseconds. Units: milliseconds. Scope: one viewer.
 * Consumers: range control and selectLightboxTransition().
 * Rationale: keep Off and the existing four speeds available during manual viewing.
 */
const LIGHTBOX_MANUAL_TRANSITION_DURATIONS = [0, 80, 500, 1000, 2000];

/**
 * Use the Medium preset for manual viewing before a visitor selects a speed.
 * Type: number. Units: preset index. Scope: one viewer. Consumers:
 * createLightboxManualTransitionControl(). Rationale: allow a gradual fade
 * between prepared originals while keeping deliberate manual input responsive.
 */
const LIGHTBOX_MANUAL_TRANSITION_DEFAULT_INDEX = 2;

/**
 * Bound all configured lightbox fades to the coordinator's accepted maximum.
 * Type: number. Units: milliseconds. Scope: one fullscreen image transition.
 * Consumers: selectLightboxTransition().
 * Rationale: preserve slideshow timing overrides while keeping animation bounded.
 */
const LIGHTBOX_TRANSITION_MAX_DURATION_MILLISECONDS = 30000;

/**
 * Attach behavior to the manual fullscreen transition range.
 * @param {HTMLElement} overlay Server-rendered lightbox root containing the
 *     independent manual transition control.
 * @param {{signal?:AbortSignal,onInteraction?:function(boolean):void}} [options={}]
 *     Optional lifecycle signal and interaction callback. The callback receives
 *     true while the user is actively manipulating the range and false when
 *     interaction ends.
 * @returns {{duration:number, interacting:boolean,
 *     sync:function({fullscreen:boolean,slideshow:boolean}):void}} Session
 *     duration, interaction state, and HUD visibility synchronizer.
 */
export function createLightboxManualTransitionControl(
    overlay,
    options = {},
) {
    const signal = options.signal;
    const onInteraction = options.onInteraction || (() => {});
    const container = overlay.querySelector('[data-lightbox-manual-transition]');
    const input = container?.querySelector(
        '[data-lightbox-manual-transition-duration]',
    );
    const defaultDuration = LIGHTBOX_MANUAL_TRANSITION_DURATIONS[LIGHTBOX_MANUAL_TRANSITION_DEFAULT_INDEX];
    if (!container || !input) {
        return {
            duration: defaultDuration,
            interacting: false,
            /** Keep calls safe when the optional control is absent.
             * @param {{fullscreen:boolean,slideshow:boolean}} state Current
             *     viewer fullscreen and slideshow states.
             * @returns {void} No-op because the control markup is unavailable.
             */
            sync(state) {},
        };
    }

    let duration = defaultDuration;
    let interacting = false;
    const optionLabels = Array.from(container.querySelectorAll(
        '[data-lightbox-speed-option]',
    ));

    const setInteracting = (value) => {
        if (interacting === value) return;
        interacting = value;
        onInteraction(interacting);
    };
    const view = overlay.ownerDocument?.defaultView;
    const update = () => {
        const index = Math.max(0, Math.min(
            LIGHTBOX_MANUAL_TRANSITION_DURATIONS.length - 1,
            Number(input.value) || 0,
        ));
        duration = LIGHTBOX_MANUAL_TRANSITION_DURATIONS[index];
        optionLabels.forEach((option, optionIndex) => {
            option.classList.toggle('is-selected', optionIndex === index);
        });
        const selected = optionLabels[index]?.textContent?.trim()
            || `${duration} ms`;
        input.setAttribute('aria-valuetext', `${selected} (${duration} ms)`);
    };
    input.addEventListener('input', update, {signal});
    input.addEventListener('pointerdown', () => setInteracting(true), {signal});
    input.addEventListener('keydown', () => setInteracting(true), {signal});
    input.addEventListener('keyup', () => setInteracting(false), {signal});
    input.addEventListener('blur', () => setInteracting(false), {signal});
    view?.addEventListener('pointerup', () => setInteracting(false), {signal});
    view?.addEventListener('pointercancel', () => setInteracting(false), {signal});
    view?.addEventListener('blur', () => setInteracting(false), {signal});
    update();

    return {
        /**
         * Return the currently selected manual transition duration.
         * @returns {number} Selected duration in milliseconds.
         */
        get duration() { return duration; },
        /**
         * Return whether the visitor is currently changing the range.
         * @returns {boolean} True during pointer or keyboard manipulation.
         */
        get interacting() { return interacting; },
        /**
         * Show the control in fullscreen outside active slideshow playback;
         * its stored session choice still governs manual steps during playback.
         * @param {{fullscreen:boolean,slideshow:boolean}} state Current viewer
         *     fullscreen and slideshow presentation states.
         * @returns {void} Updates the control's hidden state.
         */
        sync(state) {
            container.hidden = !state.fullscreen || Boolean(state.slideshow);
            if (container.hidden) setInteracting(false);
        },
    };
}

/**
 * Select the requested fade duration while respecting direct safety overrides.
 * @param {{duration:number, immediate?:boolean, reducedMotion?:boolean}} options
 *     Requested duration in milliseconds, transition urgency, and motion
 *     preference. Invalid durations use the established 80 ms default.
 * @returns {{duration:number,reason:string}} Chosen duration and a stable
 *     machine-readable explanation for diagnostics/tests.
 */
export function selectLightboxTransition(options) {
    const duration = options.duration;
    const immediate = options.immediate ?? false;
    const reducedMotion = options.reducedMotion ?? false;
    if (immediate) return {duration: 0, reason: 'immediate'};
    if (reducedMotion) return {duration: 0, reason: 'reduced-motion'};
    if (duration === 0) return {duration: 0, reason: 'configured'};
    return {
        duration: Number.isFinite(duration) && duration >= 0
            ? Math.min(duration, LIGHTBOX_TRANSITION_MAX_DURATION_MILLISECONDS)
            : 80,
        reason: 'configured',
    };
}
