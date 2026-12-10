/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/description-overlay-renderer.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Renders a safe, styled photo-description overlay in an existing stage.
 *
 * Responsibilities:
 *   - Validate presentation modes and bounded style values
 *   - Render plain description text without interpreting HTML
 *   - Keep presentation styling within the gallery's allowlisted contract
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

/**
 * @typedef {Object} DescriptionOverlayConfig
 * @property {boolean} slideshow Whether the overlay is enabled during slideshow.
 * @property {boolean} fullscreen Whether it is enabled in manual fullscreen.
 * @property {boolean} lightbox Whether it is enabled in the ordinary lightbox.
 * @property {'sans'|'serif'|'mono'} font Allowlisted local font family.
 * @property {number} size Font size in CSS pixels, from 16 through 64.
 * @property {number} weight Font weight from 300 through 800 in steps of 100.
 * @property {string} color Hex RGB text color.
 * @property {number} opacity Text opacity percentage from 0 through 100.
 * @property {'top-left'|'top-center'|'top-right'|'bottom-left'|'bottom-center'|'bottom-right'} position Stage position.
 * @property {'left'|'center'|'right'} align Text alignment.
 * @property {boolean} outline Whether the text outline is enabled.
 * @property {string} outline_color Hex RGB outline color.
 * @property {number} outline_width Outline width in CSS pixels, from 0 through 4.
 * @property {boolean} shadow Whether the text shadow is enabled.
 * @property {string} shadow_color Hex RGB shadow color.
 * @property {number} shadow_blur Shadow blur in CSS pixels, from 0 through 24.
 * @property {number} shadow_strength Shadow opacity percentage from 0 through 100.
 */

/**
 * Purpose: define fallback values for legacy, absent and malformed configuration.
 * Type: DescriptionOverlayConfig frozen as an object.
 * Units: font size, outline width and shadow blur in CSS pixels; weight in
 *     font-weight units; opacity and shadow strength in whole percentage points.
 * Scope: one description-overlay render using missing or invalid field values.
 * Consumers: normalizeDescriptionOverlayConfig() and renderPhotoDescriptionOverlay().
 * Rationale: maintain legible text while keeping the overlay disabled for all
 *     three viewer modes until a gallery or photo explicitly opts in.
 * Numeric defaults: size 32 px balances readability and photo visibility;
 *     weight 600 adds emphasis without a heavy display face; opacity 100% keeps
 *     the selected color exact; outline width 1 px is a restrained enabled
 *     fallback; shadow blur 8 px and strength 45% retain contrast without a
 *     visible backing surface.
 * @type {Readonly<DescriptionOverlayConfig>}
 */
const DEFAULT_DESCRIPTION_OVERLAY_CONFIG = Object.freeze({
    slideshow: false,
    fullscreen: false,
    lightbox: false,
    font: 'sans',
    size: 32,
    weight: 600,
    color: '#ffffff',
    opacity: 100,
    position: 'bottom-center',
    align: 'center',
    outline: false,
    outline_color: '#000000',
    outline_width: 1,
    shadow: true,
    shadow_color: '#000000',
    shadow_blur: 8,
    shadow_strength: 45,
});

/**
 * Purpose: restrict placement to the six supported photo-safe anchors.
 * Type: Set<string> used as a read-only allowlist.
 * Units: named top/bottom and left/center/right positions.
 * Scope: public rendering and Admin preview normalization.
 * Consumers: normalizeDescriptionOverlayConfig().
 * Rationale: prevent arbitrary placement values from reaching presentation CSS.
 * @type {Set<string>}
 */
const DESCRIPTION_OVERLAY_POSITIONS = new Set([
    'top-left', 'top-center', 'top-right',
    'bottom-left', 'bottom-center', 'bottom-right',
]);
/**
 * Purpose: restrict caption alignment to supported text alignments.
 * Type: Set<string> used as a read-only allowlist.
 * Units: CSS text-alignment values.
 * Scope: public rendering and Admin preview normalization.
 * Consumers: normalizeDescriptionOverlayConfig().
 * Rationale: keep alignment choices explicit and safe for shared CSS.
 * @type {Set<string>}
 */
