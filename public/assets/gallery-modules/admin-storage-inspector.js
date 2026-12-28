/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: public/assets/gallery-modules/admin-storage-inspector.js
 * Module Type: Browser Module
 * Purpose: Manage the shared Storage inspector dialog.
 * Responsibilities: Context navigation, request ownership and focus restoration.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

/**
 * Maximum retained navigation entries.
 * Type: integer. Units: entries. Scope: one dialog opening.
 * Consumers: inspector navigation. Rationale: bound drill-down history.
 * @type {number}
 */
const MAX_HISTORY = 24;

/**
 * Displayed grid page sizes. Type: number array. Units: rows. Scope: data view.
 * Consumers: page controls and preference validation. Rationale: compact choices within the approved maximum.
 * @type {number[]}
 */
const PAGE_SIZES = [25, 50, 100, 250];

/**
 * Maximum user sorts. Type: integer. Units: columns. Scope: one request.
 * Consumers: grid and preference controls. Rationale: mirror the server sort limit.
 * @type {number}
 */
const MAX_SORTS = 5;

/**
 * Maximum saved conditions. Type: integer. Units: conditions. Scope: one preference.
 * Consumers: preference validation. Rationale: mirror the server condition limit.
 * @type {number}
 */
const MAX_FILTERS = 20;

/**
 * Maximum named presets. Type: integer. Units: presets. Scope: one table and account.
 * Consumers: filter preference storage. Rationale: approved local preset cap.
 * @type {number}
 */
const MAX_PRESETS = 50;

/**
 * Maximum preset name length. Type: integer. Units: characters. Scope: one preset.
 * Consumers: the preset input and parser. Rationale: bound local storage and keep labels compact.
 * @type {number}
 */
const MAX_PRESET_NAME = 64;

/**
 * Grid sizing range. Type: number tuple. Units: CSS pixels. Scope: one column.
 * Consumers: grid sizing and preferences. Rationale: maintain usable bounds on narrow screens.
 * @type {number[]}
 */
const COLUMN_WIDTHS = [64, 144, 640];

/** @type {WeakSet<HTMLDialogElement>} Dialogs whose controls are already bound. */
const initialized = new WeakSet();

/**
 * Bind a native modal to existing contextual controls.
 * @param {HTMLDialogElement|null} dialog Shared Storage inspector, if rendered.
 * @returns {void}
 */
