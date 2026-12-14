/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-gallery-list.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Provides gallery filtering, tree collapsing, and gallery reordering behaviors.
 *
 * Responsibilities:
 *   - Attach behavior to existing server-rendered markup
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

import { i18n, setGalleryRowHiddenReason } from './admin-core.js?v=20261214-stage5b-qualification-r3';
import { createTableDragGhost, createTableDragPlaceholder, moveTableDragGhostY } from './admin-table-drag-ghost.js?v=20260519-drag-ghost-v1-20261203-r1';
import { dispatchPublicPhotoMove, highlightPublicPhotoDropTarget, publicPhotoDropTargetAtPoint, publicPhotoDropTargetGalleryId, publicPhotoImageIdsFromItems, setPublicPhotoDropTargetsActive } from './public-photo-drop-actions.js?v=20260519-public-photo-drop-v1-20261203-r1';

/** @type {{filter:HTMLSelectElement, summaryListener:()=>void}|null} Current replaceable Admin filter listener owner. */
let adminGalleryFilterBinding = null;
/** @type {{table:Element, visibilityListener:()=>void}|null} Current replaceable Admin tree listener owner. */
let adminGalleryTreeBinding = null;
/** @type {WeakSet<Element>} Tables whose local reorder handlers have already been installed. */
const adminGalleryReorderBindings = new WeakSet();

/**
 * Permit one edit only for search words of at least four characters.
 * Type: number. Units: Unicode characters. Scope: one search word.
 * Consumers: galleryNameMatch. Rationale: short words otherwise match too broadly.
 */
const GALLERY_FUZZY_MIN_LENGTH = 4;
/**
 * Limit approximate matching to one edit per search word.
 * Type: number. Units: edits. Scope: one query word and candidate prefix.
 * Consumers: galleryOneEdit. Rationale: prevent broad unrelated results.
 */
const GALLERY_FUZZY_MAX_EDITS = 1;

/** Normalize gallery names for case and accent insensitive matching.
 * @param {string} text User query or prepared gallery title.
 * @returns {string} Lowercase text without combining accent marks.
 */
function normalizeGallerySearch(text) {
    return text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase().trim();
}

/** Check whether two words differ by at most one edit or adjacent transposition.
 * @param {string} left First normalized word.
 * @param {string} right Second normalized word or prefix.
 * @returns {boolean} Whether one insertion, deletion, substitution or swap suffices.
 */
function galleryOneEdit(left, right) {
    const a = Array.from(left), b = Array.from(right);
    if (Math.abs(a.length - b.length) > GALLERY_FUZZY_MAX_EDITS) return false;
    let i = 0, j = 0, edits = 0;
    while (i < a.length && j < b.length) {
        if (a[i] === b[j]) { i++; j++; continue; }
        edits++;
        if (edits > GALLERY_FUZZY_MAX_EDITS) return false;
        if (a.length === b.length && a[i] === b[j + 1]
            && a[i + 1] === b[j]) { i += 2; j += 2; }
        else if (a.length > b.length) i++;
        else if (a.length < b.length) j++;
        else { i++; j++; }
    }
    return edits + (i < a.length || j < b.length ? 1 : 0)
        <= GALLERY_FUZZY_MAX_EDITS;
}

/** Classify a title as direct, approximate or unmatched for a query.
 * @param {string} title Normalized gallery title.
 * @param {string} query Normalized user input.
 * @returns {string} Empty string, 'direct' or 'approximate'.
 */
function galleryNameMatch(title, query) {
    if (!query || title.includes(query)) return 'direct';
    const words = title.split(/\s+/u);
    const terms = query.split(/\s+/u);
    let approximate = false;
    for (const term of terms) {
        if (words.some(word => word.includes(term))) continue;
        if (Array.from(term).length < GALLERY_FUZZY_MIN_LENGTH) return '';
        const matched = words.some(word => {
            const chars = Array.from(word);
            const length = Array.from(term).length;
            return [length - 1, length, length + 1].some(size =>
                size > 0 && galleryOneEdit(term, chars.slice(0, size).join('')));
        });
        if (!matched) return '';
        approximate = true;
    }
    return approximate ? 'approximate' : 'direct';
}

/** Enhance the native action select using the shared media disclosure owner.
 * @param {HTMLFormElement|null} form Gallery bulk form containing both controls.
 * @returns {void} Synchronizes the chosen option and retains native fallback.
 */
function setupGalleryActionPanel(form) {
    const select = form?.querySelector('select[name="action"]');
    const fallback = form?.querySelector('[data-gallery-action-fallback]');
    const widget = form?.querySelector('[data-gallery-action-widget]');
    const current = widget?.querySelector('[data-gallery-action-current]');
    if (!(select instanceof HTMLSelectElement) || !fallback || !widget || !current) return;
    const sync = () => {
        current.textContent = select.selectedOptions[0]?.textContent || '';
        widget.querySelectorAll('[data-gallery-action-value]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.galleryActionValue === select.value));
        });
    };
    widget.querySelectorAll('[data-gallery-action-value]').forEach(button => {
        button.setAttribute('data-media-close', '');
        button.addEventListener('click', () => {
            select.value = button.dataset.galleryActionValue;
            select.dispatchEvent(new Event('change', {bubbles: true}));
        });
    });
    select.addEventListener('change', sync);
    sync();
    fallback.hidden = true;
    widget.hidden = false;
}

// Function `setupAdminGalleryFilters` executes this focused behavior.
/**
 * Handle setup admin gallery filters.
 *
 * Used by browser-side gallery behavior.
 * @return {void} Binds the current filter once and retires the previous document summary listener.
 */
export function setupAdminGalleryFilters() {
    // Variable `filter` stores this steps working value.
    const filter = document.querySelector('[data-gallery-visibility-filter]');
    if (!(filter instanceof HTMLSelectElement)) {
        return;
    }
    if (adminGalleryFilterBinding?.filter === filter) {
        return;
    }
    if (adminGalleryFilterBinding) {
        document.removeEventListener('galleryRowsChanged', adminGalleryFilterBinding.summaryListener);
    }
    const form = filter.closest('form');
    const rows = Array.from(document.querySelectorAll('[data-gallery-row]'));
    const summary = document.querySelector('[data-gallery-filter-summary]');
    const search = form?.querySelector('[data-gallery-name-filter]');
    const selectAll = form?.querySelector('[data-select-all="gallery_ids[]"]');
    const byId = new Map(rows.map(row => [row.dataset.galleryId, row]));
    setupGalleryActionPanel(form);
    if (search instanceof HTMLInputElement) search.closest('label').hidden = false;

    /** Apply name and visibility filters without changing saved tree expansion.
     * @returns {void} Updates result, context, checkbox and summary states.
     */
    function applyFilter() {
        const query = normalizeGallerySearch(search?.value || '');
        const visibility = filter.value || 'all';
        const matches = new Map();
        const ancestors = new Set();
        for (const row of rows) {
            const result = galleryNameMatch(normalizeGallerySearch(row.dataset.galleryTitle || ''), query);
            if (result && (visibility === 'all' || row.dataset.galleryVisibility === visibility)) {
                matches.set(row, result);
                if (query) {
                    let parent = byId.get(row.dataset.parentId);
                    while (parent && !ancestors.has(parent)) {
                        ancestors.add(parent);
                        parent = byId.get(parent.dataset.parentId);
                    }
                }
            }
        }
        let displayed = 0;
        let total = 0;
        for (const row of rows) {
            const result = matches.get(row);
            const context = Boolean(query && !result && ancestors.has(row));
            let parent = byId.get(row.dataset.parentId);
            let collapsed = false;
            while (!query && parent) {
                if (parent.classList.contains('is-collapsed')) { collapsed = true; break; }
                parent = byId.get(parent.dataset.parentId);
            }
            setGalleryRowHiddenReason(row, 'tree', collapsed);
            setGalleryRowHiddenReason(row, 'filter', !result && !context);
            row.classList.toggle('is-gallery-search-context', context);
            const checkbox = row.querySelector('input[name="gallery_ids[]"]');
            if (checkbox instanceof HTMLInputElement) {
                // Never submit a stale hidden selection or an ancestor shown only for context.
                checkbox.disabled = context;
                if (row.hidden || context) checkbox.checked = false;
            }
            row.querySelector('[data-gallery-search-match]')?.remove();
            if (query && (context || result === 'approximate')) {
                const badge = document.createElement('span');
                badge.dataset.gallerySearchMatch = '';
                badge.className = 'admin-gallery-search-match';
                badge.textContent = context
                    ? i18n('admin.gallery_list.search_context', 'Parent gallery')
                    : i18n('admin.gallery_list.search_approximate', 'Similar match');
                row.querySelector('.admin-gallery-summary-text')?.append(badge);
            }
            if (result && !collapsed) total++;
            if (result && !row.hidden) displayed++;
        }
        if (selectAll instanceof HTMLInputElement) selectAll.checked = false;
        if (summary) summary.textContent = query
            ? i18n('admin.gallery_list.search_results', '{count} matching galleries', {count: matches.size})
            : i18n('admin.gallery_list.displayed_summary', '{displayed} / {total} galleries displayed', {displayed, total});
    }

    document.addEventListener('galleryRowsChanged', applyFilter);
    adminGalleryFilterBinding = {filter, summaryListener: applyFilter};
    filter.addEventListener('change', applyFilter);
    search?.addEventListener('input', applyFilter);
    search?.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });
    applyFilter();
}

// Function `setupAdminGalleryTree` executes this focused behavior.
/**
 * Handle setup admin gallery tree.
 *
 * Used by browser-side gallery behavior.
 *
 * @return {void} Binds one current table and retires its predecessor's global tree listener.
 */