const DESCRIPTION_OVERLAY_ALIGNS = new Set(['left', 'center', 'right']);

/**
 * Purpose: bound settings to the server's editor and public-renderer contract.
 * Type: immutable object of minimum/maximum/step numeric settings.
 * Units: CSS pixels for size/outline/blur, whole percentage points for
 *     opacity/strength, and font-weight units for weight.
 * Scope: browser normalization of public photo-description overlay settings.
 * Consumers: normalizeDescriptionOverlayConfig().
 * Rationale: match server validation and prevent unbounded browser styling.
 * Values: size 16–64 px fits narrow and large stages; weight 300–800 in 100
 *     unit steps maps to supported local font weights; opacity and strength
 *     0–100% retain explicit transparent/opaque choices; outline 0–4 px and
 *     blur 0–24 px bound effects to restrained photo text treatments.
 * @type {Readonly<{size:{min:number,max:number},weight:{min:number,max:number,step:number},opacity:{min:number,max:number},outlineWidth:{min:number,max:number},shadowBlur:{min:number,max:number},shadowStrength:{min:number,max:number}}>}
 */
const DESCRIPTION_OVERLAY_LIMITS = Object.freeze({
    size: Object.freeze({min: 16, max: 64}),
    weight: Object.freeze({min: 300, max: 800, step: 100}),
    opacity: Object.freeze({min: 0, max: 100}),
    outlineWidth: Object.freeze({min: 0, max: 4}),
    shadowBlur: Object.freeze({min: 0, max: 24}),
    shadowStrength: Object.freeze({min: 0, max: 100}),
});

/**
 * Check whether a value is a finite number within an inclusive range.
 * @param {unknown} value Candidate numeric setting.
 * @param {number} minimum Inclusive lower bound.
 * @param {number} maximum Inclusive upper bound.
 * @return {boolean} True for an in-range finite number.
 */
function isBoundedNumber(value, minimum, maximum) {
    return typeof value === 'number' && Number.isFinite(value)
        && value >= minimum && value <= maximum;
}

/**
 * Return a safe RGB color or the field's fixed fallback.
 * @param {unknown} value Candidate color.
 * @param {string} fallback Safe fallback color.
 * @return {string} A six-digit hexadecimal RGB color.
 */
function safeDescriptionOverlayColor(value, fallback) {
    return typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value)
        ? value : fallback;
}

/**
 * Normalize one server-rendered style object against the browser presentation contract.
 * @param {DescriptionOverlayConfig|Object<string, unknown>} input Candidate normalized settings.
 * @return {DescriptionOverlayConfig} Bounded settings with safe defaults for invalid fields.
 */
function normalizeDescriptionOverlayConfig(input) {
    const config = input && typeof input === 'object' ? input : {};
    const fallback = DEFAULT_DESCRIPTION_OVERLAY_CONFIG;
    const weight = config.weight;
    return {
        slideshow: config.slideshow === true,
        fullscreen: config.fullscreen === true,
        lightbox: config.lightbox === true,
        font: ['sans', 'serif', 'mono'].includes(config.font) ? config.font : fallback.font,
        size: isBoundedNumber(config.size, DESCRIPTION_OVERLAY_LIMITS.size.min,
            DESCRIPTION_OVERLAY_LIMITS.size.max) ? config.size : fallback.size,
        weight: isBoundedNumber(weight, DESCRIPTION_OVERLAY_LIMITS.weight.min,
            DESCRIPTION_OVERLAY_LIMITS.weight.max)
            && weight % DESCRIPTION_OVERLAY_LIMITS.weight.step === 0
            ? weight : fallback.weight,
        color: safeDescriptionOverlayColor(config.color, fallback.color),
        opacity: isBoundedNumber(config.opacity, DESCRIPTION_OVERLAY_LIMITS.opacity.min,
            DESCRIPTION_OVERLAY_LIMITS.opacity.max) ? config.opacity : fallback.opacity,
        position: DESCRIPTION_OVERLAY_POSITIONS.has(config.position)
            ? config.position : fallback.position,
        align: DESCRIPTION_OVERLAY_ALIGNS.has(config.align) ? config.align : fallback.align,
        outline: config.outline === true,
        outline_color: safeDescriptionOverlayColor(config.outline_color, fallback.outline_color),
        outline_width: isBoundedNumber(config.outline_width,
            DESCRIPTION_OVERLAY_LIMITS.outlineWidth.min,
            DESCRIPTION_OVERLAY_LIMITS.outlineWidth.max)
            ? config.outline_width : fallback.outline_width,
        shadow: config.shadow === true,
        shadow_color: safeDescriptionOverlayColor(config.shadow_color, fallback.shadow_color),
        shadow_blur: isBoundedNumber(config.shadow_blur,
            DESCRIPTION_OVERLAY_LIMITS.shadowBlur.min,
            DESCRIPTION_OVERLAY_LIMITS.shadowBlur.max)
            ? config.shadow_blur : fallback.shadow_blur,
        shadow_strength: isBoundedNumber(config.shadow_strength,
            DESCRIPTION_OVERLAY_LIMITS.shadowStrength.min,
            DESCRIPTION_OVERLAY_LIMITS.shadowStrength.max)
            ? config.shadow_strength : fallback.shadow_strength,
    };
}