export function setupStorageInspector(dialog) {
    if (!(dialog instanceof HTMLDialogElement) || initialized.has(dialog)) return;
    initialized.add(dialog);

    const title = dialog.querySelector('#storage-inspector-title');
    const body = dialog.querySelector('[data-inspector-body]');
    const back = dialog.querySelector('[data-inspector-back]');
    const expand = dialog.querySelector('[data-inspector-expand]');
    const loading = dialog.querySelector('[data-inspector-loading]');
    const error = dialog.querySelector('[data-inspector-error]');
    const empty = dialog.querySelector('[data-inspector-empty]');
    const history = [];
    let request = null;
    let viewController = null;
    let visibleEntry = null;
    let opener = null;

    /**
     * Replace the active context and cancel work owned by the previous one.
     * @param {InspectorEntry} entry Current allowlisted context.
     * @returns {Promise<void>} Resolves after the current view settles or loses request ownership.
     */
    async function show(entry) {
        if (visibleEntry) {
            visibleEntry.scrollTop = dialog.scrollTop;
            visibleEntry.focusKey = body.contains(document.activeElement)
                ? document.activeElement?.dataset.inspectorFocus : undefined;
        }
        visibleEntry = null;
        viewController?.abort();
        const controller = new AbortController();
        request = controller;
        viewController = controller;
        if (entry.context === 'table-data' && entry.options === undefined) {
            entry.options = readInspectorPreferences(dialog, entry.table);
        }
        title.textContent = entry.title;
        body.replaceChildren();
        dialog.scrollTop = 0;
        title.focus({preventScroll: true});
        back.hidden = history.length < 2;
        loading.hidden = false;
        error.hidden = true;
        empty.hidden = true;
        try {
            const startedAt = performance.now();
            const response = await fetch(dialog.dataset.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {Accept: 'application/json'},
                body: inspectorRequestParameters(entry.options, {
                    csrf_token: dialog.dataset.csrf,
                    context: entry.context,
                    ...(entry.table ? {table: entry.table} : {}),
                    ...(entry.target ? {target: entry.target} : {}),
                    ...(entry.image ? {image: entry.image} : {}),
                }),
                signal: controller.signal,
            });
            if (!response.ok) {
                if (response.status === 400 && entry.context === 'table-data' && request === controller) {
                    if (!entry.transient) writeInspectorPreferences(dialog, entry.table);
                    entry.options = {};
                }
                throw new Error('Inspector admission failed');
            }
            if (entry.context.endsWith('-preview')) {
                const views = [renderInspectorPreview(response, entry.title, controller.signal)];
                if (entry.compareMedia) {
                    const original = fetch(dialog.dataset.endpoint, {
                        method: 'POST', credentials: 'same-origin', signal: controller.signal,
                        body: new URLSearchParams({
                            csrf_token: dialog.dataset.csrf, context: entry.compareMedia.context, image: entry.compareMedia.image,
                        }),
                    });
                    views.unshift(original.then(reply => renderInspectorPreview(
                        reply, entry.compareMedia.title, controller.signal,
                    )));
                }
                const previews = await Promise.allSettled(views);
                if (request === controller && dialog.open) {
                    body.replaceChildren(...previews.flatMap(preview => preview.status === 'fulfilled' ? [preview.value] : []));
                    error.hidden = previews.every(preview => preview.status === 'fulfilled');
                    visibleEntry = entry;
                }
                return;
            }
            const text = await response.text();
            const requestMs = performance.now() - startedAt;
            const result = JSON.parse(text);
            if (request === controller && dialog.open) {
                if (result.ok !== true) throw new Error('Inspector admission refused');
                if (entry.context === 'table-metadata' && result.tableTabs) {
                    entry.tableTabs = result.tableTabs;
                    const previous = !entry.transient ? inspectorTabPreference(dialog, entry.table).slice('table-'.length) : '';
                    const first = result.tableTabs.data ? (result.tableTabs[previous] ? previous : 'data')
                        : (result.tableTabs.definition ? 'definition' : 'statistics');
                    if (first !== 'statistics') {
                        entry.context = 'table-' + first;
                        void show(entry);
                        return;
                    }
                }
                const tabContext = entry.tableTabs && ['table-metadata', 'table-statistics', 'table-data', 'table-definition'].includes(entry.context);
                if (result.grid && !entry.transient) writeInspectorPreferences(dialog, entry.table, persistableInspectorOptions(entry.options, result.grid.fieldTypes));
                if (result.relationships?.length && entry.record) {
                    const related = renderInspectorRelationships(entry.record, result.relationships, navigate);
                    empty.hidden = related.childElementCount > 0;
                    body.replaceChildren(related);
                } else if (result.definition?.sections?.columns?.length) {
                    body.replaceChildren(renderInspectorDefinition(dialog, result.definition.sections, result.definition.ddl));
                } else if (result.grid) {
                    const gridBody = document.createElement('div');
                    const configure = (options, requery = true) => {
                        entry.options = options;
                        if (requery) {
                            void show(entry);
                        } else {
                            if (!entry.transient) writeInspectorPreferences(dialog, entry.table, persistableInspectorOptions(options, result.grid.fieldTypes));
                            const focusColumn = document.activeElement?.dataset.inspectorColumn;
                            gridBody.replaceChildren(renderInspectorGrid(dialog, result.grid, options, configure, entry, navigate, controller.signal));
                            const disclosure = gridBody.querySelector('[data-inspector-columns]');
                            disclosure.open = true;
                            const replacement = [...disclosure.querySelectorAll('input')].find(
                                control => control.dataset.inspectorColumn === focusColumn && !control.disabled,
                            );
                            (replacement || disclosure.querySelector('summary')).focus();
                        }
                    };
                    gridBody.append(renderInspectorGrid(dialog, result.grid, entry.options || {}, configure, entry, navigate, controller.signal));
                    body.replaceChildren(gridBody);
                } else if (result.links?.length) {
                    body.replaceChildren(renderStorageTable(dialog, result.links, false, false));
                    if (result.cached) {
                        body.querySelector('caption').textContent = dialog.getAttribute('data-inspector-label-cached');
                    }
                } else if (Array.isArray(result.rows) && result.rows.length) {
                    body.replaceChildren(renderStorageTable(dialog, result.rows, result.source === true, result.thumbnails === true, result.estimated === true, result.masters === true));
                    if (result.masters) body.querySelector('caption').textContent = dialog.getAttribute('data-inspector-label-masters');
                    else if (result.source && !result.thumbnails) body.querySelector('caption').hidden = true;
                } else if (result.thumbnail && Object.keys(result.thumbnail.details).length) {
                    const available = result.thumbnail.details.verified !== '—';
                    const stream = available ? 'thumbnail-preview' : undefined;
                    const original = result.thumbnail.compareOriginal
                        ? {context: 'source-preview', image: result.thumbnail.image,
                            title: dialog.getAttribute('data-inspector-label-original')}
                        : undefined;
                    body.replaceChildren(renderStorageStatistics(dialog, result.thumbnail.details, result, entry, stream,
                        stream ? renderInspectorMediaActions(dialog, entry, stream, navigate, original) : undefined),
                    renderInspectorThumbnailActions(dialog, entry, result.thumbnail.image, navigate));
                } else if (result.sourceDetail && Object.keys(result.sourceDetail).length) {
                    const verify = inspectorButton(dialog, 'verify');
                    verify.dataset.storageInspectorContext = result.attachment ? 'attachment-verify' : 'source-verify';
                    if (result.attachment) verify.dataset.storageInspectorTarget = entry.target;
                    else verify.dataset.storageInspectorImage = entry.image;
                    verify.dataset.storageInspectorTitle = entry.title;
                    const stream = result.repositoryAvailable ? 'repository-audio'
                        : result.sourceDetail.verified === '—' ? undefined
                            : result.masterDetail ? 'source-master-preview'
                                : result.sourcePreview || result.masterCandidate ? 'source-preview' : undefined;
                    const preferred = result.variants?.[0];
                    const thumbnailPreview = preferred
                        ? {context: 'thumbnail-preview', image: preferred.id,
                            title: dialog.getAttribute('data-inspector-label-thumbnails') + ' · ' + preferred.name}
                        : undefined;
                    const preview = document.createDocumentFragment();
                    if (stream && (result.sourcePreview || result.masterDetail)) {
                        preview.append(renderInspectorMediaActions(dialog, entry, stream, navigate,
                            result.masterDetail ? thumbnailPreview : undefined));
                    }
                    body.replaceChildren(renderStorageStatistics(dialog, result.sourceDetail, result, entry, stream, preview));
                    if (!result.masterDetail) body.append(verify);
                    if (result.masterDetail) {
                        const original = inspectorButton(dialog, 'original');
                        original.addEventListener('click', () => navigate({...entry, context: 'source-detail', title: original.textContent}));
                        body.append(original);
                    }
                    if (result.masterCandidate) {
                        const master = inspectorButton(dialog, 'display-master');
                        master.addEventListener('click', () => navigate({...entry, context: 'source-master-verify', title: master.textContent}));
                        body.append(master);
                    }
                    if (result.variants?.length) body.append(renderStorageTable(dialog, result.variants, true, true));
                    for (const link of result.sourceLinks || []) {
                        const action = document.createElement('button');
                        action.type = 'button';
                        action.className = 'ui-button ui-button--quiet';
                        action.textContent = link.context === 'source-gallery'
                            ? dialog.getAttribute('data-inspector-label-source') : link.name;
                        action.addEventListener('click', () => navigate(link.context === 'source-record'
                            ? {context: 'table-data', table: 'images', title: 'images', transient: true,
                                options: {filters: [{column: 'id', operator: '=', value: link.id}]}}
                            : {context: link.context, title: link.name, target: link.id}));
                        body.append(action);
                    }
                } else if (result.statistics && Object.keys(result.statistics).length) {
                    const count = document.createElement('button');
                    count.type = 'button';
                    count.className = 'ui-button ui-button--quiet';
                    count.dataset.storageInspectorContext = 'table-count';
                    count.dataset.storageInspectorTable = entry.table;
                    count.dataset.storageInspectorTitle = entry.title;
                    count.textContent = dialog.dataset.countLabel;
                    body.replaceChildren(renderStorageStatistics(dialog, result.statistics));
                    if (!result.metadataOnly) body.append(count);
                } else if (typeof result.count === 'string') {
                    body.replaceChildren(renderStorageStatistics(dialog, {exact: result.count}));
                } else {
                    empty.hidden = false;
                }
                if (result.diagnostics) {
                    body.append(renderInspectorDiagnostics(dialog, result.diagnostics, requestMs, new TextEncoder().encode(text).byteLength));
                }
                if (tabContext) {
                    body.prepend(renderInspectorTabs(dialog, entry, entry.tableTabs, context => {
                        if (entry.context === context || (entry.context === 'table-metadata' && context === 'table-statistics')) return;
                        entry.context = context;
                        if (!entry.transient) inspectorTabPreference(dialog, entry.table, context);
                        void show(entry);
                    }));
                }
                setupInspectorListPreviews(dialog, body, controller.signal);
                visibleEntry = entry;
                dialog.scrollTop = entry.scrollTop || 0;
                if (entry.focusKey) {
                    const control = [...body.querySelectorAll('[data-inspector-focus]')].find(
                        candidate => candidate.dataset.inspectorFocus === entry.focusKey,
                    );
                    control?.focus({preventScroll: true});
                }
            }
        } catch {
            if (request === controller && dialog.open) error.hidden = false;
        } finally {
            if (request === controller) {
                request = null;
                loading.hidden = true;
            }
        }
    }

    document.addEventListener('keydown', event => {
        if (event.repeat || !['Enter', ' '].includes(event.key)) return;
        const trigger = event.target;
        if (!(trigger instanceof HTMLElement) || !trigger.matches('[role="button"][data-storage-inspector-context]')) return;
        event.preventDefault();
        trigger.click();
    });
    document.addEventListener('click', event => {
        const trigger = event.target instanceof Element
            ? event.target.closest('[data-storage-inspector-context]')
            : null;
        if (!(trigger instanceof HTMLElement)) return;
        event.preventDefault();
        if (!dialog.open) {
            opener = trigger;
            dialog.showModal();
        }
        navigate({
            context: trigger.dataset.storageInspectorContext,
            table: trigger.dataset.storageInspectorTable,
            target: trigger.dataset.storageInspectorTarget,
            image: trigger.dataset.storageInspectorImage,
            title: trigger.dataset.storageInspectorTitle || trigger.textContent.trim(),
        });
    });

    /**
     * Add an ephemeral context to the bounded history.
     * @param {InspectorEntry} entry Admitted navigation request.
     * @returns {void}
     */
    function navigate(entry) {
        if (entry.context === 'table-data') entry.context = 'table-metadata';
        history.push(entry);
        if (history.length > MAX_HISTORY) history.shift();
        void show(entry);
    }

    back.addEventListener('click', () => {
        if (history.length < 2) return;
        history.pop();
        void show(history.at(-1));
    });
    const overlayKey = inspectorPreferenceKey(dialog, '$dialog');
    try {
        if (overlayKey && localStorage.getItem(overlayKey) === 'true') {
            dialog.dataset.expanded = 'true';
            expand.setAttribute('aria-pressed', 'true');
        }
    } catch {
        // Keep the default dialog geometry when preferences cannot be read.
    }
    expand.addEventListener('click', () => {
        const expanded = dialog.dataset.expanded !== 'true';
        dialog.dataset.expanded = String(expanded);
        expand.setAttribute('aria-pressed', String(expanded));
        try {
            if (overlayKey) localStorage.setItem(overlayKey, String(expanded));
        } catch {
            // In-memory fullscreen remains available.
        }
    });
    /**
     * Release request and navigation state and restore the original trigger.
     * @returns {void}
     */
    function reset() {
        viewController?.abort();
        viewController = null;
        visibleEntry = null;
        request = null;
        history.length = 0;
        title.textContent = '';
        body.replaceChildren();
        loading.hidden = true;
        error.hidden = true;
        empty.hidden = true;
        back.hidden = true;
        opener?.focus({preventScroll: true});
        opener = null;
    }

    /**
     * Dismiss the modal and synchronously release its opening.
     * @returns {void}
     */
    function close() {
        dialog.close();
        reset();
    }

    dialog.querySelector('[data-inspector-close]').addEventListener('click', close);
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        close();
    });
    dialog.addEventListener('close', () => {
        if (!dialog.open && opener !== null) reset();
    });
}