export function setupAdminGalleryTree() {
    // Variable `table` stores this steps working value.
    const table = document.querySelector('[data-admin-gallery-order-table]');
    if (!table) {
        return;
    }
    if (adminGalleryTreeBinding?.table === table) {
        return;
    }
    if (adminGalleryTreeBinding) {
        document.removeEventListener('adminGalleryTreeMutated', adminGalleryTreeBinding.visibilityListener);
    }
    // Variable `csrf` stores this steps working value.
    const csrf = document.querySelector('input[name="csrf_token"]')?.value || '';
    // Variable `saveUrl` stores this steps working value.
    const saveUrl = new URL(window.location.href);
    saveUrl.search = '?page=admin_save_gallery_collapse';

    // Function `currentRows` executes this focused behavior.
    /**
     * Return the gallery rows in their current table order.
     *
     * Used by browser-side gallery behavior.
     *
     * @return {HTMLTableRowElement[]} Gallery rows in current DOM order.
     */
    function currentRows() {
        return Array.from(table.querySelectorAll('[data-gallery-row]'));
    }

    // Function `rowById` executes this focused behavior.
    /**
     * Find the gallery row whose stored id matches the supplied id.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {number} galleryId Gallery identifier.
     * @return {HTMLTableRowElement|null} Matching row, or null when the id is absent.
     */
    function rowById(galleryId) {
        return currentRows().find((candidate) => candidate.dataset.galleryId === String(galleryId)) || null;
    }

    // Function `collapsedIds` executes this focused behavior.
    /**
     * Return the ids of rows that are currently collapsed.
     *
     * Used by browser-side gallery behavior.
     *
     * @return {string[]} Gallery ids whose rows are currently collapsed.
     */
    function collapsedIds() {
        return currentRows().filter((row) => row.classList.contains('is-collapsed')).map((row) => row.dataset.galleryId);
    }

    // Function `save` executes this focused behavior.
    /**
     * Post the current collapsed gallery ids to the admin endpoint.
     * @returns {void} Starts the collapse-state request without waiting for its response.
     */
    function save() {
        // Variable `body` stores this steps working value.
        const body = new FormData();
        body.set('csrf_token', csrf);
        body.set('collapsed_ids', JSON.stringify(collapsedIds()));
        fetch(saveUrl.toString(), {method: 'POST', body, headers: {'Accept': 'application/json'}});
    }

        /**
     * Ensures the row has the correct expand/collapse control for its current children.
     *
     * Reordering can turn a leaf gallery into a parent or remove the last child
     * from a previous parent without a page reload. The visible control must be
     * rebuilt from current parent_id values before tree visibility is recalculated.
     *
     * @param {HTMLTableRowElement} row Gallery row to refresh.
     * @param {boolean} hasChildren Whether this row currently owns child rows.
     * @return {void} Synchronizes a keyboard-accessible named chevron or an inert leaf spacer.
     */
    function syncRowToggle(row, hasChildren) {
        const title = row.querySelector('.tree-title');
        if (!title) {
            return;
        }
        const galleryId = row.dataset.galleryId || '';
        const existingToggle = title.querySelector('[data-gallery-toggle]');
        const existingSpacer = title.querySelector('.tree-spacer');
        if (hasChildren) {
            if (existingToggle) {
                syncTogglePresentation(existingToggle, row);
                return;
            }
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'tree-toggle ui-button ui-button--quiet ui-button--icon';
            toggle.dataset.galleryToggle = galleryId;
            syncTogglePresentation(toggle, row);
            existingSpacer?.remove();
            title.insertBefore(toggle, title.firstChild);
            return;
        }
        row.classList.remove('is-collapsed');
        existingToggle?.remove();
        if (!existingSpacer) {
            const spacer = document.createElement('span');
            spacer.className = 'tree-spacer';
            spacer.setAttribute('aria-hidden', 'true');
            title.insertBefore(spacer, title.firstChild);
        }
    }

    /**
     * Present a thin CSS chevron while retaining named expand/collapse semantics.
     * @param {HTMLButtonElement} toggle Existing or dynamically created tree control.
     * @param {HTMLTableRowElement} row Gallery row whose expansion state is authoritative.
     * @return {void} Updates expansion, tooltip, accessible name and hidden text together.
     */
    function syncTogglePresentation(toggle, row) {
        const collapsed = row.classList.contains('is-collapsed');
        const gallery = row.dataset.galleryTitle || row.querySelector('.admin-gallery-title-link')?.textContent?.trim() || i18n('admin.gallery_list.gallery_fallback', 'Gallery');
        const label = collapsed
            ? i18n('admin.gallery_list.expand_named', 'Expand {gallery}', {gallery})
            : i18n('admin.gallery_list.collapse_named', 'Collapse {gallery}', {gallery});
        const text = document.createElement('span');
        text.className = 'admin-visually-hidden';
        text.setAttribute('aria-hidden', 'true');
        text.textContent = collapsed ? '+' : '-';
        toggle.replaceChildren(text);
        toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        toggle.setAttribute('aria-label', label);
        toggle.title = label;
    }

        /**
     * Rebuilds child-aware toggle controls from current parent_id metadata.
     * @returns {void} Updates each row control from current child relationships.
     */
    function syncTreeControls() {
        const childCounts = new Map();
        currentRows().forEach((row) => {
            const parentId = row.dataset.parentId || '0';
            if (parentId === '0') {
                return;
            }
            childCounts.set(parentId, (childCounts.get(parentId) || 0) + 1);
        });
        currentRows().forEach((row) => {
            syncRowToggle(row, (childCounts.get(row.dataset.galleryId || '') || 0) > 0);
        });
    }

    // Function `refreshVisibility` executes this focused behavior.
    /**
     * Refresh visibility.
     *
     * Used by browser-side gallery behavior.
     * @returns {void} Reconciles collapse state and informs gallery filter owners.
     */
    function refreshVisibility() {
        syncTreeControls();
        // Variable `rows` stores this steps working value.
        const rows = currentRows();
        // Variable `collapsed` stores this steps working value.
        const searching = Boolean(document.querySelector('[data-gallery-name-filter]')?.value.trim());
        const collapsed = new Set(searching ? [] : collapsedIds().map(String));
        rows.forEach((row) => {
            // Variable `parentId` stores this steps working value.
            let parentId = row.dataset.parentId || '0';
            // Variable `hidden` stores this steps working value.
            let hidden = false;
            while (parentId !== '0') {
                if (collapsed.has(parentId)) {
                    hidden = true;
                    break;
                }
                // Variable `parent` stores this steps working value.
                const parent = rowById(parentId);
                parentId = parent ? (parent.dataset.parentId || '0') : '0';
            }
            setGalleryRowHiddenReason(row, 'tree', hidden);
            if (hidden) {
                row.querySelectorAll('input[type="checkbox"][name="gallery_ids[]"]').forEach((checkbox) => {
                    checkbox.checked = false;
                });
            }
        });
        // The master checkbox is a one-shot command for the current view,
        // so any tree visibility change clears it rather than leaving a
        // stale checked state after hidden rows have been unchecked.
        const selectAll = document.querySelector('[data-gallery-bulk-form] [data-select-all="gallery_ids[]"]');
        if (selectAll instanceof HTMLInputElement) {
            selectAll.checked = false;
        }
        document.dispatchEvent(new Event('galleryRowsChanged'));
    }

    /**
     * Animate only rows made visible by an explicit tree expansion.
     * @param {Set<HTMLElement>} previouslyHidden Rows hidden before the command.
     * @return {void} Restarts the Theme-timed reveal on newly visible rows.
     */
    function revealNewRows(previouslyHidden) {
        const revealed = currentRows().filter(row => previouslyHidden.has(row) && !row.hidden);
        revealed.forEach(row => row.classList.remove('is-tree-revealing'));
        if (revealed.length) void table.offsetWidth;
        revealed.forEach(row => row.classList.add('is-tree-revealing'));
    }

    table.addEventListener('click', /**
     * Toggle one gallery subtree and synchronize its named disclosure control.
     * @param {MouseEvent} event Delegated click from the gallery table.
     * @return {void} Updates visibility and persists the existing collapse preference.
     */ (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-gallery-toggle]') : null;
        if (!button) {
            return;
        }
        // Variable `row` stores this steps working value.
        const row = button.closest('[data-gallery-row]');
        if (!row) {
            return;
        }
        // Variable `collapsed` stores this steps working value.
        const collapsed = !row.classList.contains('is-collapsed');
        const previouslyHidden = new Set(currentRows().filter(candidate => candidate.hidden));
        row.classList.toggle('is-collapsed', collapsed);
        syncTogglePresentation(button, row);
        refreshVisibility();
        if (!collapsed) revealNewRows(previouslyHidden);
        save();
    });

    table.addEventListener('animationend', event => {
        if (event.animationName === 'admin-gallery-tree-reveal'
            && event.target instanceof HTMLElement) {
            event.target.classList.remove('is-tree-revealing');
        }
    });

    document.querySelectorAll('[data-gallery-tree-action]').forEach(/**
     * Bind the existing collapse-all or expand-all command.
     * @param {HTMLButtonElement} button Native tree command control.
     * @return {void} Attaches its click handler once during tree setup.
     */ (button) => {
        button.addEventListener('click', /**
         * Apply a shared expansion state to all current parent rows.
         * @return {void} Refreshes controls, visibility and the existing collapse preference.
         */ () => {
            // Variable `collapse` stores this steps working value.
            const collapse = button.dataset.galleryTreeAction === 'collapse-all';
            const previouslyHidden = new Set(currentRows().filter(row => row.hidden));
            syncTreeControls();
            currentRows().forEach(/**
             * Synchronize one current parent's state and accessible chevron.
             * @param {HTMLTableRowElement} row Gallery row in the current tree.
             * @return {void} Updates only rows that have a disclosure control.
             */ (row) => {
                // Variable `toggle` stores this steps working value.
                const toggle = row.querySelector('[data-gallery-toggle]');
                if (!toggle) {
                    return;
                }
                row.classList.toggle('is-collapsed', collapse);
                syncTogglePresentation(toggle, row);
            });
            refreshVisibility();
            if (!collapse) revealNewRows(previouslyHidden);
            save();
        });
    });

    document.addEventListener('adminGalleryTreeMutated', refreshVisibility);
    adminGalleryTreeBinding = {table, visibilityListener: refreshVisibility};
    refreshVisibility();
}

/**
 * Enables pointer-based nested ordering for the Admin gallery table.
 *
 * The gallery table is a flattened tree. During a drag, this controller moves
 * the selected gallery together with all of its descendants, then uses pointer X
 * movement to calculate the new depth. The server receives the full flattened
 * order and derives each parent_id from that order before updating sort_order
 * and moving folders on disk when the parent changes.
 *
 * @return {void} Result value for the caller.
 */
