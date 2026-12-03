/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-gallery-date-suggestion.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Applies per-gallery EXIF date suggestions without reloading the gallery editor.
 *
 * Responsibilities:
 *   - Intercept only the focused EXIF date suggestion action
 *   - Keep the no-JavaScript submit and redirect fallback intact
 *   - Refresh the visible date range fields and suggestion panel after a successful save
 *   - Forward durable side-panel mutations to the shared public-context completion coordinator
 *   - Reuse the same endpoint for the full editor and side-panel editor contexts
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
 *   2026-09-02
 */

import { i18nForElement } from './admin-core.js?v=20261003-scoped-i18n-v1-20261203-r1';

/**
 * Selector for the explicit button that applies an EXIF date suggestion.
 * Type: string.
 * Units: CSS selector.
 * Scope: delegated Admin gallery date-suggestion actions.
 * Consumers: setupAdminGalleryDateSuggestion().
 * Rationale: limit interception to the server-rendered apply control. Value: `[data-admin-gallery-date-apply]`.
 */
const APPLY_SELECTOR = '[data-admin-gallery-date-apply]';
/**
 * Selector for a server-rendered EXIF date suggestion panel.
 * Type: string.
 * Units: CSS selector.
 * Scope: one gallery date-suggestion component.
 * Consumers: replaceSuggestionPanel() and setupAdminGalleryDateSuggestion().
 * Rationale: target only the panel refreshed after a successful suggestion action. Value: `[data-admin-gallery-date-suggestion]`.
 */
const SUGGESTION_SELECTOR = '[data-admin-gallery-date-suggestion]';

/**
 * Return a JSON object from a fetch response, including useful diagnostics for HTML error pages.
 *
 * @param {Response} response Server response returned by fetch.
 * @param {Element} contextElement Element owning this Admin request.
 * @return {Promise<Record<string, *>>} Parsed JSON response.
 */
async function readJsonResponse(response, contextElement) {
    const text = await response.text();
    try {
        return JSON.parse(text);
    } catch (error) {
        throw new Error(text.trim().startsWith('<')
            ? i18nForElement(contextElement, 'admin.gallery_dates.js_html_response', 'The server returned HTML instead of JSON. Check the admin logs or PHP error log.')
            : i18nForElement(contextElement, 'admin.gallery_dates.js_invalid_json', 'The server returned an invalid JSON response.'));
    }
}

/**
 * Find or create the admin notice element used for in-place feedback.
 *
 * @param {Element} contextElement Element owning this Admin interaction.
 * @return {HTMLElement} Notice container.
 */
function ensureAdminNotice(contextElement) {
    const panel = contextElement.closest('[data-admin-side-panel]');
    const panelStatus = panel?.querySelector('[data-admin-side-panel-status]');
    if (panelStatus instanceof HTMLElement) {
        return panelStatus;
    }

    const existing = document.querySelector('.notice');
    if (existing instanceof HTMLElement) {
        return existing;
    }

    const notice = document.createElement('div');
    notice.className = 'notice';
    notice.setAttribute('role', 'status');
    notice.setAttribute('aria-live', 'polite');

    const hero = document.querySelector('.admin-edit-gallery-hero, .admin-dashboard-hero');
    if (hero?.parentNode) {
        hero.parentNode.insertBefore(notice, hero.nextSibling);
        return notice;
    }

    document.body.prepend(notice);
    return notice;
}

/**
 * Show an admin notice without replacing the current editor page.
 *
 * @param {string} message Human-readable message returned by the server.
 * @param {Element} contextElement Element owning this Admin interaction.
 * @param {boolean} isError Whether the message reports an error.
 * @return {void} Displays the message in the existing Admin notice region.
 */
function showAdminNotice(message, contextElement, isError = false) {
    const notice = ensureAdminNotice(contextElement);
    notice.textContent = message;
    notice.hidden = false;
    notice.classList.toggle('is-alert', isError);
    if (notice.matches('[data-admin-side-panel-status]')) {
        notice.classList.remove('visually-hidden');
        notice.classList.add('notice');
    }
}