/**
 * Hover intent. Type: number. Units: milliseconds. Scope: one pointed thumbnail.
 * Consumers: inspector popover. Rationale: avoid loading previews for transient pointer crossings.
 * @type {number}
 */
const INSPECTOR_HOVER_DELAY = 250;

/**
 * Read one indexed variant through the inspector's existing read-only stream.
 * @param {HTMLDialogElement} dialog Authorized request endpoint and CSRF owner.
 * @param {string} image Exact indexed variant identity.
 * @param {AbortSignal} signal Request lifetime.
 * @returns {Promise<Blob>} Existing image bytes.
 */
async function fetchInspectorVariant(dialog, image, signal) {
    const response = await fetch(dialog.dataset.endpoint, {
        method: 'POST', credentials: 'same-origin', signal,
        body: new URLSearchParams({csrf_token: dialog.dataset.csrf, context: 'thumbnail-preview', image}),
    });
    if (!response.ok) throw new Error('Inspector variant unavailable');
    return response.blob();
}

/**
 * Load only visible thumbnails and keep one top-layer hover preview per view.
 * @param {HTMLDialogElement} dialog Current inspector workspace.
 * @param {HTMLElement} body Current context contents.
 * @param {AbortSignal} signal Context lifetime.
 * @returns {void}
 */
function setupInspectorListPreviews(dialog, body, signal) {
    const slots = body.querySelectorAll('[data-inspector-miniature][data-small]');
    if (!slots.length || typeof IntersectionObserver !== 'function') return;
    const visible = new Set();
    const urls = new Map();
    const attempted = new Set();
    const popup = document.createElement('div');
    popup.className = 'ui-surface ui-surface--elevated';
    popup.setAttribute('popover', 'manual');
    popup.setAttribute('data-inspector-hover-preview', '');
    popup.setAttribute('aria-hidden', 'true');
    const larger = document.createElement('img');
    larger.alt = '';
    popup.append(larger);
    if (typeof popup.showPopover === 'function') body.append(popup);
    let loading = false;
    let timer;
    let hoverRequest;
    let hoverUrl;

    /**
     * Release one visible thumbnail and restore its neutral image icon.
     * @param {HTMLElement} slot Reserved image box.
     * @returns {void}
     */
    function release(slot) {
        const image = slot.querySelector('img');
        image.hidden = true;
        image.removeAttribute('src');
        if (urls.has(slot)) URL.revokeObjectURL(urls.get(slot));
        urls.delete(slot);
    }

    /**
     * Drain visible thumbnail requests sequentially for this view.
     * @returns {Promise<void>} Resolves when the current visible queue drains.
     */
    async function loadVisible() {
        if (loading) return;
        loading = true;
        try {
            for (const slot of visible) {
                if (signal.aborted) return;
                if (attempted.has(slot)) continue;
                attempted.add(slot);
                try {
                    const blob = await fetchInspectorVariant(dialog, slot.dataset.small, signal);
                    if (signal.aborted || !visible.has(slot)) continue;
                    const image = slot.querySelector('img');
                    const url = URL.createObjectURL(blob);
                    urls.set(slot, url);
                    image.src = url;
                    await image.decode();
                    if (!signal.aborted && urls.get(slot) === url) image.hidden = false;
                } catch {
                    release(slot);
                }
            }
        } finally {
            loading = false;
        }
    }

    const observer = new IntersectionObserver(records => {
        for (const {target, isIntersecting} of records) {
            if (isIntersecting) visible.add(target);
            else {
                visible.delete(target);
                attempted.delete(target);
                release(target);
            }
        }
        void loadVisible();
    }, {root: dialog});

    /**
     * Cancel pending hover work and clear the associated temporary resource.
     * @returns {void}
     */
    function closeHover() {
        clearTimeout(timer);
        hoverRequest?.abort();
        hoverRequest = null;
        if (popup.matches(':popover-open')) popup.hidePopover();
        larger.removeAttribute('src');
        if (hoverUrl) URL.revokeObjectURL(hoverUrl);
        hoverUrl = null;
    }

    /**
     * Display the selected variant beside its anchor after loading it on demand.
     * @param {HTMLElement} slot Image box being pointed at.
     * @returns {Promise<void>} Resolves after placement or cancellation.
     */
    async function showHover(slot) {
        const request = new AbortController();
        hoverRequest = request;
        try {
            const miniature = urls.get(slot);
            if (miniature && slot.dataset.small === slot.dataset.large) {
                larger.src = miniature;
            } else {
                try {
                    const blob = await fetchInspectorVariant(dialog, slot.dataset.large, request.signal);
                    if (request.signal.aborted || signal.aborted) return;
                    hoverUrl = URL.createObjectURL(blob);
                    larger.src = hoverUrl;
                } catch (error) {
                    if (!miniature || request.signal.aborted) throw error;
                    larger.src = miniature;
                }
            }
            await larger.decode();
            if (request.signal.aborted || signal.aborted || !dialog.open) return;
            popup.showPopover();
            const anchor = slot.getBoundingClientRect();
            const bounds = popup.getBoundingClientRect();
            const viewport = document.documentElement;
            const margin = parseFloat(getComputedStyle(popup).paddingInlineStart) || 0;
            const left = Math.max(margin, Math.min(anchor.left, viewport.clientWidth - bounds.width - margin));
            const below = anchor.bottom + margin;
            const top = below + bounds.height <= viewport.clientHeight - margin ? below
                : Math.max(margin, anchor.top - bounds.height - margin);
            popup.style.left = left + 'px';
            popup.style.top = top + 'px';
        } catch {
            if (hoverRequest === request) closeHover();
        }
    }

    for (const slot of slots) {
        observer.observe(slot);
        if (!popup.isConnected) continue;
        slot.addEventListener('pointerenter', event => {
            if (event.pointerType === 'touch') return;
            closeHover();
            timer = setTimeout(() => void showHover(slot), INSPECTOR_HOVER_DELAY);
        }, {signal});
        slot.addEventListener('pointerleave', closeHover, {signal});
    }
    dialog.addEventListener('scroll', closeHover, {capture: true, signal});
    window.addEventListener('resize', closeHover, {signal});
    signal.addEventListener('abort', () => {
        observer.disconnect();
        closeHover();
        for (const slot of urls.keys()) release(slot);
        visible.clear();
    }, {once: true});
}

/**
 * Present bounded storage estimates in the standard UI table.
 * @param {HTMLDialogElement} dialog Shell with localized column labels.
 * @param {{name:string, size:string, inspectable?:boolean, id?:string, context?:string,preview?:{small:string,large:string}|null}[]} rows Prepared metadata estimates.
 * @param {boolean} source Whether these are indexed source files.
 * @param {boolean} thumbnails Whether the rows represent indexed thumbnail variants.
 * @param {boolean} [estimated] Whether the amount is an estimated row count.
 * @param {boolean} [masters] Whether these rows are candidates for an explicit master check.
 * @returns {HTMLTableElement} Navigable storage estimates.
 */
function renderStorageTable(dialog, rows, source, thumbnails, estimated = false, masters = false) {
    const table = document.createElement('table');
    table.className = 'ui-table';
    table.createCaption().textContent = source
        ? dialog.getAttribute(thumbnails ? 'data-inspector-label-thumbnails' : 'data-inspector-label-source')
        : dialog.dataset.tableCaption;
    const headings = table.createTHead().insertRow();
    for (const label of [source ? dialog.getAttribute(thumbnails ? 'data-inspector-label-variant' : 'data-inspector-label-source-column') : dialog.dataset.tableLabel, estimated ? dialog.dataset.statRows : dialog.dataset.sizeLabel]) {
        const heading = document.createElement('th');
        heading.className = 'ui-table__heading';
        heading.scope = 'col';
        heading.textContent = label;
        headings.append(heading);
    }
    const body = table.createTBody();
    for (const {name, size, inspectable, id, context, preview} of rows) {
        const row = body.insertRow();
        row.className = 'ui-table__row';
        const cell = row.insertCell();
        if (inspectable || context) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ui-button ui-button--quiet';
            button.dataset.storageInspectorContext = context || (source ? (masters ? 'source-master-verify' : 'source-detail') : 'table-metadata');
            if (context?.startsWith('table-')) button.dataset.storageInspectorTable = name;
            else if (context === 'thumbnail-detail') button.dataset.storageInspectorImage = id;
            else if (context) button.dataset.storageInspectorTarget = id;
            else if (source) button.dataset.storageInspectorImage = id;
            else button.dataset.storageInspectorTable = name;
            button.textContent = name;
            if (source && !thumbnails && !masters && !context) {
                const miniature = document.createElement('span');
                button.setAttribute('data-inspector-photo', '');
                miniature.setAttribute('data-inspector-miniature', '');
                miniature.setAttribute('aria-hidden', 'true');
                miniature.append(dialog.querySelector('[data-inspector-icon="photo"]').content.cloneNode(true));
                if (preview) {
                    const image = document.createElement('img');
                    image.alt = '';
                    image.hidden = true;
                    miniature.dataset.small = preview.small;
                    miniature.dataset.large = preview.large;
                    miniature.append(image);
                }
                button.prepend(miniature);
            }
            button.dataset.inspectorFocus = (context || 'detail') + ':' + (id || name);
            if (masters) button.title = dialog.getAttribute('data-inspector-label-master-verify');
            cell.append(button);
        } else {
            cell.textContent = name;
        }
        const amount = row.insertCell();
        if (source) amount.setAttribute('data-inspector-amount', '');
        amount.textContent = size;
    }
    return table;
}


