/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: public/assets/gallery-modules/admin-update-notes.js
 * Module Type: Browser Module
 * Purpose: Keep dynamically refreshed release-note pickers usable in Updates and drawers.
 * Responsibilities: Delegate selection, reject stale responses and replace installed notes in place.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/**
 * Purpose: Own the latest selection request for each viewer.
 * Type: WeakMap<HTMLElement, AbortController>.
 * Units: one abort controller per viewer.
 * Scope: browser document, weakly held DOM fragments.
 * Consumers: loadVersion(), refreshUpdateNotes().
 * Rationale: an older selection must never overwrite newly installed release notes.
 * @type {WeakMap<HTMLElement, AbortController>}
 */
const NOTE_REQUESTS = new WeakMap();

/** Synchronize the selected release field. @param {HTMLElement} viewer Owned viewer. @param {string} version Selected release. @return {void} Updates the submitted value. */
function syncSelection(viewer, version) {
    const field = viewer.querySelector('[data-patch-notes-input]');
    if (field) field.value = version;
}

/** Read a selected release without navigation. @param {HTMLElement} viewer Owned viewer. @param {string} version Requested release. @return {Promise<void>} Settles selection or inline error. */
async function loadVersion(viewer, version) {
    const target = viewer.querySelector('[data-patch-notes-fragment]');
    if (!viewer.dataset.fragmentUrl || !target || !version) return;
    NOTE_REQUESTS.get(viewer)?.abort();
    const controller = new AbortController();
    NOTE_REQUESTS.set(viewer, controller);
    viewer.open = true;
    target.setAttribute('aria-busy', 'true');
    const url = new URL(viewer.dataset.fragmentUrl, location.href);
    url.searchParams.set('patch_version', version);
    try {
        const response = await fetch(url, {
            signal: controller.signal,
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        const payload = await response.json();
        if (!response.ok || !payload?.ok || typeof payload.html !== 'string') throw new Error('Could not load release notes.');
        if (!viewer.isConnected || NOTE_REQUESTS.get(viewer) !== controller) return;
        target.innerHTML = payload.html;
        syncSelection(viewer, String(payload.version || version));
    } catch (error) {
        if (error.name !== 'AbortError' && viewer.isConnected && NOTE_REQUESTS.get(viewer) === controller) {
            const notice = document.createElement('p');
            notice.className = 'ui-feedback ui-feedback--notice';
            notice.dataset.uiState = 'error';
            notice.textContent = viewer.dataset.errorText || 'Could not load release notes. Please try again.';
            target.replaceChildren(notice);
        }
    } finally {
        if (NOTE_REQUESTS.get(viewer) === controller) {
            NOTE_REQUESTS.delete(viewer);
            target.removeAttribute('aria-busy');
        }
    }
}

/** Replace picker, badges and notes after activation. @param {HTMLElement} page Updates workspace. @param {{notes_html?:string,notes_count?:number}} payload Passive presentation response. @return {void} Cancels old selections and installs server-rendered notes. */
export function refreshUpdateNotes(page, payload) {
    const container = page?.querySelector('[data-update-patch-notes]');
    if (!container || typeof payload.notes_html !== 'string') return;
    const oldViewer = container.querySelector('[data-patch-notes-viewer]');
    if (oldViewer) {
        NOTE_REQUESTS.get(oldViewer)?.abort();
        NOTE_REQUESTS.delete(oldViewer);
    }
    container.innerHTML = payload.notes_html;
    const diagnostics = page.querySelector('[data-update-api-status]');
    if (diagnostics && typeof payload.api_html === 'string') {
        const open = diagnostics.querySelector('details')?.open;
        diagnostics.innerHTML = payload.api_html;
        const details = diagnostics.querySelector('details');
        if (details) details.open = Boolean(open);
    }
    const badge = page.querySelector('[aria-controls="admin-update-tab-notes"] .admin-tab-badge');
    if (badge && Number.isInteger(payload.notes_count)) badge.textContent = String(payload.notes_count);
}

/** Install delegated handlers once, including dynamically replaced pickers. @return {void} Preserves drawer and browser URL. */
export function setupAdminUpdateNotes() {
    if (document.documentElement.dataset.adminUpdateNotesReady === '1') return;
    document.documentElement.dataset.adminUpdateNotesReady = '1';
    document.addEventListener('click', /**
     * Handle shortcuts to installed or pending releases.
     * @param {MouseEvent} event User interaction.
     * @return {void} Reads a release in place when enhancement is available.
     */ event => {
        const control = event.target instanceof Element ? event.target.closest('[data-patch-version]') : null;
        const viewer = control?.closest('[data-patch-notes-viewer]');
        if (!viewer?.dataset.fragmentUrl || event.defaultPrevented || event.ctrlKey
            || event.metaKey || event.shiftKey || event.altKey || !control.dataset.patchVersion) return;
        event.preventDefault();
        void loadVersion(viewer, control.dataset.patchVersion);
    });
    document.addEventListener('submit', /**
     * Handle the no-JavaScript compatible notes form.
     * @param {SubmitEvent} event Form intent.
     * @return {void} Reads the chosen section in place.
     */ event => {
        if (!event.target.matches?.('[data-patch-notes-form]')) return;
        const viewer = event.target.closest('[data-patch-notes-viewer]');
        const version = viewer?.querySelector('[data-patch-notes-input]')?.value;
        if (!viewer?.dataset.fragmentUrl || !version) return;
        event.preventDefault();
        void loadVersion(viewer, version);
    });
    document.addEventListener('change', /**
     * Handle the native accessible selector.
     * @param {Event} event Selection change.
     * @return {void} Reads a release.
     */ event => {
        const viewer = event.target.matches?.('[data-patch-notes-select]')
            ? event.target.closest('[data-patch-notes-viewer]')
            : null;
        if (viewer) void loadVersion(viewer, event.target.value);
    });
}