/**
 * Return the suggestion panel that owns an apply button.
 *
 * @param {HTMLButtonElement} button Button that started the action.
 * @return {HTMLElement|null} Owning suggestion panel, if present.
 */
function suggestionPanelForButton(button) {
    const panel = button.closest(SUGGESTION_SELECTOR);
    return panel instanceof HTMLElement ? panel : null;
}

/**
 * Return the gallery id carried by the suggestion component or parent form.
 *
 * @param {HTMLFormElement|null} form Parent editor form, when the button belongs to one.
 * @param {HTMLElement|null} panel Owning suggestion panel.
 * @return {string} Gallery id value for the request payload.
 */
function galleryIdForRequest(form, panel) {
    const panelGalleryId = panel?.dataset.adminGalleryDateGalleryId || '';
    if (panelGalleryId !== '') {
        return panelGalleryId;
    }

    const galleryInput = form?.querySelector('input[name="id"], input[name="gallery_id"]');
    return galleryInput instanceof HTMLInputElement ? galleryInput.value : '';
}

/**
 * Return the CSRF token carried by the suggestion component or parent form.
 *
 * @param {HTMLFormElement|null} form Parent editor form, when the button belongs to one.
 * @param {HTMLElement|null} panel Owning suggestion panel.
 * @return {string} CSRF token value for the request payload.
 */
function csrfTokenForRequest(form, panel) {
    const panelToken = panel?.dataset.adminGalleryDateCsrf || '';
    if (panelToken !== '') {
        return panelToken;
    }

    const csrfInput = form?.querySelector('input[name="csrf_token"]');
    return csrfInput instanceof HTMLInputElement ? csrfInput.value : '';
}

/**
 * Return the focused apply endpoint used by the reusable suggestion component.
 *
 * @param {HTMLFormElement|null} form Parent editor form, when the button belongs to one.
 * @param {HTMLButtonElement} button Button that started the action.
 * @param {HTMLElement|null} panel Owning suggestion panel.
 * @return {string} URL used for the apply request.
 */
function endpointForRequest(form, button, panel) {
    return button.getAttribute('formaction')
        || panel?.dataset.adminGalleryDateEndpoint
        || form?.getAttribute('action')
        || window.location.href;
}

/**
 * Update one input value and notify browser enhancements about the change.
 *
 * @param {HTMLFormElement} form Gallery editor form.
 * @param {string} name Input name to update.
 * @param {string} value New input value.
 * @return {void} Updates the matching input and emits bubbling input and change events when found.
 */
function updateDateInput(form, name, value) {
    const input = form.querySelector(`input[name="${name}"]`);
    if (!(input instanceof HTMLInputElement)) {
        return;
    }
    input.value = value || '';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    input.dispatchEvent(new Event('change', {bubbles: true}));
}

/**
 * Replace the visible suggestion panel with refreshed server-rendered markup.
 *
 * @param {HTMLButtonElement} button Button that started the action.
 * @param {string} html New suggestion panel HTML.
 * @return {void} Replaces the owning suggestion panel when valid markup and a matching panel exist.
 */
function replaceSuggestionPanel(button, html) {
    if (!html) {
        return;
    }
    const panel = button.closest(SUGGESTION_SELECTOR);
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    panel.outerHTML = html;
}

/**
 * Forward a durable side-panel date mutation to the shared completion coordinator.
 *
 * The date-suggestion module keeps ownership of its two date inputs and compact
 * suggestion fragment. The coordinator remains authoritative for refreshing the
 * public gallery hero/card contexts affected by the persisted date-range change.
 *
 * @param {HTMLButtonElement} button Button that started the action.
 * @param {Record<string, *>} result Canonical server mutation response.
 * @return {void} Emits the shared mutation event for a valid durable side-panel response.
 */