/**
 * Present the permitted table statistics as a vertical key-value table.
 * @param {HTMLDialogElement} dialog Shell with localized field names.
 * @param {Record<string, string>} statistics Prepared table metadata.
 * @param {{galleryUrl?:string,galleryEditUrl?:string,attachmentUrl?:string,sourceEditUrl?:string}} [targets] Server-generated external destinations.
 * @param {InspectorEntry} [entry] Current admitted media identity.
 * @param {string} [stream] Admitted same-file media stream.
 * @param {DocumentFragment} [preview] Inline preview and comparison controls.
 * @returns {HTMLTableElement} Statistics with any admitted external gallery link.
 */
function renderStorageStatistics(dialog, statistics, targets = {}, entry, stream, preview) {
    const table = document.createElement('table');
    table.className = 'ui-table';
    table.setAttribute('data-inspector-metadata', '');
    const body = table.createTBody();
    for (const [field, value] of Object.entries(statistics)) {
        const label = dialog.getAttribute('data-stat-' + field);
        if (!label) continue;
        const row = body.insertRow();
        row.className = 'ui-table__row';
        const heading = document.createElement('th');
        heading.scope = 'row';
        heading.className = 'ui-table__row-heading';
        heading.textContent = label;
        row.append(heading);
        const cell = row.insertCell();
        const gallery = field === 'gallery';
        const filename = field === (statistics.name ? 'name' : 'path');
        const open = gallery ? targets.galleryUrl : (filename ? targets.attachmentUrl : undefined);
        const edit = gallery ? targets.galleryEditUrl : (filename ? targets.sourceEditUrl : undefined);
        const actions = document.createElement('span');
        actions.setAttribute('data-inspector-actions', '');
        const compare = filename ? preview?.querySelector('[data-inspector-compare]') : null;
        compare?.remove();
        if (filename && preview) actions.append(preview);
        if (open) {
            const name = inspectorExternalLink(dialog, open, 'open-external', value, true);
            name.setAttribute('data-inspector-value', '');
            cell.append(name);
            actions.append(inspectorExternalLink(dialog, open, 'open-external', value, false));
        } else if (filename && stream && entry) {
            const name = inspectorButton(dialog, 'open-external');
            name.textContent = value;
            name.title = dialog.getAttribute('data-inspector-label-open-external');
            name.dataset.inspectorFocus = 'open-name:' + value;
            name.addEventListener('click', () => submitInspectorMedia(dialog, entry, stream));
            name.setAttribute('data-inspector-value', '');
            cell.append(name);
            const button = inspectorMediaButton(dialog, 'open-external', value);
            button.addEventListener('click', () => submitInspectorMedia(dialog, entry, stream));
            actions.append(button);
        } else {
            cell.append(document.createTextNode(value));
        }
        if (edit) actions.append(inspectorExternalLink(dialog, edit, 'edit-external', value, false));
        if (compare) actions.append(compare);
        if (actions.childElementCount) cell.append(actions);
    }
    return table;
}

/**
 * Render a labelled external link without allowing the new tab to control the overlay.
 * @param {HTMLDialogElement} dialog Shared Storage inspector.
 * @param {string} url Server-generated target.
 * @param {string} action Known external action label and icon.
 * @param {string} name Exact object name.
 * @param {boolean} showName Whether the object name is part of the link.
 * @returns {HTMLAnchorElement} Action link to the new tab.
 */
function inspectorExternalLink(dialog, url, action, name, showName) {
    const link = document.createElement('a');
    link.className = showName ? 'ui-button ui-button--quiet' : 'ui-button ui-button--quiet ui-button--icon';
    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    const label = dialog.getAttribute('data-inspector-label-' + action);
    link.title = label;
    link.setAttribute('aria-label', label + ' · ' + name);
    if (showName) link.textContent = name + ' ';
    if (!showName) link.append(dialog.querySelector('[data-inspector-icon="' + action + '"]').content.cloneNode(true));
    return link;
}

/**
 * Open an exact existing media file in a new tab using its authenticated POST contract.
 * @param {HTMLDialogElement} dialog Shared Storage inspector.
 * @param {InspectorEntry} entry Current exact media identity.
 * @param {string} context Admitted media stream context.
 * @returns {void}
 */
function submitInspectorMedia(dialog, entry, context) {
    const form = document.createElement('form');
    form.action = dialog.dataset.endpoint;
    form.method = 'POST';
    form.target = '_blank';
    form.rel = 'noopener noreferrer';
    form.hidden = true;
    for (const [name, value] of Object.entries({
        context, external: '1', csrf_token: dialog.dataset.csrf,
        ...(entry.image ? {image: entry.image} : {}), ...(entry.target ? {target: entry.target} : {}),
    })) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.append(input);
    }
    document.body.append(form);
    form.submit();
    form.remove();
}

/**
 * @typedef {{context:string,title:string,table?:string,image?:string,target?:string,options?:InspectorGridOptions,record?:Record<string,string|null>,transient?:boolean,scrollTop?:number,focusKey?:string,selected?:string,tableTabs?:{data:boolean,definition:boolean,statistics:boolean},compareMedia?:{context:string,image:string,title:string}}} InspectorEntry Ephemeral navigation context.
 */

/**
 * @typedef {{
 *   page?:number, pageSize?:number,
 *   sort?:{column:string,direction:string}[],
 *   filters?:{column:string,operator:string,value:string}[], columns?:string[], widths?:Record<string,number>
 * }} InspectorGridOptions Validated server-side grid options.
 */

/**
 * Encode structured grid options as form fields for the existing POST boundary.
 * @param {InspectorGridOptions|undefined} options Active grid controls.
 * @param {Record<string, string>} context Required request context fields.
 * @returns {URLSearchParams} Encoded form body.
 */
function inspectorRequestParameters(options, context) {
    const params = new URLSearchParams(context);
    if (!options) return params;
    for (const key of ['page', 'pageSize']) {
        if (options[key] !== undefined) params.set(key, String(options[key]));
    }
    for (const key of ['sort', 'filters']) {
        options[key]?.forEach((term, index) => {
            for (const [field, value] of Object.entries(term)) {
                params.set(`${key}[${index}][${field}]`, value);
            }
        });
    }
    return params;
}

/**
 * Create a localized quiet action from the shared button family.
 * @param {HTMLDialogElement} dialog Shell containing localized labels.
 * @param {string} action Label identifier.
 * @returns {HTMLButtonElement} Native action button.
 */
function inspectorButton(dialog, action) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'ui-button ui-button--quiet';
    button.textContent = dialog.getAttribute('data-inspector-label-' + action);
    button.dataset.inspectorFocus = action;
    return button;
}

/**
 * Render one projected page and its native controls.
 * @param {HTMLDialogElement} dialog Shell containing localized labels.
 * @param {{columns:string[],fieldTypes?:Record<string,string>,rows:Record<string,string|null>[],page:number,pageSize:number,hasNext:boolean,limited?:boolean}} grid Current page and browse bounds.
 * @param {InspectorGridOptions} options Current filter and sort state.
 * @param {function(InspectorGridOptions, boolean=):void} reload Apply options and optionally request a replacement page.
 * @param {InspectorEntry} entry Current table entry.
 * @param {function(InspectorEntry):void} navigate Open an ephemeral related context.
 * @param {AbortSignal} signal Current dialog context lifecycle.
 * @returns {DocumentFragment} Rendered data-grid controls and body.
 */