export function setupAdminGalleryReordering() {
    // table stores the reorder-enabled gallery table on the Admin dashboard.
    const table = document.querySelector('[data-admin-gallery-order-table]');
    // toolbar stores endpoint metadata and status UI for the gallery reorder feature.
    const toolbar = document.querySelector('[data-admin-gallery-order-toolbar]');
    // form stores the existing gallery bulk form, reused for CSRF and row scope.
    const form = document.querySelector('[data-admin-gallery-order-form]');
    if (!table || !toolbar || !form) {
        return;
    }

    // body stores the table body containing the flattened gallery tree rows.
    const body = table.querySelector('tbody');
    // status stores the live textual state displayed above the gallery table.
    const status = toolbar.querySelector('[data-admin-gallery-order-status]');
    // reorderUrl stores the server endpoint that persists order and nesting.
    const reorderUrl = toolbar.dataset.reorderUrl || '';
    // csrfInput stores the CSRF token generated by the PHP form helper.
    const csrfInput = form.querySelector('input[name="csrf_token"]');
    const visibilityFilter = form.querySelector('[data-gallery-visibility-filter]');
    const nameFilter = form.querySelector('[data-gallery-name-filter]');
    if (!body || !reorderUrl || !csrfInput) {
        return;
    }
    if (adminGalleryReorderBindings.has(table)) {
        return;
    }
    adminGalleryReorderBindings.add(table);

    // indentWidth stores the horizontal distance that represents one tree level.
    const indentWidth = 28;
    // draggedRows stores the moved root row and all descendant rows.
    let draggedRows = [];
    // draggedHandle stores the gallery-column area that started the drag, so its visual state can be restored.
    let draggedHandle = null;
    // placeholderRow stores the temporary row marking the insertion point.
    let placeholderRow = null;
    // ghostTable stores the fixed-position visual copy that follows the pointer.
    let ghostTable = null;
    // originalSignature stores order and parent values before dragging begins.
    let originalSignature = '';
    // originalDepth stores the depth of the dragged root row before dragging begins.
    let originalDepth = 0;
    // pointerOffsetY stores the pointer distance from the top of the row at drag start.
    let pointerOffsetY = 0;
    // startClientX stores the horizontal pointer coordinate at drag start.
    let startClientX = 0;
    // proposedDepth stores the candidate depth shown by the placeholder.
    let proposedDepth = 0;
    // activePointerId stores the pointer that owns the current drag session.
    let activePointerId = null;
    // activeMouseFallback stores whether classic mouse events are currently driving movement.
    let activeMouseFallback = false;
    // pendingDrag stores a possible drag that has not crossed the movement threshold yet.
    let pendingDrag = null;
    // suppressClickUntil stores a short timestamp window used to stop link clicks after dragging a title area.
    let suppressClickUntil = 0;
    // saveController stores the in-flight request controller so a newer drop can supersede an older save.
    let saveController = null;
    // acknowledgedOrderSignature defers a verified save notification until the matching tree is idle.
    let acknowledgedOrderSignature = null;

    /**
     * Require the complete visible status scope before changing gallery hierarchy.
     * @return {boolean} Whether filtering permits gallery movement.
     */
    function galleryReorderingAllowed() {
        return (!visibilityFilter || visibilityFilter.value === 'all')
            && !nameFilter?.value.trim();
    }

    /**
     * Explain filtered ordering while preserving an in-flight save status.
     * @return {void} Updates only the idle or filter-blocked status.
     */
    function updateReorderingFilterStatus() {
        if (saveController || draggedRows.length > 0) {
            return;
        }
        if (!galleryReorderingAllowed()) {
            setStatus(i18n('admin.gallery_list.filter_blocks_ordering', 'Clear the search and choose All statuses to reorder or nest galleries.'), 'filtered');
        } else {
            setStatus(i18n('admin.gallery_list.ready', 'Gallery ordering ready.'), 'idle');
        }
    }

        /**
     * Updates the small status label above the gallery order table.
     *
     * @param {string} message Human-readable state shown to the admin.
     * @param {string} state Visual state name used by CSS.
     * @returns {void} Updates the status text and its CSS state when present.
     */
    function setStatus(message, state) {
        if (!status) {
            return;
        }
        status.textContent = message;
        status.dataset.state = state;
        status.dataset.uiState = state === 'dragging' ? 'working'
            : state === 'filtered' || state === 'idle' ? 'info' : state;
    }

        /**
     * Converts accidental HTML output from a JSON endpoint into readable admin text.
     *
     * Shared hosting can print PHP warnings as HTML before JSON when display_errors
     * is enabled. The server now buffers that output, but this fallback keeps older
     * cached PHP files from showing raw parser errors to the admin.
     *
     * @param {string} responseText Raw response returned by the reorder endpoint.
     * @return {string} Friendly status message for the toolbar.
     */
    function cleanAdminJsonParseMessage(responseText) {
        const plainText = String(responseText || '')
            .replace(/<br\s*\/?>(\s*)/gi, '\n')
            .replace(/<[^>]+>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
        if (plainText) {
            return i18n('admin.gallery_list.saved_with_diagnostic', 'Gallery order was saved, but the server returned a diagnostic message instead of clean JSON: {message}', {message: plainText.slice(0, 240)});
        }
        return i18n('admin.gallery_list.saved_empty_response', 'Gallery order was saved, but the server returned an empty response. Refresh the page to verify the current order.');
    }

        /**
     * Returns all real gallery rows in current DOM order.
     *
     * @return {HTMLTableRowElement[]} Gallery rows in flattened tree order.
     */
    function galleryRows() {
        return Array.from(body.querySelectorAll('[data-gallery-row]'));
    }

        /**
     * Reads the integer depth value from one gallery row.
     *
     * @param {Element|null} row Gallery row to inspect.
     * @return {number} Non-negative row depth.
     */
    function rowDepth(row) {
        return Math.max(0, Number(row?.dataset.depth || 0));
    }

        /**
     * Returns a compact signature used to detect whether anything changed.
     *
     * @return {string} Ordered id and parent-id signature.
     */
    function currentGallerySignature() {
        return galleryRows().map((row) => `${row.dataset.galleryId || ''}:${row.dataset.parentId || '0'}`).join('|');
    }

        /**
     * Collects the dragged root row and every following descendant row.
     *
     * @param {HTMLTableRowElement} rootRow Gallery row whose subtree should move.
     * @return {HTMLTableRowElement[]} Root row followed by its descendants.
     */
    function collectMovedRows(rootRow) {
        const rows = galleryRows();
        const startIndex = rows.indexOf(rootRow);
        const rootDepth = rowDepth(rootRow);
        const moved = [];
        if (startIndex < 0) {
            return moved;
        }
        for (let index = startIndex; index < rows.length; index++) {
            const row = rows[index];
            if (index !== startIndex && rowDepth(row) <= rootDepth) {
                break;
            }
            moved.push(row);
        }
        return moved;
    }

        /**
     * Creates a placeholder row matching the moved subtree height.
     *
     * @param {HTMLTableRowElement[]} rows Rows being moved.
     * @return {HTMLTableRowElement} Placeholder inserted into the table body.
     */
    function createGalleryPlaceholder(rows) {
        const placeholder = createTableDragPlaceholder(rows, {
            className: 'admin-image-order-placeholder admin-gallery-order-placeholder',
            minHeight: 32,
        });
        if (placeholder) {
            placeholder.dataset.depth = String(originalDepth);
        }
        return placeholder;
    }

        /**
     * Creates the fixed visual copy used while a gallery subtree is moving.
     *
     * @param {HTMLTableRowElement[]} rows Real rows being moved.
     * @return {HTMLTableElement|null} Ghost table appended to the document body.
     */
    function createGalleryGhost(rows) {
        return createTableDragGhost(rows, {
            className: 'admin-image-order-ghost admin-gallery-order-ghost',
            removeAttributes: ['data-gallery-row'],
        });
    }

        /**
     * Moves the fixed ghost table to follow the current pointer position.
     *
     * @param {number} clientY Current viewport Y coordinate.
     * @returns {void} Moves the fixed drag preview to the supplied pointer position.
     */
    function moveGhost(clientY) {
        moveTableDragGhostY(ghostTable, clientY, pointerOffsetY);
    }

        /**
     * Returns rows available as insertion targets while a subtree is moving.
     *
     * @return {HTMLTableRowElement[]} Rows not currently hidden as part of the moved subtree.
     */
    function availableRows() {
        return galleryRows().filter(/** Keep only visible insertion targets outside the dragged subtree. @param {HTMLTableRowElement} row Candidate gallery row. @return {boolean} Whether the row participates in target geometry. */ (row) => !row.hidden && !row.classList.contains('is-reorder-hidden'));
    }

        /**
     * Finds the row before which the placeholder should be inserted.
     *
     * @param {number} pointerY Current pointer Y coordinate.
     * @return {HTMLTableRowElement|null} Row before the placeholder, or null to append.
     */
    function rowBeforePointer(pointerY) {
        return availableRows().reduce((closest, row) => {
            const box = row.getBoundingClientRect();
            const offset = pointerY - box.top - (box.height / 2);
            if (offset < 0 && offset > closest.offset) {
                return {offset, row};
            }
            return closest;
        }, {offset: Number.NEGATIVE_INFINITY, row: null}).row;
    }

        /**
     * Returns the row that would visually precede the placeholder.
     *
     * @return {HTMLTableRowElement|null} Previous real gallery row, or null at table start.
     */
    function rowBeforePlaceholder() {
        let previous = placeholderRow?.previousElementSibling || null;
        while (previous && (previous.hidden || !previous.matches('[data-gallery-row]:not(.is-reorder-hidden)'))) {
            previous = previous.previousElementSibling;
        }
        return previous;
    }

        /**
     * Calculates a legal tree depth from pointer X and the surrounding rows.
     *
     * @param {number} clientX Current pointer X coordinate.
     * @return {number} Candidate depth for the moved root gallery.
     */
    function depthFromPointer(clientX) {
        const previousRow = rowBeforePlaceholder();
        const maxDepth = previousRow ? rowDepth(previousRow) + 1 : 0;
        const rawDepth = originalDepth + Math.round((clientX - startClientX) / indentWidth);
        return Math.max(0, Math.min(maxDepth, rawDepth));
    }

        /**
     * Updates placeholder indentation and status text for the current target depth.
     *
     * @param {number} depth Candidate depth for the moved gallery.
     * @return {void} Updates localized direction feedback without changing tree persistence.
     */
    function applyPlaceholderDepth(depth) {
        proposedDepth = depth;
        const direction = depth > originalDepth ? 'right' : (depth < originalDepth ? 'left' : 'level');
        const levelDelta = Math.abs(depth - originalDepth);
        const message = direction === 'right'
            ? i18n('admin.gallery_list.drag_nest', '→ Nest deeper ({count} level(s)).', {count: levelDelta})
            : (direction === 'left'
                ? i18n('admin.gallery_list.drag_unnest', '← Move out ({count} level(s)).', {count: levelDelta})
                : i18n('admin.gallery_list.drag_same_level', '↓ Same level.'));
        if (placeholderRow) {
            const placeholderCell = placeholderRow.firstElementChild;
            placeholderRow.dataset.depth = String(depth);
            placeholderRow.dataset.dragDirection = direction;
            if (placeholderCell) {
                placeholderCell.dataset.dragHint = message;
            }
            placeholderRow.style.setProperty('--gallery-drag-depth', String(depth));
        }
        if (ghostTable) {
            ghostTable.dataset.dragDirection = direction;
        }
        table.dataset.galleryDragDirection = direction;
        document.body.dataset.galleryDragDirection = direction;
        setStatus(message, 'dragging');
    }

        /**
     * Moves the placeholder to the insertion point under the pointer.
     *
     * @param {number} clientY Current viewport Y coordinate.
     * @param {number} clientX Current viewport X coordinate.
     * @returns {void} Places the drop placeholder at the candidate insertion position.
     */
    function movePlaceholder(clientY, clientX) {
        if (!placeholderRow) {
            return;
        }
        const beforeRow = rowBeforePointer(clientY);
        if (beforeRow === null) {
            body.appendChild(placeholderRow);
        } else if (beforeRow !== placeholderRow.nextElementSibling) {
            body.insertBefore(placeholderRow, beforeRow);
        }
        applyPlaceholderDepth(depthFromPointer(clientX));
    }

        /**
     * Applies a new depth to the moved rows while preserving descendant offsets.
     *
     * @param {number} newRootDepth New depth for the dragged root gallery.
     * @returns {void} Applies the proposed depth to the moved root and its descendants.
     */
    function applyMovedDepths(newRootDepth) {
        const shift = newRootDepth - originalDepth;
        draggedRows.forEach((row) => {
            const nextDepth = Math.max(0, rowDepth(row) + shift);
            setGalleryRowDepth(row, nextDepth);
        });
    }

        /**
     * Updates depth-related row metadata and title indentation classes.
     *
     * @param {HTMLTableRowElement} row Row to update.
     * @param {number} depth New visible tree depth.
     * @returns {void} Writes row depth metadata and matching indentation.
     */
    function setGalleryRowDepth(row, depth) {
        const title = row.querySelector('.tree-title');
        row.dataset.depth = String(depth);
        row.style.setProperty('--gallery-depth', String(Math.min(depth, 8)));
        row.classList.toggle('is-subgallery', depth > 0);
        if (!title) {
            return;
        }
        Array.from(title.classList).forEach((className) => {
            if (className.startsWith('tree-depth-')) {
                title.classList.remove(className);
            }
        });
        title.classList.add(`tree-depth-${Math.min(depth, 8)}`);
        title.querySelector('.tree-branch')?.remove();
        if (depth > 0 && !title.querySelector('.tree-branch')) {
            const branch = document.createElement('span');
            branch.className = 'tree-branch';
            branch.setAttribute('aria-hidden', 'true');
            const link = title.querySelector('a');
            title.insertBefore(branch, link || null);
        }
    }

        /**
     * Derives parent ids for every visible row from the flattened depth values.
     *
     * @return {Array<{id: string, parent_id: string} >} Ordered rows with parent ids.
     */
    function serializeGalleryTree() {
        const stack = [];
        return galleryRows().map((row) => {
            const depth = rowDepth(row);
            stack.length = depth;
            const parent = depth > 0 ? stack[depth - 1] : '0';
            const id = row.dataset.galleryId || '';
            row.dataset.parentId = parent || '0';
            stack[depth] = id;
            return {id, parent_id: parent || '0'};
        }).filter((entry) => entry.id !== '');
    }

        /**
     * Returns the stable folder name segment for a gallery row.
     *
     * The Admin table can update visible paths immediately after a tree move
     * without waiting for the next page load. The folder segment is captured
     * once from the current path, then reused even after the displayed path is
     * recalculated under another parent.
     *
     * @param {HTMLTableRowElement} row Gallery row whose folder name is needed.
     * @return {string} Last folder path segment for this gallery.
     */
    function galleryFolderName(row) {
        if (row.dataset.galleryFolderName) {
            return row.dataset.galleryFolderName;
        }
        const pathText = row.querySelector('.admin-gallery-path')?.textContent?.trim() || '';
        const parts = pathText.split('/').filter((part) => part !== '');
        const folderName = parts.length > 0 ? parts[parts.length - 1] : (row.dataset.galleryTitle || row.dataset.galleryId || 'gallery');
        row.dataset.galleryFolderName = folderName;
        return folderName;
    }

        /**
     * Returns the base public gallery URL prefix from the current link.
     *
     * @param {HTMLTableRowElement} row Gallery row whose public link should be refreshed.
     * @return {string} Public URL prefix ending at `/gallery/`, or the current href prefix.
     */
    function galleryUrlPrefix(row) {
        if (row.dataset.galleryUrlPrefix) {
            return row.dataset.galleryUrlPrefix;
        }
        const link = row.querySelector('.admin-gallery-title-link');
        const href = link?.getAttribute('href') || '';
        const marker = '/gallery/';
        const markerIndex = href.indexOf(marker);
        const prefix = markerIndex >= 0 ? href.slice(0, markerIndex + marker.length) : '';
        row.dataset.galleryUrlPrefix = prefix;
        return prefix;
    }

        /**
     * Returns the gallery's canonical public URL segment from the current link.
     *
     * The admin tree must preserve the existing slug segment for the gallery
     * itself and only recompute the parent path when nesting changes.
     *
     * @param {HTMLTableRowElement} row Gallery row whose public segment is needed.
     * @return {string} Decoded canonical public URL segment.
     */
    function galleryUrlSegment(row) {
        if (row.dataset.galleryUrlSegment) {
            return row.dataset.galleryUrlSegment;
        }
        const link = row.querySelector('.admin-gallery-title-link');
        const href = link?.getAttribute('href') || '';
        const marker = '/gallery/';
        const markerIndex = href.indexOf(marker);
        if (markerIndex < 0) {
            row.dataset.galleryUrlSegment = galleryFolderName(row);
            return row.dataset.galleryUrlSegment;
        }
        const path = href.slice(markerIndex + marker.length).replace(/\/+$/, '');
        const parts = path.split('/').filter((part) => part !== '');
        const segment = parts.length > 0 ? decodeURIComponent(parts[parts.length - 1]) : galleryFolderName(row);
        row.dataset.galleryUrlSegment = segment;
        return segment;
    }

        /**
     * Rebuilds the gallery link from the current tree path.
     *
     * The admin table already knows the live nesting order, so this keeps the
     * public link aligned with the just-saved move without a full refresh.
     *
     * @param {HTMLTableRowElement} row Gallery row whose link should be refreshed.
     * @param {string} nextPath Newly computed gallery path.
     * @returns {void} Refreshes the row link and displayed path metadata.
     */
    function refreshGalleryLink(row, nextPath) {
        const link = row.querySelector('.admin-gallery-title-link');
        if (!link) {
            return;
        }
        const prefix = galleryUrlPrefix(row);
        if (!prefix) {
            return;
        }
        const path = nextPath.split('/').map((segment) => encodeURIComponent(segment)).join('/');
        const nextUrl = `${prefix}${path}/`;
        link.href = nextUrl;
        row.dataset.galleryUrl = nextUrl;
    }

        /**
     * Updates visible parent labels and folder paths after a client-side tree move.
     * @return {void} Synchronizes visible paths, parent labels, link targets, and path tooltips.
     */
    function refreshVisibleGalleryTreeMetadata() {
        const titlesById = new Map();
        const pathsById = new Map();
        const urlPathsById = new Map();
        galleryRows().forEach(/** Cache current gallery titles for localized parent metadata. @param {HTMLTableRowElement} row Gallery row in complete tree order. @return {void} Records the row title without changing its identity. */ (row) => {
            titlesById.set(row.dataset.galleryId || '', row.dataset.galleryTitle || row.querySelector('.admin-gallery-title-link')?.textContent?.trim() || i18n('admin.gallery_list.gallery_fallback', 'Gallery'));
        });
        galleryRows().forEach(/** Synchronize one row path and parent presentation from its serialized hierarchy. @param {HTMLTableRowElement} row Gallery row including collapsed descendants. @return {void} Refreshes visible and tooltip metadata with current link targets. */ (row) => {
            const id = row.dataset.galleryId || '';
            const parentId = row.dataset.parentId || '0';
            const folderName = galleryFolderName(row);
            const parentPath = parentId !== '0' ? (pathsById.get(parentId) || '') : '';
            const nextPath = parentPath !== '' ? `${parentPath}/${folderName}` : folderName;
            const segment = galleryUrlSegment(row);
            const parentUrlPath = parentId !== '0' ? (urlPathsById.get(parentId) || '') : '';
            const nextUrlPath = parentUrlPath !== '' ? `${parentUrlPath}/${segment}` : segment;
            const pathLabel = row.querySelector('.admin-gallery-path');
            let parentLabel = row.querySelector('.admin-gallery-parent');
            if (!parentLabel) {
                parentLabel = document.createElement('span');
                parentLabel.className = 'admin-gallery-parent';
                row.querySelector('.admin-gallery-summary-text')?.appendChild(parentLabel);
            }
            pathsById.set(id, nextPath);
            urlPathsById.set(id, nextUrlPath);
            if (pathLabel) {
                pathLabel.textContent = nextPath;
                pathLabel.title = nextPath + (parentId !== '0'
                    ? ' | ' + i18n('admin.gallery_list.parent_label', 'Parent: {gallery}', {gallery: titlesById.get(parentId) || i18n('admin.gallery_list.gallery_fallback', 'Gallery')})
                    : '');
            }
            refreshGalleryLink(row, nextUrlPath);
            if (parentLabel) {
                if (parentId !== '0') {
                    parentLabel.textContent = i18n('admin.gallery_list.parent_label', 'Parent: {gallery}', {gallery: titlesById.get(parentId) || i18n('admin.gallery_list.gallery_fallback', 'Gallery')});
                    parentLabel.hidden = false;
                } else {
                    parentLabel.textContent = '';
                    parentLabel.hidden = true;
                }
            }
        });
    }

    /**
     * Notify refresh consumers only when the last acknowledged tree remains current and idle.
     * @return {void} Emits one success event, or retains it while a pointer gesture is active.
     */
    function notifyAcknowledgedGalleryOrder() {
        if (acknowledgedOrderSignature === null || saveController || pendingDrag || draggedRows.length > 0) {
            return;
        }
        const signature = acknowledgedOrderSignature;
        acknowledgedOrderSignature = null;
        if (!table.isConnected || currentGallerySignature() !== signature) {
            return;
        }
        document.dispatchEvent(new CustomEvent('adminGalleryOrderSaved', {detail: {signature}}));
    }

    /**
     * Send the complete gallery order and acknowledge only the latest successfully validated request.
     * @return {Promise<void>} Updates save status and announces a matching idle tree after success.
     */
    async function saveGalleryTree() {
        if (saveController) {
            saveController.abort();
        }
        const bodyData = new FormData();
        bodyData.set('csrf_token', csrfInput.value);
        bodyData.set('gallery_tree', JSON.stringify(serializeGalleryTree()));
        bodyData.set('ajax', '1');
        const submittedSignature = currentGallerySignature();
        acknowledgedOrderSignature = null;

        const controller = new AbortController();
        saveController = controller;
        setStatus(i18n('admin.gallery_list.saving_order', 'Saving gallery order and nesting...'), 'saving');
        try {
            const response = await fetch(reorderUrl, {
                method: 'POST',
                body: bodyData,
                headers: {'Accept': 'application/json'},
                signal: controller.signal,
            });
            const responseText = await response.text();
            let result = null;
            try {
                result = JSON.parse(responseText);
            } catch (parseError) {
                throw new Error(cleanAdminJsonParseMessage(responseText));
            }
            if (!response.ok) {
                throw new Error(result.message || i18n('admin.gallery_list.reorder_rejected', 'The server rejected the gallery reorder request.'));
            }
            if (!result.ok) {
                throw new Error(result.message || i18n('admin.gallery_list.save_failed', 'Gallery order could not be saved.'));
            }
            if (saveController !== controller || controller.signal.aborted) {
                return;
            }
            acknowledgedOrderSignature = submittedSignature;
            setStatus(result.message || i18n('admin.gallery_list.saved', 'Gallery order saved.'), 'saved');
        } catch (error) {
            if (error.name === 'AbortError' || saveController !== controller || controller.signal.aborted) {
                return;
            }
            setStatus(error.message || i18n('admin.gallery_list.save_failed', 'Gallery order could not be saved.'), 'error');
        } finally {
            if (saveController === controller) {
                saveController = null;
                notifyAcknowledgedGalleryOrder();
            }
        }
    }

        /**
     * Removes document-level movement listeners for any active input path.
     * @returns {void} Removes document listeners used by active gallery dragging.
     */
    function removeDocumentListeners() {
        document.removeEventListener('pointermove', handleDocumentPointerMove, true);
        document.removeEventListener('pointerup', handleDocumentPointerEnd, true);
        document.removeEventListener('pointercancel', handleDocumentPointerEnd, true);
        document.removeEventListener('mousemove', handleDocumentMouseMove, true);
        document.removeEventListener('mouseup', handleDocumentMouseEnd, true);
        document.removeEventListener('keydown', handleDocumentKeydown, true);
    }

        /**
     * Cleans temporary drag elements and optionally inserts the moved rows at the placeholder.
     *
     * @param {boolean} commit Whether the moved rows should move to the placeholder position.
     * @return {boolean} Whether cleanup found an active drag session.
     */
    function cleanupVisuals(commit) {
        if (draggedRows.length === 0) {
            return false;
        }
        if (commit && placeholderRow?.parentNode === body) {
            applyMovedDepths(proposedDepth);
            draggedRows.forEach((row) => {
                body.insertBefore(row, placeholderRow);
            });
        }
        draggedRows.forEach((row) => row.classList.remove('is-dragging', 'is-reorder-hidden'));
        draggedHandle?.classList.remove('is-dragging');
        ghostTable?.remove();
        placeholderRow?.remove();
        document.body.classList.remove('admin-gallery-order-active');
        delete document.body.dataset.galleryDragDirection;
        delete table.dataset.galleryDragDirection;
        removeDocumentListeners();
        draggedRows = [];
        draggedHandle = null;
        placeholderRow = null;
        ghostTable = null;
        activePointerId = null;
        activeMouseFallback = false;
        return true;
    }

    /**
     * Cancels the active gallery reorder operation.
     * @return {void} Discards the gesture without replacing an earlier in-flight save status.
     */
    function cancelReorder() {
        if (!cleanupVisuals(false)) {
            return;
        }
        if (!saveController) {
            setStatus(i18n('admin.gallery_list.unchanged', 'Gallery order unchanged.'), 'idle');
        }
        notifyAcknowledgedGalleryOrder();
    }

        /**
    * Ends the current reorder operation and persists the new tree when it changed.
     * @return {void} Saves a changed tree or releases a deferred acknowledgement of an unchanged tree.
     */
    function finishReorder() {
        if (draggedRows.length === 0) {
            return;
        }
        cleanupVisuals(true);
        serializeGalleryTree();
        refreshVisibleGalleryTreeMetadata();
        document.dispatchEvent(new Event('adminGalleryTreeMutated'));
        document.dispatchEvent(new Event('galleryRowsChanged'));
        if (currentGallerySignature() !== originalSignature) {
            saveGalleryTree();
            return;
        }
        setStatus(i18n('admin.gallery_list.unchanged', 'Gallery order unchanged.'), 'idle');
        notifyAcknowledgedGalleryOrder();
    }

        /**
     * Handles pointer movement for the active drag session.
     *
     * @param {PointerEvent} event Pointer event emitted anywhere in the document.
     * @returns {void} Updates the active pointer drag preview and insertion position.
     */
    function handleDocumentPointerMove(event) {
        if (activePointerId !== null && event.pointerId !== activePointerId) {
            return;
        }
        event.preventDefault();
        moveGhost(event.clientY);
        movePlaceholder(event.clientY, event.clientX);
    }

        /**
     * Commit pointer release or cancel the active gesture without persisting it.
     *
     * @param {PointerEvent} event Pointer event emitted anywhere in the document.
     * @return {void} Finishes a released drag or discards a cancelled gesture.
     */
    function handleDocumentPointerEnd(event) {
        if (activePointerId !== null && event.pointerId !== activePointerId) {
            return;
        }
        event.preventDefault();
        if (event.type === 'pointercancel') {
            cancelReorder();
            return;
        }
        finishReorder();
    }

        /**
     * Handles mouse movement for the fallback mouse path.
     *
     * @param {MouseEvent} event Mouse event emitted anywhere in the document.
     * @returns {void} Updates the fallback mouse drag preview and insertion position.
     */
    function handleDocumentMouseMove(event) {
        if (!activeMouseFallback) {
            return;
        }
        event.preventDefault();
        moveGhost(event.clientY);
        movePlaceholder(event.clientY, event.clientX);
    }

        /**
     * Handles mouse release for the fallback mouse path.
     *
     * @param {MouseEvent} event Mouse event emitted anywhere in the document.
     * @returns {void} Commits the active fallback mouse drag.
     */
    function handleDocumentMouseEnd(event) {
        if (!activeMouseFallback) {
            return;
        }
        event.preventDefault();
        finishReorder();
    }

        /**
     * Lets the admin cancel an active gallery reorder operation with Escape.
     *
     * @param {KeyboardEvent} event Key event emitted during dragging.
     * @returns {void} Cancels the active gallery drag when Escape is pressed.
     */
    function handleDocumentKeydown(event) {
        if (event.key !== 'Escape') {
            return;
        }
        event.preventDefault();
        cancelReorder();
    }

        /**
     * Returns whether a pointer target should keep its native control behavior instead of starting gallery movement.
     *
     * @param {EventTarget|null} target Original pointer or mouse target.
     * @return {boolean} Whether the target should be ignored by the row drag controller.
     */
    function isNativeGalleryControl(target) {
        if (!(target instanceof Element)) {
            return true;
        }
        return Boolean(target.closest('a[href], input, select, textarea, button, label, [contenteditable], [data-gallery-toggle], .gallery-row-action, .admin-gallery-row-action'));
    }

        /**
     * Removes listeners for a drag candidate that never crossed the movement threshold.
     * @returns {void} Removes listeners for a drag candidate that has not started.
     */
    function removePendingDragListeners() {
        document.removeEventListener('pointermove', handlePendingPointerMove, true);
        document.removeEventListener('pointerup', handlePendingPointerEnd, true);
        document.removeEventListener('pointercancel', handlePendingPointerEnd, true);
        document.removeEventListener('mousemove', handlePendingMouseMove, true);
        document.removeEventListener('mouseup', handlePendingMouseEnd, true);
    }

        /**
     * Clears a not-yet-started drag candidate and restores document listeners.
     * @returns {void} Removes candidate listeners and clears pending drag state.
     */
    function clearPendingDrag() {
        removePendingDragListeners();
        pendingDrag = null;
    }

        /**
     * Starts row movement only after the pointer clearly becomes a drag gesture.
     *
     * @param {number} clientX Current viewport X coordinate.
     * @param {number} clientY Current viewport Y coordinate.
     * @returns {void} Starts row movement after the pointer crosses the drag threshold.
     */
    function maybeStartPendingDrag(clientX, clientY) {
        if (!pendingDrag || draggedRows.length > 0) {
            return;
        }
        const deltaX = clientX - pendingDrag.startX;
        const deltaY = clientY - pendingDrag.startY;
        if (Math.hypot(deltaX, deltaY) < 12) {
            return;
        }
        const candidate = pendingDrag;
        clearPendingDrag();
        suppressClickUntil = Date.now() + 450;
        startReorder(candidate.zone, candidate.startX, candidate.startY, candidate.pointerId, candidate.mouseFallback);
        moveGhost(clientY);
        movePlaceholder(clientY, clientX);
    }

        /**
     * Watches pointer movement for the gallery-column drag threshold.
     *
     * @param {PointerEvent} event Pointer movement emitted before a drag officially starts.
     * @returns {void} Starts a matching pointer candidate when it crosses the movement threshold.
     */
    function handlePendingPointerMove(event) {
        if (!pendingDrag || pendingDrag.pointerId !== event.pointerId) {
            return;
        }
        maybeStartPendingDrag(event.clientX, event.clientY);
        if (draggedRows.length > 0) {
            event.preventDefault();
        }
    }

        /**
     * Clears a pointer candidate when the admin clicked without dragging.
     *
     * @param {PointerEvent} event Pointer end event emitted before a drag officially starts.
     * @return {void} Clears the matching candidate and releases a deferred save notification.
     */
    function handlePendingPointerEnd(event) {
        if (!pendingDrag || pendingDrag.pointerId !== event.pointerId) {
            return;
        }
        clearPendingDrag();
        notifyAcknowledgedGalleryOrder();
    }

        /**
     * Watches classic mouse movement for browsers that do not use Pointer Events for this input.
     *
     * @param {MouseEvent} event Mouse movement emitted before a drag officially starts.
     * @returns {void} Starts a fallback mouse candidate when it crosses the movement threshold.
     */
    function handlePendingMouseMove(event) {
        if (!pendingDrag || !pendingDrag.mouseFallback) {
            return;
        }
        maybeStartPendingDrag(event.clientX, event.clientY);
        if (draggedRows.length > 0) {
            event.preventDefault();
        }
    }

        /**
     * Clears a mouse candidate when the admin clicked without dragging.
     * @return {void} Clears the matching candidate and releases a deferred save notification.
     */
    function handlePendingMouseEnd() {
        if (!pendingDrag || !pendingDrag.mouseFallback) {
            return;
        }
        clearPendingDrag();
        notifyAcknowledgedGalleryOrder();
    }

        /**
     * Arms a gallery-column area so normal clicks still work and only movement starts reordering.
     *
     * @param {HTMLElement} zone Gallery-column area that can initiate row movement.
     * @param {number} clientX Starting viewport X coordinate.
     * @param {number} clientY Starting viewport Y coordinate.
     * @param {number|null} pointerId Pointer id for Pointer Events, or null for mouse fallback.
     * @param {boolean} mouseFallback Whether mouse events should be accepted for this session.
     * @return {void} Arms only unfiltered Admin gallery movement.
     */
    function armGalleryDragZone(zone, clientX, clientY, pointerId, mouseFallback) {
        if (!galleryReorderingAllowed()) {
            updateReorderingFilterStatus();
            return;
        }
        if (draggedRows.length > 0) {
            return;
        }
        clearPendingDrag();
        pendingDrag = {zone, startX: clientX, startY: clientY, pointerId, mouseFallback};
        if (mouseFallback) {
            document.addEventListener('mousemove', handlePendingMouseMove, true);
            document.addEventListener('mouseup', handlePendingMouseEnd, true);
            return;
        }
        document.addEventListener('pointermove', handlePendingPointerMove, true);
        document.addEventListener('pointerup', handlePendingPointerEnd, true);
        document.addEventListener('pointercancel', handlePendingPointerEnd, true);
    }

        /**
     * Starts moving the gallery subtree controlled by a gallery-column drag zone.
     *
     * @param {HTMLElement} handle Gallery-column area dragged by the admin.
     * @param {number} clientX Starting viewport X coordinate.
     * @param {number} clientY Starting viewport Y coordinate.
     * @param {number|null} pointerId Pointer id for Pointer Events, or null for mouse fallback.
     * @param {boolean} mouseFallback Whether mouse events should be accepted for this session.
     * @return {void} Begins the permitted subtree drag without altering stored rows.
     */
    function startReorder(handle, clientX, clientY, pointerId, mouseFallback) {
        if (!galleryReorderingAllowed()) {
            return;
        }
        const row = handle.closest('[data-gallery-row]');
        if (!row || draggedRows.length > 0) {
            return;
        }
        draggedRows = collectMovedRows(row);
        if (draggedRows.length === 0) {
            return;
        }

        const rowBox = row.getBoundingClientRect();
        draggedHandle = handle;
        originalSignature = currentGallerySignature();
        originalDepth = rowDepth(row);
        proposedDepth = originalDepth;
        pointerOffsetY = clientY - rowBox.top;
        startClientX = clientX;
        activePointerId = pointerId;
        activeMouseFallback = mouseFallback;
        placeholderRow = createGalleryPlaceholder(draggedRows);
        ghostTable = createGalleryGhost(draggedRows);

        body.insertBefore(placeholderRow, draggedRows[draggedRows.length - 1].nextSibling);
        draggedRows.forEach((movedRow) => movedRow.classList.add('is-dragging', 'is-reorder-hidden'));
        handle.classList.add('is-dragging');
        document.body.classList.add('admin-gallery-order-active');
        moveGhost(clientY);
        applyPlaceholderDepth(originalDepth);

        document.addEventListener('pointermove', handleDocumentPointerMove, true);
        document.addEventListener('pointerup', handleDocumentPointerEnd, true);
        document.addEventListener('pointercancel', handleDocumentPointerEnd, true);
        document.addEventListener('mousemove', handleDocumentMouseMove, true);
        document.addEventListener('mouseup', handleDocumentMouseEnd, true);
        document.addEventListener('keydown', handleDocumentKeydown, true);
    }

    body.querySelectorAll('[data-gallery-row]').forEach((row) => {
        // The native draggable attribute is disabled because custom pointer movement handles nested ordering.
        row.setAttribute('draggable', 'false');
    });

    body.querySelectorAll('[data-admin-gallery-drag-zone]').forEach((zone) => {
        // Prevents browser-provided drag images while keeping ordinary title and preview clicks usable.
        zone.setAttribute('draggable', 'false');
        zone.addEventListener('dragstart', (event) => {
            if (!isNativeGalleryControl(event.target)) {
                event.preventDefault();
            }
        });

        zone.addEventListener('click', (event) => {
            if (Date.now() <= suppressClickUntil) {
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);

        zone.addEventListener('pointerdown', (event) => {
            if (event.button !== 0 || event.isPrimary === false || isNativeGalleryControl(event.target)) {
                return;
            }
            armGalleryDragZone(zone, event.clientX, event.clientY, event.pointerId, false);
        });

        zone.addEventListener('mousedown', (event) => {
            if (window.PointerEvent || event.button !== 0 || draggedRows.length > 0 || isNativeGalleryControl(event.target)) {
                return;
            }
            armGalleryDragZone(zone, event.clientX, event.clientY, null, true);
        });
    });

    visibilityFilter?.addEventListener('change', /** Cancel an unfinished gesture when filtering changes its visible targets. @return {void} Keeps filtering separate from in-flight persistence. */ () => {
        clearPendingDrag();
        if (draggedRows.length > 0) {
            cancelReorder();
        }
        updateReorderingFilterStatus();
    });
    nameFilter?.addEventListener('input', () => {
        clearPendingDrag();
        if (draggedRows.length > 0) cancelReorder();
        updateReorderingFilterStatus();
    });
    updateReorderingFilterStatus();
}

/**
 * Enables public gallery page card reordering for logged-in admins.
 *
 * The controller is scoped by toolbar. Subgallery cards and photo cards are
 * handled as separate lists, so the page keeps its existing galleries-first and
 * photos-underneath structure. The server receives only the visible page ids
 * plus the pagination offset/count rendered by PHP, then validates that exact
 * slice before saving.
 *
 * @return {void} Result value for the caller.
 */
export function setupPublicGalleryPageReordering() {
    document.querySelectorAll('[data-public-reorder-toolbar]').forEach((toolbar) => {
        if (!(toolbar instanceof HTMLElement) || toolbar.dataset.publicReorderBound === '1') {
            return;
        }
        toolbar.dataset.publicReorderBound = '1';

        const kind = toolbar.dataset.reorderKind || '';
        const listSelector = `[data-public-reorder-list="${kind}"]`;
        const itemSelector = kind === 'gallery' ? '[data-public-gallery-order-item]' : '[data-public-photo-order-item]';
        const scope = toolbar.parentElement || document;
        const list = scope.querySelector(listSelector) || document.querySelector(listSelector);
        const status = toolbar.querySelector('[data-public-reorder-status]');
        const reorderUrl = toolbar.dataset.reorderUrl || '';
        const galleryId = toolbar.dataset.galleryId || '';
        const csrfToken = toolbar.dataset.csrfToken || '';
        const visibleOffset = toolbar.dataset.visibleOffset || '0';
        const visibleCount = toolbar.dataset.visibleCount || '0';

        if (!(list instanceof HTMLElement) || !reorderUrl || !galleryId || !csrfToken) {
            return;
        }

        let draggedItem = null;
        let draggedItems = [];
        // draggedHandle stores the visible handle that started the card drag.
        let draggedHandle = null;
        // draggedMoveImageIds stores the full selected image set used when the drag is released over a subgallery.
        let draggedMoveImageIds = [];
        /** Tracks per-card reorder handle listeners across keyed photo roster updates. */
        const boundReorderHandles = new WeakSet();
        let placeholderItem = null;
        let ghostItem = null;
        let pointerOffsetX = 0;
        let pointerOffsetY = 0;
        let originalSignature = '';
        let originalItems = [];
        let activePointerId = null;
        let activeMouseFallback = false;
        let activePictureManagerTarget = null;

                /**
         * Updates the compact save status for one public reorder list.
         *
         * @param {string} message Text shown to the admin.
         * @param {string} state Visual state token used by CSS.
         * @return {void} Updates the compact save label and state when the status element exists.
         */
        function setStatus(message, state) {
            if (!status) {
                return;
            }
            status.textContent = message;
            status.dataset.state = state;
        }

                /**
         * Returns direct sortable items for the current list.
         *
         * @return {HTMLElement[]} Sortable cards in current DOM order.
         */
        function sortableItems() {
            return Array.from(list.querySelectorAll(itemSelector))
                .filter((item) => item instanceof HTMLElement && item.parentElement === list);
        }

                /**
         * Returns direct sortable items that are still visible during dragging.
         *
         * @return {HTMLElement[]} Cards available as insertion targets.
         */
        function availableItems() {
            return sortableItems().filter((item) => !item.classList.contains('is-public-reorder-hidden'));
        }

                /**
         * Returns the selected contiguous photo group that should move together.
         *
         * @param {HTMLElement} item Photo card where the drag started.
         * @return {HTMLElement[]} One item, or a contiguous selected set in DOM order.
         */
        function contiguousSelectedPhotoItems(item) {
            if (kind !== 'photo' || !item.classList.contains('is-picture-manager-selected')) {
                return [item];
            }
            const items = sortableItems();
            const selected = items.filter((candidate) => candidate.classList.contains('is-picture-manager-selected'));
            if (selected.length <= 1 || !selected.includes(item)) {
                return [item];
            }
            const positions = selected.map((candidate) => items.indexOf(candidate)).sort((left, right) => left - right);
            const isContiguous = positions.every((position, offset) => offset === 0 || position === positions[offset - 1] + 1);
            return isContiguous ? selected : [item];
        }

                /**
         * Returns the current visible id order as strings.
         *
         * @return {string[]} Ordered ids from the current DOM.
         */
        function currentOrder() {
            return sortableItems().map((item) => item.dataset.publicOrderId || '').filter((id) => id !== '');
        }

                /**
         * Returns a compact id signature for change detection.
         *
         * @return {string} Ordered id signature.
         */
        function currentSignature() {
            return currentOrder().join('|');
        }

                /**
         * Builds the fixed drag preview from the original card.
         *
         * @param {HTMLElement} sourceItem Card being moved.
         * @return {HTMLElement} Fixed-position clone appended to the body.
         */
        function buildGhost(sourceItem) {
            const box = sourceItem.getBoundingClientRect();
            const ghost = sourceItem.cloneNode(true);
            ghost.classList.add('public-reorder-ghost');
            ghost.classList.remove('is-public-reorder-hidden');
            ghost.removeAttribute('data-public-gallery-order-item');
            ghost.removeAttribute('data-public-photo-order-item');
            ghost.removeAttribute('data-lightbox-image');
            ghost.querySelectorAll('[name]').forEach((field) => field.removeAttribute('name'));
            if (draggedItems.length > 1) {
                const count = document.createElement('span');
                count.className = 'public-reorder-ghost-count';
                count.textContent = i18n('admin.gallery_list.photo_count', '{count} photos', {count: draggedItems.length});
                ghost.appendChild(count);
            }
            ghost.style.left = `${box.left}px`;
            ghost.style.top = `${box.top}px`;
            ghost.style.width = `${box.width}px`;
            ghost.style.height = `${box.height}px`;
            document.body.appendChild(ghost);
            return ghost;
        }

                /**
         * Builds the card-shaped placeholder used as the drop marker.
         *
         * @param {HTMLElement} sourceItem Card being moved.
         * @return {HTMLElement} Placeholder inserted into the list.
         */
        function buildPlaceholder(sourceItem) {
            const box = sourceItem.getBoundingClientRect();
            const placeholder = document.createElement(sourceItem.tagName.toLowerCase());
            placeholder.className = `public-reorder-placeholder ${kind === 'gallery' ? 'gallery-card' : 'image-card'}`;
            placeholder.setAttribute('aria-hidden', 'true');
            placeholder.style.minHeight = `${Math.max(96, box.height)}px`;
            placeholder.innerHTML = `<span>${kind === 'gallery' ? i18n('admin.gallery_list.drop_gallery_here', 'Drop gallery here') : (draggedItems.length > 1 ? i18n('admin.gallery_list.drop_photos_here', 'Drop {count} photos here', {count: draggedItems.length}) : i18n('admin.gallery_list.drop_photo_here', 'Drop photo here'))}</span>`;
            return placeholder;
        }

                /**
         * Returns the next real item after a target, skipping temporary nodes.
         *
         * @param {HTMLElement} target Current target card.
         * @return {HTMLElement|null} Next insertion reference, or null to append.
         */
        function nextRealItem(target) {
            let next = target.nextElementSibling;
            while (next) {
                if (next instanceof HTMLElement && next.matches(itemSelector) && !next.classList.contains('is-public-reorder-hidden')) {
                    return next;
                }
                next = next.nextElementSibling;
            }
            return null;
        }

                /**
         * Returns the card closest to the pointer when the pointer is over a gap.
         *
         * @param {number} clientX Pointer X coordinate.
         * @param {number} clientY Pointer Y coordinate.
         * @return {HTMLElement|null} Nearest sortable card.
         */
        function nearestItem(clientX, clientY) {
            let closestItem = null;
            let closestDistance = Number.POSITIVE_INFINITY;
            availableItems().forEach((item) => {
                const box = item.getBoundingClientRect();
                const centerX = box.left + (box.width / 2);
                const centerY = box.top + (box.height / 2);
                const distance = Math.hypot(clientX - centerX, clientY - centerY);
                if (distance < closestDistance) {
                    closestDistance = distance;
                    closestItem = item;
                }
            });
            return closestItem;
        }

                /**
         * Returns the best insertion target for the current pointer position.
         *
         * @param {number} clientX Pointer X coordinate.
         * @param {number} clientY Pointer Y coordinate.
         * @return {{target: HTMLElement|null, after: boolean} } Target card and side.
         */
        function insertionTarget(clientX, clientY) {
            const directTarget = document.elementFromPoint(clientX, clientY)?.closest(itemSelector);
            const target = directTarget instanceof HTMLElement && directTarget.parentElement === list && !directTarget.classList.contains('is-public-reorder-hidden')
                ? directTarget
                : nearestItem(clientX, clientY);
            if (!target) {
                return {target: null, after: false};
            }
            const box = target.getBoundingClientRect();
            const pointerWithinRow = clientY >= box.top && clientY <= box.bottom;
            const after = pointerWithinRow ? clientX > box.left + (box.width / 2) : clientY > box.top + (box.height / 2);
            return {target, after};
        }

                /**
         * Returns the visible subgallery card currently under the pointer.
         *
         * Photo reorder dragging is pointer-based, so native drop events do not fire
         * on gallery cards. This helper lets selected photos be moved into a
         * subgallery when the pointer is released over that subgallery.
         *
         * @param {number} clientX Pointer X coordinate.
         * @param {number} clientY Pointer Y coordinate.
         * @return {HTMLElement|null} Destination subgallery card, or null.
         */
        function pictureManagerTargetAt(clientX, clientY) {
            if (kind !== 'photo' || draggedItems.length === 0) {
                return null;
            }
            return publicPhotoDropTargetAtPoint(clientX, clientY, {
                sourceGalleryId: galleryId,
                ignoreWithinSelector: '[data-public-reorder-list="photo"]',
            });
        }

                /**
         * Updates the highlighted subgallery target during photo dragging.
         *
         * @param {HTMLElement|null} target Subgallery card under the pointer.
         * @returns {void} Updates the highlighted subgallery drop target.
     */
        function setActivePictureManagerTarget(target) {
            if (activePictureManagerTarget === target) {
                return;
            }
            activePictureManagerTarget = target;
            highlightPublicPhotoDropTarget(activePictureManagerTarget, galleryId);
        }

                /**
         * Enables or disables subgallery drop affordances during selected photo drag.
         *
         * @param {boolean} isActive Whether subgallery targets should look active.
         * @returns {void} Enables or clears photo drop target affordances.
     */
        function setPictureManagerTargetsActive(isActive) {
            if (kind !== 'photo') {
                return;
            }
            setPublicPhotoDropTargetsActive(galleryId, isActive);
            if (!isActive) {
                activePictureManagerTarget = null;
            }
        }

                /**
         * Moves the placeholder to the candidate drop position.
         *
         * @param {number} clientX Pointer X coordinate.
         * @param {number} clientY Pointer Y coordinate.
         * @return {void} Places the insertion placeholder at the selected target or list end.
         */
        function movePlaceholder(clientX, clientY) {
            if (!placeholderItem) {
                return;
            }
            const managerTarget = pictureManagerTargetAt(clientX, clientY);
            setActivePictureManagerTarget(managerTarget);
            if (managerTarget) {
                return;
            }
            const insertion = insertionTarget(clientX, clientY);
            if (!insertion.target) {
                list.appendChild(placeholderItem);
                return;
            }
            const reference = insertion.after ? nextRealItem(insertion.target) : insertion.target;
            list.insertBefore(placeholderItem, reference);
        }

                /**
         * Moves the fixed ghost to follow the pointer.
         *
         * @param {number} clientX Pointer X coordinate.
         * @param {number} clientY Pointer Y coordinate.
         * @return {void} Updates the fixed drag ghost position from the current pointer offset.
         */
        function moveGhost(clientX, clientY) {
            if (!ghostItem) {
                return;
            }
            ghostItem.style.left = `${clientX - pointerOffsetX}px`;
            ghostItem.style.top = `${clientY - pointerOffsetY}px`;
        }

                /**
         * Restores DOM order when the server rejects a save.
         * @returns {void} Re-appends original visible items in their saved DOM order.
     */
        function restoreOriginalOrder() {
            originalItems.forEach((item) => {
                list.appendChild(item);
            });
        }

                /**
         * Keeps hidden lightbox source metadata aligned with a visible photo reorder.
         *
         * @param {string[]} orderedIds Visible photo ids after the drop.
         * @returns {void} Reorders hidden lightbox sources when possible and dispatches the order-change event.
     */
        function syncLightboxSourceOrder(orderedIds) {
            if (kind !== 'photo') {
                return;
            }
            const sourceList = document.querySelector('.lightbox-source-list');
            if (!(sourceList instanceof HTMLElement)) {
                document.dispatchEvent(new CustomEvent('publicGalleryPhotoOrderChanged'));
                return;
            }
            const sourceNodes = Array.from(sourceList.querySelectorAll('[data-lightbox-source]'));
            const sourceById = new Map(sourceNodes.map((node) => [node.dataset.imageId || '', node]));
            const indexes = orderedIds.map((id) => sourceNodes.findIndex((node) => (node.dataset.imageId || '') === id));
            if (indexes.some((index) => index < 0)) {
                document.dispatchEvent(new CustomEvent('publicGalleryPhotoOrderChanged'));
                return;
            }
            const sortedIndexes = indexes.slice().sort((left, right) => left - right);
            const startIndex = sortedIndexes[0];
            const isContiguous = sortedIndexes.every((index, offset) => index === startIndex + offset);
            if (!isContiguous) {
                document.dispatchEvent(new CustomEvent('publicGalleryPhotoOrderChanged'));
                return;
            }
            const nextNodes = sourceNodes.slice();
            orderedIds.forEach((id, offset) => {
                const node = sourceById.get(id);
                if (node) {
                    nextNodes[startIndex + offset] = node;
                }
            });
            nextNodes.forEach((node) => sourceList.appendChild(node));
            document.dispatchEvent(new CustomEvent('publicGalleryPhotoOrderChanged'));
        }

                /**
         * Persists the current visible order to the matching PHP endpoint.
         *
         * @param {string[]} orderedIds Current visible ids after the drop.
         * @returns {Promise<void>} Saves the visible order and reports success or failure in the list status.
     */
        async function saveOrder(orderedIds) {
            const body = new FormData();
            body.set('csrf_token', csrfToken);
            body.set('gallery_id', galleryId);
            body.set('visible_offset', visibleOffset);
            body.set('visible_count', visibleCount);
            body.set('ajax', '1');
            if (kind === 'gallery') {
                body.set('gallery_order', JSON.stringify(orderedIds));
            } else {
                body.set('image_order', JSON.stringify(orderedIds));
                body.set('reorder_scope', 'visible_page');
            }

            setStatus(i18n('admin.gallery_list.saving_visible_page', 'Saving visible page order...'), 'saving');
            try {
                const response = await fetch(reorderUrl, {
                    method: 'POST',
                    body,
                    headers: {'Accept': 'application/json'},
                });
                const text = await response.text();
                let result = null;
                try {
                    result = JSON.parse(text);
                } catch (parseError) {
                    throw new Error(i18n('admin.gallery_list.json_html_text_response', 'The server returned HTML or text instead of JSON. Check the admin logs or PHP error log.'));
                }
                if (!response.ok || !result.ok) {
                    throw new Error(result.message || i18n('admin.gallery_list.visible_page_save_failed', 'Visible page order could not be saved.'));
                }
                setStatus(result.message || i18n('admin.gallery_list.visible_page_saved', 'Visible page order saved.'), 'saved');
                syncLightboxSourceOrder(orderedIds);
                document.dispatchEvent(new CustomEvent('php-gallery:public-visible-order-saved', {
                    detail: {
                        kind,
                        galleryId,
                        orderedIds,
                        result,
                    },
                }));
            } catch (error) {
                restoreOriginalOrder();
                setStatus(error.message || i18n('admin.gallery_list.visible_page_save_failed', 'Visible page order could not be saved.'), 'error');
            }
        }

                /**
         * Removes temporary drag state.
         *
         * @param {boolean} commit Whether to insert the moved item at the placeholder.
         * @returns {void} Removes active drag listeners, temporary nodes and drag state.
     */
        function cleanupDrag(commit) {
            document.removeEventListener('pointermove', handlePointerMove, true);
            document.removeEventListener('pointerup', handlePointerEnd, true);
            document.removeEventListener('pointercancel', handlePointerCancel, true);
            document.removeEventListener('mousemove', handleMouseMove, true);
            document.removeEventListener('mouseup', handleMouseEnd, true);
            document.removeEventListener('keydown', handleKeydown, true);

            if (commit && draggedItems.length > 0 && placeholderItem?.parentElement === list) {
                draggedItems.forEach((item) => {
                    list.insertBefore(item, placeholderItem);
                });
            }
            draggedItems.forEach((item) => item.classList.remove('is-public-reorder-hidden'));
            draggedHandle?.classList.remove('is-dragging');
            placeholderItem?.remove();
            ghostItem?.remove();
            document.body.classList.remove('public-reorder-active');
            document.body.classList.remove('picture-manager-drag-active');
            setPictureManagerTargetsActive(false);
            draggedItem = null;
            draggedItems = [];
            draggedHandle = null;
            draggedMoveImageIds = [];
            placeholderItem = null;
            ghostItem = null;
            activePointerId = null;
            activeMouseFallback = false;
        }

                /**
         * Handles pointer or mouse movement during an active drag.
         *
         * @param {MouseEvent|PointerEvent} event Movement event.
         * @returns {void} Prevents default movement and updates the drag preview and placeholder.
     */
        function handleMove(event) {
            if (!draggedItem) {
                return;
            }
            event.preventDefault();
            moveGhost(event.clientX, event.clientY);
            movePlaceholder(event.clientX, event.clientY);
        }

                /**
         * Handles the end of a pointer or mouse drag.
         *
         * @param {MouseEvent|PointerEvent} event Release event.
         * @returns {void} Drops items, moves them to a subgallery, or saves their changed order.
     */
        function finishDrag(event) {
            if (!draggedItem) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            const destinationTarget = pictureManagerTargetAt(event.clientX, event.clientY) || activePictureManagerTarget;
            const destinationGalleryId = publicPhotoDropTargetGalleryId(destinationTarget);
            if (kind === 'photo' && destinationGalleryId !== '' && draggedItems.length > 0) {
                const draggedImageIds = draggedMoveImageIds.length > 0 ? draggedMoveImageIds : publicPhotoImageIdsFromItems(draggedItems);
                cleanupDrag(false);
                dispatchPublicPhotoMove(destinationGalleryId, draggedImageIds);
                setStatus(i18n('admin.gallery_list.moving_photos_to_gallery', 'Moving {count} photo(s) to gallery {gallery}...', {count: draggedImageIds.length, gallery: destinationGalleryId}), 'dragging');
                return;
            }
            cleanupDrag(true);
            const nextSignature = currentSignature();
            if (nextSignature === originalSignature) {
                setStatus(i18n('admin.gallery_list.order_unchanged', 'Order unchanged.'), 'idle');
                return;
            }
            saveOrder(currentOrder());
        }

                /**
         * Cancels the active drag and leaves the DOM unchanged.
         *
         * @param {Event} event Cancellation event.
         * @returns {void} Discards the active gesture and restores temporary drag state.
     */
        function cancelDrag(event) {
            if (!draggedItem) {
                return;
            }
            event.preventDefault();
            cleanupDrag(false);
            setStatus(i18n('admin.gallery_list.order_unchanged', 'Order unchanged.'), 'idle');
        }

                /**
         * Handles pointer movement for the active drag.
         *
         * @param {PointerEvent} event Pointer movement event.
         * @returns {void} Forwards movement from the active pointer to the drag controller.
     */
        function handlePointerMove(event) {
            if (activePointerId !== null && event.pointerId !== activePointerId) {
                return;
            }
            handleMove(event);
        }

                /**
         * Handles pointer release for the active drag.
         *
         * @param {PointerEvent} event Pointer release event.
         * @returns {void} Finishes the drag for the active pointer.
     */
        function handlePointerEnd(event) {
            if (activePointerId !== null && event.pointerId !== activePointerId) {
                return;
            }
            finishDrag(event);
        }

                /**
         * Handles pointer cancellation for the active drag.
         *
         * @param {PointerEvent} event Pointer cancellation event.
         * @returns {void} Cancels the drag for the active pointer.
     */
        function handlePointerCancel(event) {
            if (activePointerId !== null && event.pointerId !== activePointerId) {
                return;
            }
            cancelDrag(event);
        }

                /**
         * Handles mouse movement for browsers without PointerEvent support.
         *
         * @param {MouseEvent} event Mouse movement event.
         * @returns {void} Forwards fallback mouse movement to the drag controller.
     */
        function handleMouseMove(event) {
            if (!activeMouseFallback) {
                return;
            }
            handleMove(event);
        }

                /**
         * Handles mouse release for browsers without PointerEvent support.
         *
         * @param {MouseEvent} event Mouse release event.
         * @returns {void} Finishes the active fallback mouse drag.
     */
        function handleMouseEnd(event) {
            if (!activeMouseFallback) {
                return;
            }
            finishDrag(event);
        }

                /**
         * Lets the admin cancel a drag with Escape.
         *
         * @param {KeyboardEvent} event Keyboard event.
         * @returns {void} Cancels the drag when Escape is pressed.
     */
        function handleKeydown(event) {
            if (event.key === 'Escape') {
                cancelDrag(event);
            }
        }

                /**
         * Starts card movement from a dedicated handle.
         *
         * @param {MouseEvent|PointerEvent} event Initial press event.
         * @param {boolean} mouseFallback Whether classic mouse events own this drag.
         * @returns {void} Initializes drag state and installs matching input listeners when eligible.
     */
        function startDrag(event, mouseFallback) {
            const handle = event.target instanceof Element ? event.target.closest('[data-public-reorder-handle]') : null;
            const item = handle instanceof HTMLElement ? handle.closest(itemSelector) : null;
            if (!(handle instanceof HTMLElement) || !(item instanceof HTMLElement) || item.parentElement !== list || event.button !== 0 || draggedItem) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            if (typeof event.stopImmediatePropagation === 'function') {
                event.stopImmediatePropagation();
            }

            const itemBox = item.getBoundingClientRect();
            draggedItem = item;
            draggedItems = contiguousSelectedPhotoItems(item);
            if (kind === 'photo' && item.classList.contains('is-picture-manager-selected')) {
                const selectedPhotoItems = sortableItems().filter((candidate) => candidate.classList.contains('is-picture-manager-selected'));
                draggedMoveImageIds = publicPhotoImageIdsFromItems(selectedPhotoItems.length > 0 ? selectedPhotoItems : draggedItems);
            } else {
                draggedMoveImageIds = publicPhotoImageIdsFromItems(draggedItems);
            }
            draggedHandle = handle;
            originalSignature = currentSignature();
            originalItems = sortableItems();
            pointerOffsetX = event.clientX - itemBox.left;
            pointerOffsetY = event.clientY - itemBox.top;
            activePointerId = mouseFallback ? null : event.pointerId;
            activeMouseFallback = mouseFallback;
            placeholderItem = buildPlaceholder(item);
            ghostItem = buildGhost(item);

            list.insertBefore(placeholderItem, draggedItems[draggedItems.length - 1].nextElementSibling);
            draggedItems.forEach((draggedPhotoItem) => draggedPhotoItem.classList.add('is-public-reorder-hidden'));
            handle.classList.add('is-dragging');
            document.body.classList.add('public-reorder-active');
            if (kind === 'photo') {
                document.body.classList.add('picture-manager-drag-active');
                setPictureManagerTargetsActive(true);
            }
            const draggedStatusCount = kind === 'photo' && draggedMoveImageIds.length > draggedItems.length ? draggedMoveImageIds.length : draggedItems.length;
            setStatus(draggedStatusCount > 1 ? i18n('admin.gallery_list.dragging_selected_photos', 'Dragging {count} selected photos...', {count: draggedStatusCount}) : (kind === 'gallery' ? i18n('admin.gallery_list.dragging_visible_gallery', 'Dragging visible gallery...') : i18n('admin.gallery_list.dragging_visible_photo', 'Dragging visible photo...')), 'dragging');
            moveGhost(event.clientX, event.clientY);
            movePlaceholder(event.clientX, event.clientY);

            if (mouseFallback) {
                document.addEventListener('mousemove', handleMouseMove, true);
                document.addEventListener('mouseup', handleMouseEnd, true);
            } else {
                document.addEventListener('pointermove', handlePointerMove, true);
                document.addEventListener('pointerup', handlePointerEnd, true);
                document.addEventListener('pointercancel', handlePointerCancel, true);
            }
            document.addEventListener('keydown', handleKeydown, true);
        }

        /** Bind the current reorder handles once to the existing drag interaction.
         * @return {void} Attaches reorder listeners to newly rendered handles.
         */
        function bindReorderHandles() {
            list.querySelectorAll('[data-public-reorder-handle]').forEach((handle) => {
                if (boundReorderHandles.has(handle)) return;
                boundReorderHandles.add(handle);
                handle.setAttribute('draggable', 'false');
                handle.addEventListener('dragstart', (event) => event.preventDefault());
                handle.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                });
                handle.addEventListener('pointerdown', (event) => {
                    if (event.isPrimary === false) {
                        return;
                    }
                    startDrag(event, false);
                });
                handle.addEventListener('mousedown', (event) => {
                    if (window.PointerEvent) {
                        return;
                    }
                    startDrag(event, true);
                });
            });
        }
        bindReorderHandles();
        if (kind === 'photo') {
            document.addEventListener('php-gallery:image-grid-reconciled', /** Bind reorder actions on newly admitted cards in this physical photo list. @param {CustomEvent} event Verified grid identity/order update. @return {void} Attaches the existing handlers once to handles present in the reconciled list. */ (event) => {
                const context = event.detail?.context || {};
                if (context.type === 'gallery'
                    && String(context.gallery_id || '') === String(galleryId)) bindReorderHandles();
            });
        }

        setStatus(i18n('admin.gallery_list.drag_handles_ready', 'Drag handles ready.'), 'idle');
    });
}