/**
 * Render a plain-text photo description using the shared public and Admin preview renderer.
 * The target is an empty, positioned stage child. The generated text node is always
 * aria-hidden because the existing metadata description remains the accessible source.
 *
 * @param {HTMLElement} target Empty overlay container inside the photo stage.
 * @param {string} description Current photo description, treated as plain text.
 * @param {DescriptionOverlayConfig|Object<string, unknown>} config Normalized style and mode settings.
 * @param {'slideshow'|'fullscreen'|'lightbox'|'none'} mode Resolved active viewer mode.
 * @return {void} Updates the target visibility, text and allowlisted presentation variables.
 */
export function renderPhotoDescriptionOverlay(target, description, config, mode) {
    if (!(target instanceof HTMLElement)) return;
    const normalized = normalizeDescriptionOverlayConfig(config);
    const text = typeof description === 'string' ? description.trim() : '';
    const enabled = mode !== 'none' && normalized[mode] === true && text !== '';
    if (!enabled) {
        target.replaceChildren();
        target.hidden = true;
        target.removeAttribute('data-position');
        target.removeAttribute('data-align');
        target.removeAttribute('data-font');
        target.classList.remove('is-outline-enabled', 'is-shadow-enabled');
        return;
    }
    let textNode = target.querySelector('[data-description-overlay-text]');
    if (!(textNode instanceof HTMLElement)) {
        textNode = document.createElement('span');
        textNode.className = 'description-overlay-text';
        textNode.dataset.descriptionOverlayText = '';
        textNode.setAttribute('aria-hidden', 'true');
        target.replaceChildren(textNode);
    }
    if (textNode.textContent !== text) textNode.textContent = text;
    target.dataset.position = normalized.position;
    target.dataset.align = normalized.align;
    target.dataset.font = normalized.font;
    target.style.setProperty('--description-overlay-size', `${normalized.size}px`);
    target.style.setProperty('--description-overlay-weight', String(normalized.weight));
    target.style.setProperty('--description-overlay-color', normalized.color);
    target.style.setProperty('--description-overlay-opacity', String(normalized.opacity / 100));
    target.style.setProperty('--description-overlay-outline-color', normalized.outline_color);
    target.style.setProperty('--description-overlay-outline-width', `${normalized.outline_width}px`);
    target.style.setProperty('--description-overlay-shadow-color', normalized.shadow_color);
    target.style.setProperty('--description-overlay-shadow-blur', `${normalized.shadow_blur}px`);
    target.style.setProperty('--description-overlay-shadow-strength', String(normalized.shadow_strength / 100));
    target.classList.toggle('is-outline-enabled', normalized.outline);
    target.classList.toggle('is-shadow-enabled', normalized.shadow);
    target.hidden = false;
}