function renderInspectorGrid(dialog, grid, options, reload, entry, navigate, signal) {
    const tableName = entry.table;
    const result = document.createDocumentFragment();
    const form = document.createElement('form');
    const column = document.createElement('select');
    column.setAttribute('aria-label', dialog.getAttribute('data-inspector-label-filter'));
    column.dataset.inspectorFocus = 'filter-column';
    for (const name of grid.columns) column.add(new Option(name, name));
    const operator = document.createElement('select');
    operator.setAttribute('aria-label', dialog.getAttribute('data-inspector-label-operator'));
    const value = document.createElement('input');
    value.type = 'text';
    value.setAttribute('aria-label', dialog.getAttribute('data-inspector-label-value'));
    value.dataset.inspectorFocus = 'filter-value';

    /**
     * Match native input constraints to the currently selected field and operator.
     * @returns {void}
     */
    function syncValue() {
        const noValue = ['null', 'not-null'].includes(operator.value);
        const type = grid.fieldTypes?.[column.value] || 'integer';
        value.disabled = noValue;
        value.required = !noValue && !['text', 'enum'].includes(type);
        value.type = type === 'datetime' ? 'datetime-local' : 'text';
        value.inputMode = type === 'integer' ? 'numeric' : 'text';
        value.pattern = type === 'integer' ? '-?[0-9]+' : '.*';
    }

    /**
     * Offer only comparisons supported by the selected projection.
     * @returns {void}
     */
    function syncOperators() {
        const type = grid.fieldTypes?.[column.value] || 'integer';
        const symbols = ['text', 'enum'].includes(type)
            ? ['=', '<>', 'contains', 'starts']
            : ['=', '<', '>', '<=', '>=', '<>'];
        operator.replaceChildren(...[...symbols, 'null', 'not-null'].map(symbol =>
            new Option(dialog.getAttribute('data-inspector-label-' + symbol) || symbol, symbol)));
        syncValue();
    }

    column.addEventListener('change', () => {
        value.value = '';
        syncOperators();
    });
    operator.addEventListener('change', syncValue);
    syncOperators();
    const filters = options.filters || [];
    const apply = inspectorButton(dialog, 'add-filter');
    apply.type = 'submit';
    apply.disabled = filters.length >= MAX_FILTERS;
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (filters.length >= MAX_FILTERS) return;
        let literal = value.disabled ? '' : value.value;
        if (!value.disabled && value.type === 'datetime-local') {
            literal = literal.replace('T', ' ');
            if (literal.split(':').length === 2) literal += ':00';
        }
        reload({...options, page: 1, filters: [...filters, {column: column.value, operator: operator.value, value: literal}]});
    });
    const clear = inspectorButton(dialog, 'clear');
    clear.disabled = !filters.length;
    clear.addEventListener('click', () => reload({...options, page: 1, filters: []}));
    const refresh = inspectorButton(dialog, 'refresh');
    refresh.addEventListener('click', () => reload(options));
    const reset = inspectorButton(dialog, 'reset');
    reset.addEventListener('click', () => reload({}));
    form.append(column, operator, value, apply, clear, refresh, reset);
    for (const [index, condition] of filters.entries()) {
        const remove = inspectorButton(dialog, 'remove-filter');
        remove.textContent = `${condition.column} ${condition.operator} ${condition.value} ×`;
        const label = dialog.getAttribute('data-inspector-label-remove-filter');
        remove.setAttribute('aria-label', label + ': ' + remove.textContent);
        remove.title = label;
        remove.addEventListener('click', () => reload({
            ...options, page: 1, filters: filters.filter((_, position) => position !== index),
        }));
        form.append(remove);
    }
    result.append(form, renderInspectorPresets(dialog, tableName, options, reload, grid.fieldTypes || {}));

    const columnControls = document.createElement('details');
    columnControls.className = 'ui-disclosure ui-disclosure--flat';
    columnControls.setAttribute('data-inspector-columns', '');
    const columnSummary = document.createElement('summary');
    columnSummary.className = 'ui-disclosure__summary';
    columnSummary.textContent = dialog.getAttribute('data-inspector-label-columns');
    columnControls.append(columnSummary);
    const selected = options.columns?.filter(name => grid.columns.includes(name));
    const visible = selected?.length ? selected : grid.columns;
    const [minimum, defaultWidth, maximum] = COLUMN_WIDTHS;
    const move = (source, destination) => {
        if (source < 0 || destination < 0 || destination >= visible.length || source === destination) return;
        const columns = [...visible];
        const [item] = columns.splice(source, 1);
        columns.splice(destination, 0, item);
        reload({...options, columns}, false);
    };
    for (const name of [...visible, ...grid.columns.filter(name => !visible.includes(name))]) {
        const controls = document.createElement('div');
        const label = document.createElement('label');
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.dataset.inspectorColumn = name;
        checkbox.checked = visible.includes(name);
        checkbox.disabled = checkbox.checked && visible.length === 1;
        checkbox.addEventListener('change', () => {
            const columns = checkbox.checked ? [...visible, name] : visible.filter(item => item !== name);
            const nextOptions = {...options, columns};
            reload(nextOptions, false);
        });
        label.append(checkbox, name);
        controls.append(label);
        const index = visible.indexOf(name);
        if (index >= 0) {
            for (const [direction, offset, symbol] of [['move-earlier', -1, '←'], ['move-later', 1, '→']]) {
                const button = inspectorButton(dialog, direction);
                button.disabled = index + offset < 0 || index + offset >= visible.length;
                button.title = button.textContent + ': ' + name;
                button.setAttribute('aria-label', button.title);
                button.textContent = symbol;
                button.addEventListener('click', () => move(index, index + offset));
                controls.append(button);
            }
            const width = document.createElement('input');
            width.type = 'range';
            width.min = String(minimum);
            width.max = String(maximum);
            width.value = String(options.widths?.[name] ?? defaultWidth);
            width.title = dialog.getAttribute('data-inspector-label-column-width') + ': ' + name;
            width.setAttribute('aria-label', width.title);
            width.addEventListener('change', () => reload({
                ...options, widths: {...options.widths, [name]: Number(width.value)},
            }, false));
            controls.append(width);
        }
        columnControls.append(controls);
    }
    result.append(columnControls);
    const table = document.createElement('table');
    table.className = 'ui-table';
    if (options.widths && Object.keys(options.widths).length) {
        const group = document.createElement('colgroup');
        let total = 0;
        for (const name of visible) {
            const col = document.createElement('col');
            const width = options.widths[name] ?? defaultWidth;
            col.style.width = width + 'px';
            total += width;
            group.append(col);
        }
        table.style.width = total + 'px';
        table.style.tableLayout = 'fixed';
        table.append(group);
    } else {
        table.setAttribute('data-inspector-grid-auto', '');
    }
    const headings = table.createTHead().insertRow();
    let dragged = null;
    for (const name of visible) {
        const heading = document.createElement('th');
        heading.scope = 'col';
        heading.className = 'ui-table__heading';
        heading.draggable = true;
        heading.addEventListener('dragstart', event => {
            dragged = name;
            event.dataTransfer?.setData('text/plain', name);
        });
        heading.addEventListener('dragend', () => { dragged = null; });
        heading.addEventListener('dragover', event => {
            if (dragged !== null) event.preventDefault();
        });
        heading.addEventListener('drop', event => {
            if (dragged === null) return;
            event.preventDefault();
            move(visible.indexOf(dragged), visible.indexOf(name));
            dragged = null;
        });
        const sort = options.sort || [];
        const term = sort.find(item => item.column === name);
        if (term) heading.setAttribute('aria-sort', term.direction === 'ASC' ? 'ascending' : 'descending');
        const action = document.createElement('button');
        action.type = 'button';
        action.className = 'ui-button ui-button--quiet';
        action.textContent = name;
        action.dataset.inspectorFocus = 'sort-' + name;
        action.addEventListener('click', event => {
            const direction = term?.direction === 'ASC' ? 'DESC' : 'ASC';
            const terms = event.shiftKey ? sort.filter(item => item.column !== name) : [];
            if (terms.length < MAX_SORTS) reload({...options, sort: [...terms, {column: name, direction}], page: 1});
        });
        heading.append(action);
        headings.append(heading);
    }

    const detail = document.createElement('section');
    const body = table.createTBody();
    for (const record of grid.rows) {
        const row = body.insertRow();
        row.className = 'ui-table__row';
        for (const [index, name] of visible.entries()) {
            const cell = row.insertCell();
            const valueText = record[name] ?? 'NULL';
            if (index !== 0) {
                cell.textContent = valueText;
                continue;
            }
            const open = document.createElement('button');
            open.type = 'button';
            open.className = 'ui-button ui-button--quiet';
            open.textContent = valueText;
            const identity = JSON.stringify((grid.keyColumns || grid.columns.slice(0, 1)).map(field => record[field]));
            if (entry.selected === identity) detail.replaceChildren(renderInspectorRecord(dialog, record, tableName, navigate));
            open.dataset.inspectorFocus = 'record-' + identity;
            open.addEventListener('click', () => {
                entry.selected = identity;
                detail.replaceChildren(renderInspectorRecord(dialog, record, tableName, navigate));
                detail.querySelector('button').focus();
            });
            cell.append(open);
        }
    }
    if (!grid.rows.length) {
        const message = body.insertRow().insertCell();
        message.colSpan = visible.length;
        message.textContent = dialog.querySelector('[data-inspector-empty]').textContent;
    }
    const scroll = document.createElement('div');
    scroll.className = 'admin-storage-inspector-scroll';
    scroll.append(table);
    result.append(scroll);

    const previous = inspectorButton(dialog, 'prev');
    previous.disabled = grid.page <= 1;
    previous.addEventListener('click', () => reload({...options, page: grid.page - 1}));
    const next = inspectorButton(dialog, 'next');
    next.disabled = !grid.hasNext;
    next.addEventListener('click', () => reload({...options, page: grid.page + 1}));
    const pageSize = document.createElement('select');
    pageSize.setAttribute('aria-label', dialog.getAttribute('data-inspector-label-page-size'));
    for (const size of PAGE_SIZES) pageSize.add(new Option(String(size), String(size)));
    pageSize.value = String(grid.pageSize);
    pageSize.addEventListener('change', () => reload({...options, page: 1, pageSize: Number(pageSize.value)}));
    result.append(previous, String(grid.page), next, pageSize);
    if (grid.limited) {
        const limit = document.createElement('span');
        limit.className = 'ui-feedback';
        limit.dataset.uiState = 'info';
        limit.textContent = dialog.getAttribute('data-inspector-label-browse-limited');
        result.append(limit);
    }
    if (grid.rows.length) {
        for (const format of ['csv', 'json']) {
            const download = inspectorButton(dialog, 'export-' + format);
            download.title = download.textContent;
            download.setAttribute('aria-label', download.textContent);
            download.textContent = format.toUpperCase();
            download.addEventListener('click', () => exportInspectorPage(visible, grid.rows, format));
            result.append(download);
        }
    }
    if (tableName) {
        result.append(renderInspectorExport(dialog, tableName, visible, options, grid, signal));
    }
    result.append(detail);
    return result;
}