function dispatchDateSuggestionMutationResult(button, result) {
    if (!(button.closest('[data-admin-side-panel]') instanceof HTMLElement)) {
        return;
    }
    if (!result || typeof result !== 'object' || !result.mutation || !Array.isArray(result.contexts)) {
        return;
    }

    button.dispatchEvent(new CustomEvent('php-gallery:auxiliary-mutation-success', {
        bubbles: true,
        detail: {
            source: 'gallery-date-suggestion',
            result,
        },
    }));
}

/**
 * Apply the current gallery EXIF date suggestion through AJAX.
 *
 * @param {HTMLFormElement|null} form Gallery editor form, if the button belongs to one.
 * @param {HTMLButtonElement} button Suggestion apply button.
 * @return {Promise<void>} Applies the suggestion and updates the editor feedback.
 */
async function applyGalleryDateSuggestion(form, button) {
    const originalText = button.textContent || '';
    const panel = suggestionPanelForButton(button);
    const panelContext = button.closest('[data-admin-side-panel]');
    const noticeContext = panelContext instanceof HTMLElement ? panelContext : button;
    button.disabled = true;
    button.textContent = i18nForElement(button, 'admin.operations.working', 'Working...');

    try {
        const formData = new FormData();
        const csrfToken = csrfTokenForRequest(form, panel);
        const galleryId = galleryIdForRequest(form, panel);
        if (csrfToken !== '') {
            formData.set('csrf_token', csrfToken);
        }
        if (galleryId !== '') {
            formData.set('gallery_id', galleryId);
            formData.set('id', galleryId);
        }
        formData.set('return_tab', 'admin-edit-identity');
        formData.set('action', 'apply_exif_date_suggestion');
        formData.set('ajax', '1');

        const response = await fetch(endpointForRequest(form, button, panel), {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        const result = await readJsonResponse(response, button);
        if (!response.ok || !result.ok) {
            throw new Error(result.message || result.error || i18nForElement(button, 'admin.gallery_dates.js_apply_failed', 'The date could not be set from photos.'));
        }

        if (form instanceof HTMLFormElement) {
            updateDateInput(form, 'gallery_date', result.gallery_date || '');
            updateDateInput(form, 'gallery_date_end', result.gallery_date_end || '');
        }
        // Dispatch before replacing the owning fragment so closest(side-panel) still resolves from the live button.
        dispatchDateSuggestionMutationResult(button, result);
        replaceSuggestionPanel(button, result.suggestion_html || '');
        showAdminNotice(result.message || i18nForElement(noticeContext, 'admin.gallery_dates.js_applied', 'Date set from photos.'), noticeContext);
    } catch (error) {
        showAdminNotice(error instanceof Error ? error.message : String(error), noticeContext, true);
        button.disabled = false;
        button.textContent = originalText;
    }
}

/**
 * Initialize in-place EXIF date suggestion handling for gallery editor forms.
 * @return {void} Installs delegated handlers for dynamically rendered suggestions.
 */
export function setupAdminGalleryDateSuggestions() {
    if (document.body?.dataset.adminGalleryDateSuggestionsBound === '1') {
        return;
    }
    if (document.body) {
        document.body.dataset.adminGalleryDateSuggestionsBound = '1';
    }

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target.closest(APPLY_SELECTOR) : null;
        if (!(target instanceof HTMLButtonElement)) {
            return;
        }

        const form = target.form instanceof HTMLFormElement ? target.form : target.closest('form');
        event.preventDefault();
        applyGalleryDateSuggestion(form instanceof HTMLFormElement ? form : null, target);
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        const submitter = event.submitter;
        if (!(form instanceof HTMLFormElement) || !(submitter instanceof HTMLButtonElement)) {
            return;
        }
        if (!submitter.matches(APPLY_SELECTOR)) {
            return;
        }

        event.preventDefault();
        applyGalleryDateSuggestion(form, submitter);
    });
}