/**
 * Present only fields already permitted in the current record projection.
 * @param {HTMLDialogElement} dialog Shell containing localized actions.
 * @param {Record<string, string|null>} record Current projected record.
 * @param {string|undefined} tableName Exact projected table.
 * @param {function(InspectorEntry):void} navigate Open an ephemeral related context.
 * @returns {DocumentFragment} Vertical record and copy action.
 */
function renderInspectorRecord(dialog, record, tableName, navigate) {
    const fragment = document.createDocumentFragment();
    const copy = inspectorButton(dialog, 'copy-record');
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(JSON.stringify(record, null, 2));
        } catch {
            dialog.querySelector('[data-inspector-error]').hidden = false;
        }
    });
    const table = document.createElement('table');
    table.className = 'ui-table';
    const body = table.createTBody();
    for (const [field, value] of Object.entries(record)) {
        const row = body.insertRow();
        row.className = 'ui-table__row';
        const heading = document.createElement('th');
        heading.scope = 'row';
        heading.className = 'ui-table__row-heading';
        heading.textContent = field;
        row.append(heading);
        row.insertCell().textContent = value ?? 'NULL';
    }
    fragment.append(copy);
    for (const direction of ['forward', 'reverse']) {
        const action = inspectorButton(dialog, direction);
        action.addEventListener('click', () => navigate({
            context: 'table-' + direction, table: tableName, title: action.textContent, record,
        }));
        fragment.append(action);
    }
    fragment.append(table);
    return fragment;
}


/**
 * Make the three table views accessible within the existing dialog context.
 * @param {HTMLDialogElement} dialog Shell containing localized tab names.
 * @param {{context:string,table:string|undefined}} entry Current table view.
 * @param {{data:boolean,definition:boolean,statistics:boolean}} available Server-admitted table views.
 * @param {function(string):void} select Activate the selected table view.
 * @returns {HTMLElement} Shared tab navigation.
 */
function renderInspectorTabs(dialog, entry, available, select) {
    const nav = document.createElement('nav');
    nav.className = 'ui-tabs ui-tabs--nested';
    nav.setAttribute('aria-label', entry.table);
    const list = document.createElement('div');
    list.className = 'ui-tabs__list';
    for (const name of ['data', 'definition', 'statistics']) {
        const button = inspectorButton(dialog, name);
        button.className = 'ui-tabs__item';
        const context = 'table-' + name;
        button.disabled = available[name] !== true;
        if (button.disabled) button.title = dialog.getAttribute('data-inspector-label-tab-unavailable');
        if (!button.disabled && (context === entry.context || (name === 'statistics' && entry.context === 'table-metadata'))) {
            button.setAttribute('aria-current', 'page');
        }
        button.addEventListener('click', () => select(context));
        list.append(button);
    }
    nav.append(list);
    return nav;
}

/**
 * Present live table metadata. SQL field names retain their database spelling.
 * @param {HTMLDialogElement} dialog Shell with localized section headings.
 * @param {Record<string, Record<string,string|number|null>[]>} sections Admitted definition sections.
 * @param {string|null} ddl Complete admitted CREATE TABLE text, when available.
 * @returns {DocumentFragment} Structured schema metadata tables.
 */
function renderInspectorDefinition(dialog, sections, ddl) {
    const fragment = document.createDocumentFragment();
    for (const [section, records] of Object.entries(sections)) {
        if (!records.length) continue;
        const table = document.createElement('table');
        table.className = 'ui-table';
        table.createCaption().textContent = dialog.getAttribute('data-inspector-label-' + section);
        const columns = Object.keys(records[0]);
        const header = table.createTHead().insertRow();
        for (const name of columns) {
            const heading = document.createElement('th');
            heading.className = 'ui-table__heading';
            heading.scope = 'col';
            heading.textContent = name;
            header.append(heading);
        }
        const body = table.createTBody();
        for (const record of records) {
            const row = body.insertRow();
            row.className = 'ui-table__row';
            for (const name of columns) {
                row.insertCell().textContent = record[name] === undefined ? '—' : (record[name] ?? 'NULL');
            }
        }
        fragment.append(table);
    }
    if (ddl) {
        const copy = inspectorButton(dialog, 'copy-ddl');
        copy.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(ddl);
            } catch {
                dialog.querySelector('[data-inspector-error]').hidden = false;
            }
        });
        const source = document.createElement('pre');
        source.textContent = ddl;
        fragment.append(copy, source);
    }
    return fragment;
}


/**
 * Provide explicit thumbnail actions without dispatching a generation route.
 * @param {HTMLDialogElement} dialog Shell containing localized actions.
 * @param {InspectorEntry} entry Admitted thumbnail context.
 * @param {string} image Original image identity.
 * @param {function(InspectorEntry):void} navigate Open an entry in the shared history.
 * @returns {DocumentFragment} Local verification and original controls.
 */
function renderInspectorThumbnailActions(dialog, entry, image, navigate) {
    const fragment = document.createDocumentFragment();
    const original = inspectorButton(dialog, 'original');
    original.addEventListener('click', () => navigate({context: 'source-detail', image, title: original.textContent}));
    const verify = inspectorButton(dialog, 'verify');
    verify.addEventListener('click', () => navigate({...entry, context: 'thumbnail-verify'}));
    fragment.append(original, verify);
    return fragment;
}

/**
 * Offer an explicit same-file preview and any available comparison.
 * @param {HTMLDialogElement} dialog Shared Storage inspector.
 * @param {InspectorEntry} entry Current object's exact identity.
 * @param {string} context Admitted media stream context.
 * @param {function(InspectorEntry):void} navigate Add a local history entry.
 * @param {{context:string,image:string,title:string}} [compareMedia] Explicit labelled comparison target.
 * @returns {DocumentFragment} Local preview and available comparison actions.
 */
function renderInspectorMediaActions(dialog, entry, context, navigate, compareMedia) {
    const fragment = document.createDocumentFragment();
    const button = inspectorMediaButton(dialog, 'preview', entry.title);
    button.addEventListener('click', () => navigate({...entry, context}));
    fragment.append(button);
    if (compareMedia) {
        const compare = inspectorButton(dialog, 'compare');
        compare.setAttribute('data-inspector-compare', '');
        compare.textContent += ' · ' + compareMedia.title;
        compare.addEventListener('click', () => navigate({...entry, context, compareMedia}));
        fragment.append(compare);
    }
    return fragment;
}

/**
 * Create a shared media icon action with a localized command and object label.
 * @param {HTMLDialogElement} dialog Shared Storage inspector.
 * @param {string} action Known media action.
 * @param {string} title Exact object caption.
 * @returns {HTMLButtonElement} Labelled preview or external action.
 */
function inspectorMediaButton(dialog, action, title) {
    const button = inspectorButton(dialog, action);
    const label = button.textContent + ' · ' + title;
    button.classList.add('ui-button--icon');
    button.title = label;
    button.setAttribute('aria-label', label);
    button.dataset.inspectorFocus = action + ':' + title;
    button.replaceChildren(dialog.querySelector('[data-inspector-icon="' + action + '"]').content.cloneNode(true));
    return button;
}

/**
 * Present one independently verified stream and release its URL with the view.
 * @param {Response} response Authenticated media response.
 * @param {string} label Original or exact variant label.
 * @param {AbortSignal} signal Lifetime of the active view.
 * @returns {Promise<HTMLElement>} Captioned image owned by the active view.
 */
async function renderInspectorPreview(response, label, signal) {
    if (!response.ok) throw new Error('Inspector preview unavailable');
    const blob = await response.blob();
    if (signal.aborted) throw new Error('Inspector preview cancelled');
    const source = URL.createObjectURL(blob);
    signal.addEventListener('abort', () => URL.revokeObjectURL(source), {once: true});
    const figure = document.createElement('figure');
    const image = document.createElement('img');
    image.alt = label;
    image.style.maxWidth = '100%';
    image.src = source;
    const caption = document.createElement('figcaption');
    caption.textContent = label;
    figure.append(image, caption);
    await image.decode();
    return figure;
}

/**
 * Present numeric operation metrics on demand without obtaining new measurements.
 * @param {HTMLDialogElement} dialog Shell with localized metric names.
 * @param {{queries:number,sqlMs:number,serverMs:number,rows:number}} metrics Server-side measurements.
 * @param {number} requestMs Client elapsed time through completion of the response body.
 * @param {number} bytes UTF-8 bytes in the decoded response.
 * @returns {HTMLDetailsElement} Closed diagnostics disclosure.
 */
function renderInspectorDiagnostics(dialog, metrics, requestMs, bytes) {
    const details = document.createElement('details');
    details.className = 'ui-disclosure ui-disclosure--flat';
    const heading = document.createElement('summary');
    heading.className = 'ui-disclosure__summary';
    heading.textContent = dialog.getAttribute('data-inspector-label-diagnostics');
    const data = document.createElement('dl');
    for (const [label, value] of [
        ['sql-time', metrics.sqlMs.toFixed(1) + ' ms'],
        ['server-time', metrics.serverMs.toFixed(1) + ' ms'],
        ['request-time', requestMs.toFixed(1) + ' ms'],
        ['query-count', metrics.queries],
        ['returned-rows', metrics.rows],
        ['response-bytes', bytes],
    ]) {
        const name = document.createElement('dt');
        name.textContent = dialog.getAttribute('data-inspector-label-' + label);
        const amount = document.createElement('dd');
        amount.textContent = String(value);
        data.append(name, amount);
    }
    details.append(heading, data);
    return details;
}

/**
 * Export the filtered result independently through the authorized endpoint.
 * @param {HTMLDialogElement} dialog Shell containing localized labels and endpoint.
 * @param {string} table Exact inspected table.
 * @param {string[]} columns Ordered visible fields.
 * @param {InspectorGridOptions} options Current filter and sort state.
 * @param {{columns:string[],rows:Record<string,string|null>[]}} grid Current approved page.
 * @param {AbortSignal} signal Current dialog context lifecycle.
 * @returns {HTMLDetailsElement} Export disclosure.
 */
function renderInspectorExport(dialog, table, columns, options, grid, signal) {
    const disclosure = document.createElement('details');
    disclosure.className = 'ui-disclosure ui-disclosure--flat';
    const summary = document.createElement('summary');
    summary.className = 'ui-disclosure__summary';
    summary.textContent = dialog.getAttribute('data-inspector-label-export-filtered');
    const label = document.createElement('label');
    const all = document.createElement('input');
    all.type = 'checkbox';
    label.append(all, dialog.getAttribute('data-inspector-label-export-all-columns'));
    const scope = document.createElement('select');
    scope.setAttribute('aria-label', summary.textContent);
    scope.add(new Option(dialog.getAttribute('data-inspector-label-export-filtered'), 'filtered'));
    scope.add(new Option(dialog.getAttribute('data-inspector-label-export-page'), 'page'));
    disclosure.append(summary, scope, label);
    const status = document.createElement('span');
    status.className = 'ui-feedback';
    status.dataset.uiState = 'info';
    status.setAttribute('role', 'status');
    for (const format of ['csv', 'json']) {
        const action = inspectorButton(dialog, 'export-filtered');
        action.textContent = format.toUpperCase();
        action.addEventListener('click', async () => {
            if (scope.value === 'page') {
                exportInspectorPage(all.checked ? grid.columns : columns, grid.rows, format);
                return;
            }
            action.disabled = true;
            status.textContent = '';
            const request = inspectorRequestParameters(options, {
                csrf_token: dialog.dataset.csrf, context: 'table-export', table, format,
            });
            if (!all.checked) for (const name of columns) request.append('columns[]', name);
            try {
                const response = await fetch(dialog.dataset.endpoint, {method: 'POST', credentials: 'same-origin', body: request, signal});
                if (!response.ok) throw new Error('Inspector export failed');
                const limited = response.headers.get('X-Storage-Export-Limited') === '1';
                const content = await response.blob();
                if (signal.aborted || !status.isConnected) return;
                if (limited) status.textContent = dialog.getAttribute('data-inspector-label-export-limited');
                downloadInspectorBlob(content, (limited ? 'storage-filtered-limited.' : 'storage-filtered.') + format);
            } catch {
                if (signal.aborted) return;
                status.textContent = dialog.querySelector('[data-inspector-error]').textContent;
            } finally {
                action.disabled = false;
            }
        });
        disclosure.append(action);
    }
    disclosure.append(status);
    return disclosure;
}

/**
 * Trigger a local download and release its object URL.
 * @param {Blob} content Prepared download.
 * @param {string} filename Fixed filename for the selected export.
 * @returns {void}
 */
function downloadInspectorBlob(content, filename) {
    const url = URL.createObjectURL(content);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    anchor.click();
    URL.revokeObjectURL(url);
}

/**
 * Write the already bounded server projection to a local download.
 * @param {string[]} columns Ordered column identifiers.
 * @param {Record<string, string|null>[]} rows Current server page.
 * @param {string} format CSV or JSON.
 * @returns {void} Starts one client-local download.
 */
function exportInspectorPage(columns, rows, format) {
    const csvCell = value => {
        if (value === null) return '';
        const safe = /^(?:\s*[=+@-]|[\t\r\n])/.test(value) ? "'" + value : value;
        return '"' + safe.replaceAll('"', '""') + '"';
    };
    const content = format === 'csv'
        ? [columns.map(csvCell).join(','), ...rows.map(row => columns.map(column => csvCell(row[column])).join(','))].join('\r\n') + '\r\n'
        : JSON.stringify(rows.map(row => Object.fromEntries(columns.map(name => [name, row[name]]))), null, 2);
    const type = format === 'csv' ? 'text/csv;charset=utf-8' : 'application/json;charset=utf-8';
    downloadInspectorBlob(new Blob([content], {type}), 'storage-page.' + format);
}


/**
 * Return the versioned preference key for the current installation and user.
 * @param {HTMLDialogElement} dialog Shell containing an opaque scope.
 * @param {string|undefined} table Exact inspected table.
 * @returns {string} Storage key, or an empty string when no scope is available.
 */
function inspectorPreferenceKey(dialog, table) {
    return dialog.dataset.inspectorScope && table
        ? `storage-inspector:v1:${dialog.dataset.inspectorScope}:${table}`
        : '';
}

/**
 * Read or store the last approved table subview for this administrator.
 * @param {HTMLDialogElement} dialog Shell containing the preference scope.
 * @param {string|undefined} table Inspected table.
 * @param {string} [context] Admitted table subview to save.
 * @returns {string} Last valid context or an empty string.
 */
function inspectorTabPreference(dialog, table, context) {
    const key = inspectorPreferenceKey(dialog, table);
    if (!key) return '';
    const allowed = ['table-definition', 'table-data', 'table-statistics'];
    try {
        if (allowed.includes(context)) localStorage.setItem(key + ':tab', context);
        const saved = localStorage.getItem(key + ':tab');
        return allowed.includes(saved) ? saved : '';
    } catch {
        return '';
    }
}

/**
 * Read persisted options. The server independently validates all options.
 * @param {HTMLDialogElement} dialog Shell containing an opaque scope.
 * @param {string|undefined} table Exact inspected table.
 * @returns {InspectorGridOptions} Saved settings without runtime page or record state.
 */
function readInspectorPreferences(dialog, table) {
    const key = inspectorPreferenceKey(dialog, table);
    if (!key) return {};
    try {
        const settings = JSON.parse(localStorage.getItem(key) || '{}');
        if (!settings || Array.isArray(settings) || typeof settings !== 'object') return {};
        return {
            pageSize: PAGE_SIZES.includes(settings.pageSize) ? settings.pageSize : undefined,
            sort: Array.isArray(settings.sort) ? settings.sort.slice(0, MAX_SORTS).filter(term =>
                typeof term?.column === 'string' && ['ASC', 'DESC'].includes(term.direction)) : [],
            widths: settings.widths && typeof settings.widths === 'object'
                ? Object.fromEntries(Object.entries(settings.widths).filter(([, value]) => Number.isInteger(value)
                    && value >= COLUMN_WIDTHS[0] && value <= COLUMN_WIDTHS[2])) : undefined,
            columns: Array.isArray(settings.columns) ? [...new Set(settings.columns.filter(name => typeof name === 'string'))] : undefined,
            filters: Array.isArray(settings.filters) ? settings.filters.slice(0, MAX_FILTERS).filter(term =>
                typeof term?.column === 'string' && ['=', '<', '>', '<=', '>=', '<>'].includes(term.operator)
                && typeof term.value === 'string' && /^-?[0-9]{1,20}$/.test(term.value)) : [],
        };
    } catch {
        return {};
    }
}

/**
 * Persist only context settings, without data rows or temporary navigation state.
 * @param {HTMLDialogElement} dialog Shell containing an opaque scope.
 * @param {string|undefined} table Exact inspected table.
 * @param {InspectorGridOptions|undefined} options Settings accepted by the server, or absent to reset.
 * @returns {void} Stores or resets settings when local storage is available.
 */
function writeInspectorPreferences(dialog, table, options) {
    const key = inspectorPreferenceKey(dialog, table);
    if (!key) return;
    try {
        if (!options?.pageSize && !options?.sort?.length && !options?.filters?.length && !options?.columns?.length && !options?.widths) {
            localStorage.removeItem(key);
        } else {
            const {pageSize, sort, filters, columns, widths} = options;
            localStorage.setItem(key, JSON.stringify({pageSize, sort, filters, columns, widths}));
        }
    } catch {
        // Storage can be disabled or full. The current context stays usable.
    }
}


/**
 * Keep filter literals only for approved bounded numeric fields.
 * @param {InspectorGridOptions|undefined} options Accepted grid request.
 * @param {Record<string,string>|undefined} types Server-provided field policy.
 * @returns {InspectorGridOptions|undefined} Safe preference projection.
 */
function persistableInspectorOptions(options, types) {
    return options ? {...options, filters: options.filters?.filter(filter =>
        (types?.[filter.column] || 'integer') === 'integer')} : undefined;
}

/**
 * Render table-scoped named filters using native controls.
 * @param {HTMLDialogElement} dialog Shell containing an opaque scope and localized labels.
 * @param {string|undefined} table Exact inspected table.
 * @param {InspectorGridOptions} options Active page options.
 * @param {function(InspectorGridOptions, boolean=):void} reload Apply a selected preset.
 * @param {Record<string,string>} types Server-provided field policy.
 * @returns {HTMLElement} Preset disclosure, hidden without persistent storage scope.
 */
function renderInspectorPresets(dialog, table, options, reload, types) {
    const disclosure = document.createElement('details');
    disclosure.className = 'ui-disclosure ui-disclosure--flat';
    const key = inspectorPreferenceKey(dialog, table);
    if (!key) {
        disclosure.hidden = true;
        return disclosure;
    }
    const summary = document.createElement('summary');
    summary.className = 'ui-disclosure__summary';
    summary.textContent = dialog.getAttribute('data-inspector-label-presets');
    const canSave = options.filters?.length
        && options.filters.every(filter => (types[filter.column] || 'integer') === 'integer');
    const select = document.createElement('select');
    select.setAttribute('aria-label', summary.textContent);
    const name = document.createElement('input');
    name.type = 'text';
    name.maxLength = MAX_PRESET_NAME;
    name.setAttribute('aria-label', dialog.getAttribute('data-inspector-label-preset-name'));
    const apply = inspectorButton(dialog, 'apply');
    const save = inspectorButton(dialog, 'save-preset');
    const remove = inspectorButton(dialog, 'delete-preset');
    let presets = [];
    try {
        const saved = JSON.parse(localStorage.getItem(key + ':presets') || '[]');
        if (Array.isArray(saved)) presets = saved.slice(0, MAX_PRESETS).filter(item =>
            typeof item?.name === 'string' && item.name.length <= MAX_PRESET_NAME && Array.isArray(item.filters));
    } catch {
        // Unavailable storage leaves the active grid usable.
    }

    /**
     * Refresh the choices and optionally persist the bounded preset list.
     * @param {boolean} persist Whether the user requested a storage change.
     * @returns {void}
     */
    function sync(persist) {
        select.replaceChildren(...presets.map(item => new Option(item.name, item.name)));
        remove.disabled = apply.disabled = presets.length === 0;
        save.disabled = !canSave || (presets.length >= MAX_PRESETS
            && !presets.some(item => item.name === name.value.trim()));
        if (!persist) return;
        try {
            localStorage.setItem(key + ':presets', JSON.stringify(presets));
        } catch {
            dialog.querySelector('[data-inspector-error]').hidden = false;
        }
    }

    apply.addEventListener('click', () => {
        const preset = presets.find(item => item.name === select.value);
        if (preset) reload({...options, page: 1, filters: preset.filters.slice(0, MAX_FILTERS)});
    });
    save.addEventListener('click', () => {
        const label = name.value.trim();
        if (!label || !canSave) return;
        const index = presets.findIndex(item => item.name === label);
        if (index < 0 && presets.length >= MAX_PRESETS) return;
        const preset = {name: label, filters: options.filters};
        if (index < 0) presets.push(preset);
        else presets[index] = preset;
        sync(true);
        select.value = label;
    });
    remove.addEventListener('click', () => {
        presets = presets.filter(item => item.name !== select.value);
        sync(true);
    });
    name.addEventListener('input', () => {
        save.disabled = !canSave || (presets.length >= MAX_PRESETS
            && !presets.some(item => item.name === name.value.trim()));
    });
    sync(false);
    disclosure.append(summary, select, apply, name, save, remove);
    return disclosure;
}

/**
 * Follow verified mappings using the selected record's projected values.
 * @param {Record<string, string|null>} record Source record.
 * @param {{target:string,fields:Record<string,string>}[]} relationships Verified physical relationships.
 * @param {function(InspectorEntry):void} navigate Open the related filtered result.
 * @returns {DocumentFragment} Related table links with usable key values.
 */
function renderInspectorRelationships(record, relationships, navigate) {
    const fragment = document.createDocumentFragment();
    for (const {target, fields} of relationships) {
        const entries = Object.entries(fields);
        if (!entries.length || entries.some(([column]) => typeof record[column] !== 'string')) continue;
        const filters = entries.map(([column, related]) => ({
            column: related,
            operator: '=',
            value: record[column],
        }));
        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'ui-button ui-button--quiet';
        link.textContent = target + ' · ' + entries.map(([, column]) => column).join(', ');
        link.addEventListener('click', () => navigate({
            context: 'table-data', table: target, title: target, options: {filters}, transient: true,
        }));
        fragment.append(link);
    }
    return fragment;
}
