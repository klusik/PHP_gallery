/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-logs.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Provides admin log status and live-filter behaviors.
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
 *   2026-05-12
 */

import { i18n } from './admin-core.js?v=20261214-stage5b-qualification-r3';

/**
 * Pace sequential export requests between ordinary successful batches.
 * Type: number. Units: milliseconds. Scope: one Admin export polling loop.
 * Consumers: advance() and schedule().
 * Rationale: allow rendering and other Admin actions between batches.
 */
const ADMIN_LOG_EXPORT_POLL_MILLISECONDS = 100;

/**
 * Wait before refreshing logs after a live-filter change.
 * Type: number.
 * Units: milliseconds.
 * Scope: one admin log filter sequence.
 * Consumers: scheduleRefresh() in setupAdminLogStatusForms().
 * Rationale: coalesce rapid filter edits into one request. Value: 250.
 */
const ADMIN_LOG_FILTER_DEBOUNCE_MILLISECONDS = 250;

/**
 * Poll interval while archive discovery or cleanup is active.
 * Type: number. Units: milliseconds. Scope: one maintenance page.
 * Consumers: setupAdminLogArchiveRefresh(). Rationale: show progress promptly
 * without overlapping requests. Value: 5000.
 */
const ADMIN_LOG_ARCHIVE_ACTIVE_POLL_MILLISECONDS = 5000;

/**
 * Poll interval while archive discovery is waiting for its next bounded batch.
 * Type: number. Units: milliseconds. Scope: one maintenance page.
 * Consumers: setupAdminLogArchiveRefresh(). Rationale: reduce idle traffic.
 * Value: 15000.
 */
const ADMIN_LOG_ARCHIVE_WAIT_POLL_MILLISECONDS = 15000;

/**
 * Track the current quota read for each export jobs panel.
 * @type {WeakMap<Element, AbortController>}
 */
const adminLogExportStorageReads = new WeakMap();

/**
 * Refresh the installation-wide export quota after an observed lifecycle change.
 * @param {HTMLFormElement} form A job form with the authenticated route URL.
 * @param {Record<string, string>} labels Localized export job status labels.
 * @returns {Promise<void>} Applies the newest available quota to this panel.
 */
async function refreshAdminLogExportStorage(form, labels) {
    const panel = form.closest('.admin-log-export-jobs');
    const label = panel?.querySelector('[data-export-job-storage]');
    if (!label || !labels.job_storage) return;

    adminLogExportStorageReads.get(panel)?.abort();
    const controller = new AbortController();
    adminLogExportStorageReads.set(panel, controller);
    const url = new URL(form.action, window.location.href);
    url.searchParams.set('export_storage', '1');
    try {
        const response = await fetch(url, {
            headers: {'Accept': 'application/json'},
            signal: controller.signal,
            cache: 'no-store',
        });
        if (response.redirected || !response.ok) return;
        const storage = await response.json();
        if (adminLogExportStorageReads.get(panel) !== controller || !label.isConnected) return;
        label.textContent = labels.job_storage
            .replace('{retained}', String(storage.retained))
            .replace('{limit}', String(storage.max_retained))
            .replace('{active}', String(storage.active))
            .replace('{used}', (storage.bytes / 1048576).toFixed(1))
            .replace('{quota}', String(storage.max_bytes / 1048576));
    } catch {
        // A failed read does not invalidate the completed export transition.
    } finally {
        if (adminLogExportStorageReads.get(panel) === controller) {
            adminLogExportStorageReads.delete(panel);
        }
    }
}

/**
 * Drive one owner-scoped export from its durable checkpoint while this tab is visible.
 * @returns {void} Binds one sequential worker loop per active export.
 */
function setupAdminLogExportJobs() {
    document.querySelectorAll('[data-export-job]').forEach(form => {
        if (form.dataset.ready === '1') return;
        form.dataset.ready = '1';
        const labels = JSON.parse(form.dataset.labels || '{}');
        const phase = form.querySelector('[data-export-job-phase]');
        const count = form.querySelector('[data-export-job-count]');
        const progress = form.querySelector('[data-export-job-progress]');
        const estimate = form.querySelector('[data-export-job-estimate]');
        const size = form.querySelector('[data-export-job-size]');
        const expires = form.querySelector('[data-export-job-expires]');
        const error = form.querySelector('[data-export-job-error]');
        const toggle = form.querySelector('[data-export-job-toggle]');
        const download = form.querySelector('[data-export-job-download]');
        const parts = form.querySelector('[data-export-job-parts]');
        const cancel = form.querySelector('[value="cancel"]');
        const remove = form.querySelector('[value="delete"]');
        let paused = false;
        let running = false;
        let failures = 0;
        let busyAttempts = 0;
        let recommendedRows = 0;
        let timer = 0;
        const schedule = delay => {
            window.clearTimeout(timer);
            if (!paused && !document.hidden && form.dataset.active === '1') {
                timer = window.setTimeout(advance, delay);
            }
        };
        const setPaused = value => {
            paused = value;
            toggle.textContent = paused ? labels.job_resume : labels.job_pause;
        };
        const advance = async () => {
            if (running || paused || document.hidden || !form.isConnected) return;
            running = true;
            let delay = ADMIN_LOG_EXPORT_POLL_MILLISECONDS;
            try {
                const body = new FormData(form);
                if (failures > 0) body.set('batch_rows', String(Math.floor(recommendedRows / 2 ** failures)));
                const response = await fetch(form.action, {
                    method: 'POST',
                    body,
                    headers: {'Accept': 'application/json'},
                    signal: AbortSignal.timeout(15000),
                });
                if (response.redirected || [401, 403, 404].includes(response.status)) {
                    error.textContent = labels.export_session_expired || labels.export_failed;
                    setPaused(true);
                    return;
                }
                if (!response.ok) throw new Error('Export batch unavailable');
                const job = await response.json();
                failures = 0;
                recommendedRows = job.next_batch_rows || 0;
                phase.textContent = labels['job_' + job.status] || job.status;
                count.textContent = job.written_rows + ' / ' + job.expected_rows;
                progress.value = job.progress_percent;
                size.textContent = (job.output_bytes / 1048576).toFixed(1) + ' MiB';
                expires.textContent = job.expires_at ? new Date(job.expires_at * 1000).toLocaleString() : '';
                const rate = job.rows_per_second;
                const remaining = Math.max(0, job.expected_rows - job.written_rows);
                estimate.textContent = job.status === 'building' && rate > 0 && remaining > 0
                    ? labels.job_estimate.replace('{rate}', String(Math.round(rate)))
                        .replace('{seconds}', String(Math.ceil(remaining / rate)))
                    : (['queued', 'building'].includes(job.status) ? labels.job_estimating : '');
                error.textContent = job.error_code || '';
                download.hidden = !job.download_ready;
                if (job.download_ready && job.format === 'zip') {
                    const links = document.createDocumentFragment();
                    for (let part = 1; part <= job.parts; part++) {
                        const url = new URL(download.href);
                        url.searchParams.delete('bundle');
                        url.searchParams.set('part', String(part));
                        const link = document.createElement('a');
                        link.href = url.href;
                        link.textContent = String(part);
                        links.append(link, ' ');
                    }
                    parts.querySelector('div').replaceChildren(links);
                    parts.hidden = false;
                }
                if (['completed', 'failed', 'cancelled'].includes(job.status)) {
                    form.dataset.active = '0';
                    toggle.hidden = true;
                    cancel.hidden = true;
                    remove.hidden = false;
                    void refreshAdminLogExportStorage(form, labels);
                    return;
                }
                busyAttempts = job.busy ? busyAttempts + 1 : 0;
                if (busyAttempts >= 5) {
                    error.textContent = labels.export_queue_busy || labels.export_failed;
                    setPaused(true);
                    return;
                }
                delay = Math.max(delay, job.busy ? 250 * 2 ** busyAttempts + Math.random() * 250 : 0,
                    (job.retry_after || 0) * 1000);
            } catch {
                failures++;
                error.textContent = labels.export_failed;
                if (failures >= 5) setPaused(true);
                delay = (2 ** failures) * 250 + Math.random() * 250;
            } finally {
                running = false;
                schedule(delay);
            }
        };
        form.addEventListener('submit', async event => {
            const submitter = event.submitter;
            if (submitter !== cancel && submitter !== remove) return;
            event.preventDefault();
            const wasPaused = paused;
            setPaused(true);
            window.clearTimeout(timer);
            submitter.disabled = true;
            const body = new FormData(form);
            body.set('export_job_action', submitter.value);
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    body,
                    headers: {'Accept': 'application/json'},
                    signal: AbortSignal.timeout(15000),
                });
                if (response.redirected || !response.ok) throw new Error('Export update unavailable');
                const result = await response.json();
                if (result.code !== 'ok') throw new Error('Export update unavailable');
                void refreshAdminLogExportStorage(form, labels);
                if (submitter === remove) {
                    const panel = form.parentElement;
                    form.remove();
                    if (!panel.querySelector('[data-export-job]')) panel.hidden = true;
                    return;
                }
                form.dataset.active = '0';
                phase.textContent = labels.job_cancelled;
                error.textContent = '';
                toggle.hidden = true;
                cancel.hidden = true;
                remove.hidden = false;
                remove.focus();
            } catch {
                error.textContent = labels.export_failed;
                setPaused(wasPaused);
                schedule(500);
            } finally {
                submitter.disabled = false;
            }
        });
        if (form.dataset.active !== '1') return;
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            setPaused(!paused);
            failures = 0;
            busyAttempts = 0;
            schedule(0);
        });
        document.addEventListener('visibilitychange', () => schedule(0));
        schedule(0);
    });
}

/**
 * Bind the low-frequency, non-mutating maintenance workspace refresh.
 *
 * Status text updates independently. New result rows are applied automatically
 * only while the result list is empty; otherwise the admin chooses when to move
 * the current listing.
 *
 * @returns {void} Installs one visibility-aware refresh sequence when available.
 */
function setupAdminLogArchiveRefresh() {
    const workspace = document.querySelector('[data-archive-workspace]');
    if (!workspace || workspace.dataset.archiveRefreshReady === '1') return;
    workspace.dataset.archiveRefreshReady = '1';
    const refreshUrl = workspace.dataset.archiveRefreshUrl || '';
    const label = workspace.querySelector('[data-archive-inventory-label]');
    const metrics = Array.from(workspace.querySelectorAll('[data-archive-metric]'));
    const maintenanceNote = workspace.querySelector('[data-archive-maintenance-note]');
    const results = workspace.querySelector('[data-archive-results]');
    const showResults = workspace.querySelector('[data-archive-show-results]');
    setupAdminLogArchiveInteractions(workspace);
    if (!refreshUrl || !results) return;

    let timer = 0;
    let request = null;
    let pendingResults = null;
    let stopped = false;
    const activity = workspace.querySelector('[data-archive-activity]');
    const schedule = () => {
        window.clearTimeout(timer);
        if (stopped || document.hidden || !['active', 'waiting'].includes(workspace.dataset.archivePoll || '')) return;
        const delay = workspace.dataset.archivePoll === 'active'
            ? ADMIN_LOG_ARCHIVE_ACTIVE_POLL_MILLISECONDS
            : ADMIN_LOG_ARCHIVE_WAIT_POLL_MILLISECONDS;
        timer = window.setTimeout(refresh, delay);
    };
    const updateInventory = result => {
        const inventory = workspace.querySelector('[data-archive-inventory]');
        const busy = result.inventory_busy === true || result.poll === 'active';
        if (inventory && (typeof result.inventory_busy === 'boolean' || typeof result.poll === 'string')) {
            inventory.setAttribute('aria-busy', busy ? 'true' : 'false');
        }
        if (activity) activity.hidden = !busy;
        if (label && typeof result.inventory_label === 'string' && label.textContent !== result.inventory_label) {
            label.textContent = result.inventory_label;
        }
        for (const metric of metrics) {
            const value = result.metrics?.[metric.dataset.archiveMetric];
            if (typeof value === 'string') metric.textContent = value;
        }
        if (maintenanceNote && typeof result.maintenance_note === 'string') {
            maintenanceNote.textContent = result.maintenance_note;
        }
    };
    const applyResults = () => {
        if (!pendingResults || typeof pendingResults !== 'object') return;
        const active = document.activeElement;
        const focusWasInsideResults = active instanceof Node && results.contains(active);
        const focusKey = active instanceof HTMLElement
            ? active.getAttribute('data-archive-focus-key') : null;
        /** @type {Array<{selector: string, key: string}>} Open disclosure types and archive keys. */
        const expanded = [];
        for (const selector of ['[data-admin-log-archive-details]', '[data-admin-log-archive-segments]']) {
            results.querySelectorAll(`${selector}[open]`).forEach(details => {
                if (details.dataset.archiveKey) expanded.push({selector, key: details.dataset.archiveKey});
            });
        }
        const scrollX = window.scrollX;
        const scrollY = window.scrollY;
        if (typeof pendingResults.resultsHtml === 'string') results.innerHTML = pendingResults.resultsHtml;
        if (typeof pendingResults.paginationHtml === 'string') {
            workspace.querySelectorAll('[data-archive-pagination]').forEach(slot => {
                slot.innerHTML = pendingResults.paginationHtml;
            });
        }
        pendingResults = null;
        setupAdminLogStatusForms();
        for (const item of expanded) {
            /** @param {HTMLDetailsElement} details Candidate archive disclosure. */
            const details = Array.from(results.querySelectorAll(item.selector))
                .find(candidate => candidate.dataset.archiveKey === item.key);
            if (details) details.open = true;
        }
        if (showResults) showResults.hidden = true;
        const controls = Array.from(results.querySelectorAll('[data-archive-focus-key]'))
            .filter(control => control instanceof HTMLElement && control.getClientRects().length > 0);
        const restore = focusKey
            ? controls.find(control => control.getAttribute('data-archive-focus-key') === focusKey)
            : null;
        if (restore instanceof HTMLElement) restore.focus({preventScroll: true});
        else if (focusWasInsideResults || active === showResults) {
            const reopened = active === showResults
                ? results.querySelector('[data-admin-log-archive-details][open] summary') : null;
            const nextControl = reopened instanceof HTMLElement ? reopened : controls[0];
            if (nextControl) nextControl.focus({preventScroll: true});
            else {
                results.setAttribute('tabindex', '-1');
                results.focus({preventScroll: true});
            }
        }
        window.scrollTo(scrollX, scrollY);
    };
    const refresh = async () => {
        if (stopped || document.hidden || request || !['active', 'waiting'].includes(workspace.dataset.archivePoll || '')) return;
        const controller = new AbortController();
        request = controller;
        const url = new URL(refreshUrl, window.location.href);
        url.searchParams.set('archive_revision', workspace.dataset.archiveRevision || '');
        try {
            const response = await fetch(url.toString(), {
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
            });
            if (response.status === 401 || response.status === 403) {
                stopped = true;
                workspace.dataset.archivePoll = 'blocked';
                if (activity) activity.hidden = true;
                const inventory = workspace.querySelector('[data-archive-inventory]');
                if (inventory) inventory.setAttribute('aria-busy', 'false');
                if (label) {
                    const expired = i18n('admin.logs.archive.refresh_auth_failed', 'Session expired. Reload the page to continue.');
                    if (label.textContent !== expired) label.textContent = expired;
                }
                return;
            }
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const result = await response.json();
            if (!result.ok || stopped || controller.signal.aborted) throw new Error('Invalid archive refresh response.');
            workspace.dataset.archivePoll = ['active', 'waiting', 'idle'].includes(result.poll) ? result.poll : 'idle';
            updateInventory(result);
            if (typeof result.revision === 'string') workspace.dataset.archiveRevision = result.revision;
            if (typeof result.results_html === 'string' || typeof result.pagination_html === 'string') {
                const hasRows = results.querySelector('[data-archive-row]') !== null;
                pendingResults = {
                    resultsHtml: typeof result.results_html === 'string' ? result.results_html : null,
                    paginationHtml: typeof result.pagination_html === 'string' ? result.pagination_html : null,
                };
                if (!hasRows) {
                    applyResults();
                } else {
                    if (showResults) showResults.hidden = false;
                }
            }
            if (workspace.dataset.archivePoll === 'idle') stopped = true;
        } catch (error) {
            if (!controller.signal.aborted) {
                // A transient read failure does not alter the last confirmed state.
            }
        } finally {
            if (request === controller) request = null;
            schedule();
        }
    };
    if (showResults) {
        /** @param {MouseEvent} event User request to apply newly discovered archive results. */
        showResults.addEventListener('click', event => {
            event.preventDefault();
            applyResults();
        });
    }
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            window.clearTimeout(timer);
            if (request) request.abort();
        } else {
            stopped = workspace.dataset.archivePoll === 'idle';
            schedule();
        }
    });
    schedule();
}

/**
 * Give archive contextual actions and date search outside-click and Escape behavior.
 *
 * @param {Element} workspace Root element for one archive workspace.
 * @returns {void} Installs delegated dismissal handlers once.
 */
function setupAdminLogArchiveInteractions(workspace) {
    if (workspace.dataset.archiveInteractionsReady === '1') return;
    workspace.dataset.archiveInteractionsReady = '1';
    /** @param {Element|null} except Disclosure that should remain open, if any. */
    const closeMore = except => {
        workspace.querySelectorAll('[data-admin-log-archive-details][open]').forEach(details => {
            if (details !== except) details.open = false;
        });
    };
    /** @param {MouseEvent} event Pointer action that may dismiss open contextual actions. */
    document.addEventListener('click', event => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest('[data-archive-show-results]')) return;
        const clickedMore = target?.closest('[data-admin-log-archive-details]') || null;
        if (clickedMore && !workspace.contains(clickedMore)) {
            closeMore(null);
            return;
        }
        closeMore(clickedMore);
    });
    /** @param {KeyboardEvent} event Keyboard command to dismiss an open contextual disclosure. */
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const openMore = Array.from(workspace.querySelectorAll('[data-admin-log-archive-details][open]'));
        if (openMore.length === 0) return;
        const summary = openMore[0].querySelector('summary');
        closeMore(null);
        event.preventDefault();
        if (summary instanceof HTMLElement) summary.focus({preventScroll: true});
    });
}

/**
 * Bind delegated copy, scoped TXT downloads and page selection for live log fragments.
 * @returns {void} Installs one workspace listener set and refreshes current controls.
 */
function setupAdminLogExports() {
    const toolbar = document.querySelector('[data-admin-log-export-toolbar]');
    const results = document.querySelector('[data-admin-log-results]');
    const bulkForm = document.getElementById('admin-log-bulk-form');
    if (!toolbar || !results || !bulkForm) {
        return;
    }
    const labels = JSON.parse(toolbar.dataset.labels || '{}');
    const choices = Array.from(results.querySelectorAll('[data-admin-log-export-choice]'));
    results.querySelectorAll('[data-admin-log-copy-url], [data-admin-log-copy-selection]').forEach(button => {
        button.hidden = false;
    });
    const pageSelector = results.querySelector('[data-admin-log-select-page]');
    const pageChoices = Array.from(results.querySelectorAll('[data-admin-log-row] > td > [data-admin-log-export-choice]'));
    const checkedCount = choices.filter(choice => choice.checked).length;
    const count = results.querySelector('[data-admin-log-selection-count]');
    if (count) {
        count.textContent = (labels.selection_count || '{count} selected').replace('{count}', String(checkedCount));
    }
    if (pageSelector) {
        pageSelector.disabled = pageChoices.length === 0;
        pageSelector.checked = pageChoices.length > 0 && pageChoices.every(choice => choice.checked);
        pageSelector.indeterminate = !pageSelector.checked && pageChoices.some(choice => choice.checked);
    }
    const scope = toolbar.querySelector('[data-admin-log-export-scope]');
    const unavailable = scope?.value === 'selected' ? checkedCount === 0 : pageChoices.length === 0;
    toolbar.querySelectorAll('[data-admin-log-copy-selection], [data-admin-log-save-selection]').forEach(button => {
        button.disabled = unavailable || button.getAttribute('aria-busy') === 'true';
        button.title = unavailable ? labels.select_first : button.getAttribute('aria-label');
    });
    // Keep one serialized mapping so 500-row pages do not exceed PHP's input-variable limit.
    let mappingInput = bulkForm.querySelector('[name="export_tokens_json"]');
    if (!mappingInput) {
        mappingInput = document.createElement('input');
        mappingInput.type = 'hidden';
        mappingInput.name = 'export_tokens_json';
        bulkForm.append(mappingInput);
    }
    mappingInput.value = JSON.stringify(Object.fromEntries(pageChoices.map(choice => [choice.value, choice.dataset.exportToken || choice.value])));
    if (toolbar.dataset.ready === '1') {
        return;
    }
    toolbar.dataset.ready = '1';
    let copyDialogCount = 0;
    const detailRows = new WeakMap();
    results.addEventListener('toggle', event => {
        const details = event.target;
        if (!details.matches('.log-entry-details, .admin-log-context')) return;
        if (details.open) {
            const body = details.querySelector(':scope > .admin-log-detail-body');
            const ownerRow = details.closest('[data-admin-log-row]');
            if (!body || !ownerRow) return;
            const expandedRow = document.createElement('tr');
            expandedRow.className = 'ui-table__row admin-log-expanded-row';
            expandedRow.setAttribute('role', 'row');
            const cell = document.createElement('td');
            cell.className = 'ui-table__cell';
            cell.setAttribute('role', 'cell');
            cell.colSpan = 9;
            cell.append(body);
            expandedRow.append(cell);
            ownerRow.after(expandedRow);
            detailRows.set(details, {row: expandedRow, body});
        } else {
            const expanded = detailRows.get(details);
            if (expanded) {
                details.append(expanded.body);
                expanded.row.remove();
                detailRows.delete(details);
            }
        }
    }, true);
    results.addEventListener('change', event => {
        if (event.target.matches('[data-admin-log-select-page]')) {
            results.querySelectorAll('[data-admin-log-export-choice]').forEach(choice => {
                choice.checked = event.target.checked;
            });
        }
        if (event.target.matches('[data-admin-log-export-choice], [data-admin-log-select-page], [data-admin-log-export-scope]')) {
            const feedback = toolbar.querySelector('[data-admin-log-export-state]');
            if (feedback) feedback.textContent = '';
            setupAdminLogExports();
        }
    });
    const status = toolbar.querySelector('[data-admin-log-export-state]');
    const setStatus = (message, state = 'working') => {
        if (status) {
            status.dataset.uiState = state;
            status.textContent = message;
        }
    };
    const syncFilters = () => {
        results.querySelectorAll('[data-admin-log-export-filter]').forEach(input => input.remove());
        const filters = document.querySelector('[data-admin-log-filter-form]');
        if (!filters) return;
        for (const [name, value] of new FormData(filters)) {
            if (![
                'category', 'q', 'time_sort', 'severities[]', 'grouped', 'per_page', 'log_page',
                'time_range', 'time_from_date', 'time_from_clock', 'time_to_date', 'time_to_clock',
            ].includes(name)) continue;
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = String(value);
            input.dataset.adminLogExportFilter = '';
            bulkForm.append(input);
        }
    };
    /**
     * Request the existing authenticated export and handle accepted background jobs.
     * @param {HTMLButtonElement} button Copy control for a row or export scope.
     * @returns {Promise<string|null>} Complete export text, or null after job navigation.
     */
    const requestCopyText = async button => {
        let response;
        let copyBody;
        const rowUrl = button.dataset.adminLogCopyUrl;
        if (button.dataset.adminLogCopyGroup === '1') {
            const row = button.closest('[data-admin-log-row]');
            const choice = row?.querySelector('[data-admin-log-export-choice]');
            if (!choice) throw new Error(labels.export_failed);
            syncFilters();
            const body = new FormData(bulkForm);
            body.delete('log_ids[]');
            body.delete('export_members[]');
            body.set('export_scope', 'selected');
            copyBody = body;
            body.set('clipboard', '1');
            body.append('log_ids[]', choice.value);
            response = await fetch(toolbar.dataset.exportUrl, {
                method: 'POST',
                body,
                headers: {'Accept': 'application/json, text/plain'},
            });
        } else if (rowUrl) {
            response = await fetch(rowUrl, {headers: {'Accept': 'application/json, text/plain'}});
        } else {
            syncFilters();
            const body = new FormData(bulkForm);
            copyBody = body;
            body.set('clipboard', '1');
            response = await fetch(toolbar.dataset.exportUrl, {method: 'POST', body, headers: {'Accept': 'application/json, text/plain'}});
        }
        const contentType = response.headers.get('content-type') || '';
        if (response.redirected || response.status === 401 || response.status === 403) {
            throw new Error(labels.export_session_expired || labels.export_failed);
        }
        if (response.status === 202 && contentType.startsWith('application/json')) {
            const receipt = await response.json();
            const jobUrl = new URL(String(receipt.url || ''), window.location.href);
            if (receipt.status !== 'queued' || jobUrl.origin !== window.location.origin) {
                throw new Error(labels.export_failed);
            }
            setStatus(labels.preparing);
            window.location.assign(jobUrl.href);
            return null;
        }
        if (!response.ok && contentType.startsWith('application/json')) {
            const receipt = await response.json();
            const busy = labels.export_queue_busy || labels.export_failed;
            const recovery = labels.export_queue_recovery || labels.export_failed;
            const job_limit = labels.export_queue_job_limit || labels.export_failed;
            const byte_limit = labels.export_queue_byte_limit || labels.export_failed;
            const clipboard_limit = labels.clipboard_limit || labels.export_failed;
            if (receipt.code === 'clipboard_limit' && copyBody) {
                const start = document.createElement('button');
                start.type = 'button';
                start.className = 'ui-button ui-button--secondary';
                start.textContent = labels.job_start_complete;
                setStatus(clipboard_limit, 'error');
                status?.append(' ', start);
                start.addEventListener('click', async () => {
                    start.disabled = true;
                    copyBody.delete('clipboard');
                    copyBody.set('complete_export', '1');
                    try {
                        const queued = await fetch(toolbar.dataset.exportUrl, {
                            method: 'POST',
                            body: copyBody,
                            headers: {'Accept': 'application/json'},
                        });
                        const result = await queued.json();
                        if (queued.status === 202) {
                            const url = new URL(result.url, window.location.href);
                            if (url.origin === window.location.origin) {
                                window.location.assign(url.href);
                                return;
                            }
                        }
                        start.before(' ' + ({busy, recovery, job_limit, byte_limit}[result.code] || labels.export_failed) + ' ');
                    } catch {
                        start.before(' ' + labels.export_failed + ' ');
                    }
                    start.disabled = false;
                });
                return null;
            }
            throw new Error({busy, recovery, job_limit, byte_limit, clipboard_limit}[receipt.code] || labels.export_failed);
        }
        if (!response.ok || !contentType.startsWith('text/plain')) {
            throw new Error('Log export failed.');
        }
        return response.text();
    };

    /**
     * Start a Clipboard API write during the click and supply the export when it arrives.
     * @param {Promise<string|null>} text Export text or a queued job result.
     * @returns {Promise<boolean>} Whether the browser confirmed a clipboard write.
     */
    const writePendingCopy = async text => {
        if (typeof ClipboardItem !== 'function' || typeof navigator.clipboard?.write !== 'function') {
            return false;
        }
        // Some browsers require activation at write(), even when the export takes several seconds.
        const content = text.then(value => {
            if (value === null) throw new Error('Export queued');
            return new Blob([value], {type: 'text/plain'});
        });
        // The browser may reject permissions before consuming the deferred payload.
        content.catch(() => {});
        try {
            await navigator.clipboard.write([new ClipboardItem({'text/plain': content})]);
            return true;
        } catch {
            return false;
        }
    };

    /**
     * Copy an authenticated export and expose the existing fallback if permission is denied.
     * @param {HTMLButtonElement} button Clicked copy control.
     * @returns {Promise<void>} Settles when feedback or the manual dialog is available.
     */
    const exportLogs = async button => {
        if (!button || button.disabled) return;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        setStatus(labels.copying);
        try {
            const pendingText = requestCopyText(button);
            const pendingWrite = writePendingCopy(pendingText);
            const text = await pendingText;
            if (text === null) return;
            if (await pendingWrite) {
                setStatus(labels.copied, 'success');
                return;
            }
            try {
                const previousFocus = document.activeElement;
                const transfer = document.createElement('textarea');
                transfer.value = text;
                transfer.readOnly = true;
                transfer.className = 'admin-log-clipboard-transfer';
                document.body.append(transfer);
                transfer.focus({preventScroll: true});
                transfer.select();
                let copied = false;
                try {
                    copied = document.execCommand('copy');
                } finally {
                    transfer.remove();
                    if (previousFocus instanceof HTMLElement && !previousFocus.disabled) previousFocus.focus({preventScroll: true});
                }
                if (!copied) await navigator.clipboard.writeText(text);
                setStatus(labels.copied, 'success');
            } catch {
                // Clipboard permissions and HTTP hosting vary; retain the complete text for manual copying.
                const dialog = document.createElement('dialog');
                dialog.className = 'ui-dialog admin-log-copy-dialog';
                const heading = document.createElement('h2');
                heading.className = 'ui-dialog__title';
                heading.id = `admin-log-copy-title-${++copyDialogCount}`;
                dialog.setAttribute('aria-labelledby', heading.id);
                heading.textContent = labels.copy_logs;
                const body = document.createElement('div');
                body.className = 'ui-dialog__body';
                const hint = document.createElement('p');
                hint.className = 'ui-dialog__description';
                hint.textContent = labels.manual_copy;
                const textarea = document.createElement('textarea');
                textarea.className = 'ui-field__control';
                textarea.value = text;
                textarea.readOnly = true;
                textarea.setAttribute('aria-label', labels.copy_logs);
                body.append(hint, textarea);
                const actions = document.createElement('div');
                actions.className = 'ui-dialog__actions';
                const close = document.createElement('button');
                close.type = 'button';
                close.className = 'ui-button ui-button--secondary';
                close.textContent = labels.close;
                close.addEventListener('click', () => dialog.close());
                dialog.addEventListener('close', () => {
                    dialog.remove();
                    if (button.isConnected && !button.disabled) button.focus({preventScroll: true});
                });
                actions.append(close);
                dialog.append(heading, body, actions);
                document.body.append(dialog);
                dialog.showModal();
                textarea.focus();
                textarea.select();
                setStatus(labels.manual_copy, 'info');
            }
        } catch (error) {
            const safeMessages = [
                labels.export_failed,
                labels.export_session_expired,
                labels.clipboard_limit,
                labels.export_queue_busy,
                labels.export_queue_recovery,
                labels.export_queue_job_limit,
                labels.export_queue_byte_limit,
            ];
            setStatus(error instanceof Error && safeMessages.includes(error.message)
                ? error.message
                : labels.export_failed, 'error');
        } finally {
            button.disabled = false;
            button.removeAttribute('aria-busy');
            setupAdminLogExports();
        }
    };
    bulkForm.addEventListener('submit', async event => {
        const submitter = event.submitter;
        if (!submitter?.matches('[data-admin-log-save-selection]')) return;
        syncFilters();
        setStatus(labels.preparing);
        if (submitter.name !== 'complete_export') return;
        event.preventDefault();
        if (submitter.disabled) return;
        submitter.disabled = true;
        const body = new FormData(bulkForm);
        body.set('complete_export', submitter.value);
        try {
            const response = await fetch(toolbar.dataset.exportUrl, {
                method: 'POST',
                body,
                headers: {'Accept': 'application/json'},
            });
            if (response.redirected || [401, 403].includes(response.status)) {
                setStatus(labels.export_session_expired, 'error');
                return;
            }
            const receipt = await response.json();
            if (response.status === 202 && /^[a-f0-9]{32}$/.test(receipt.id)) {
                const url = new URL(window.location.href);
                url.searchParams.set('export_job', receipt.id);
                window.location.assign(url.href);
                return;
            }
            setStatus(labels['export_queue_' + receipt.code] || labels.export_failed, 'error');
        } catch {
            setStatus(labels.export_failed, 'error');
        } finally {
            submitter.disabled = false;
        }
    });
    results.addEventListener('click', event => {
        const download = event.target.closest('[data-admin-log-save-url]');
        if (download) {
            setStatus(labels.preparing);
            return;
        }
        const button = event.target.closest('[data-admin-log-copy-url], [data-admin-log-copy-selection]');
        if (!button) return;
        event.preventDefault();
        exportLogs(button);
    });
}

// Function `setupAdminLogStatusForms` executes this focused behavior.
/**
 * Handle setup admin log status forms.
 *
 * Used by browser-side gallery behavior.
 * @return {void} Attaches status-select and live-filter handlers to current log forms.
 */
export function setupAdminLogStatusForms() {
    setupAdminLogArchiveRefresh();
    setupAdminLogExportJobs();
    document.querySelectorAll('[data-admin-log-status-select]').forEach((select) => {
        if (select.dataset.adminLogStatusReady === '1') {
            return;
        }
        select.dataset.adminLogStatusReady = '1';
        // Variable `originalValue` stores this steps working value.
        let originalValue = select.value;
        select.addEventListener('change', async () => {
            // Variable `body` stores this steps working value.
            const body = new FormData();
            body.set('csrf_token', select.dataset.csrfToken || '');
            body.set('action', 'single');
            body.set('log_id', select.dataset.logId || '');
            body.set('status', select.value);
            // Variable `row` stores this steps working value.
            const row = select.closest('[data-admin-log-row]');
            // Variable `state` stores this steps working value.
            const state = row ? row.querySelector('[data-admin-log-state]') : null;
            select.disabled = true;
            try {
                // Variable `response` stores this steps working value.
                const response = await fetch(select.dataset.updateUrl || window.location.href, {
                    method: 'POST',
                    body,
                    headers: {'Accept': 'application/json'},
                });
                if (!response.ok) {
                    select.value = originalValue;
                    return;
                }
                // Variable `result` stores this steps working value.
                const result = await response.json();
                if (!result.ok) {
                    select.value = originalValue;
                    return;
                }
                originalValue = select.value;
                if (state) {
                    state.textContent = result.label || select.options[select.selectedIndex]?.textContent || select.value;
                }
            } catch {
                select.value = originalValue;
            } finally {
                select.disabled = false;
            }
        });
    });
}

// Function `setupAdminLogGroupMembers` attaches lazy grouped-instance loading.
/**
 * Handle setup admin log group members.
 *
 * Raw instances are fetched only when a grouped row is opened, and every request
 * is bounded so one noisy event cannot force the browser or PHP to hold the full
 * group in memory.
 *
 * @param {ParentNode} root Root node containing newly rendered log rows.
 * @returns {void} Binds lazy loading to previously uninitialized group disclosures.
 */
function setupAdminLogGroupMembers(root = document) {
    root.querySelectorAll('[data-admin-log-group-members]').forEach((details) => {
        if (details.dataset.adminLogGroupMembersReady === '1') {
            return;
        }
        details.dataset.adminLogGroupMembersReady = '1';

        const list = details.querySelector('[data-admin-log-group-members-list]');
        const moreButton = details.querySelector('[data-admin-log-group-members-more]');
        const state = details.querySelector('[data-admin-log-group-members-state]');
        let nextOffset = 0;
        let loadedOnce = false;
        let loading = false;

        /**
         * Request one bounded server page and append its log entries in place.
         *
         * @return {Promise<void>}
         */
        const loadNextPage = async () => {
            if (loading || !list) {
                return;
            }
            const baseUrl = details.dataset.adminLogGroupMembersUrl || '';
            if (!baseUrl) {
                return;
            }
            loading = true;
            if (moreButton) {
                moreButton.disabled = true;
            }
            if (state) {
                state.dataset.uiState = 'working';
                state.textContent = i18n('admin.logs.loading_instances', 'Loading instances...');
            }

            try {
                const url = new URL(baseUrl, window.location.href);
                url.searchParams.set('offset', String(nextOffset));
                const response = await fetch(url.toString(), {
                    headers: {'Accept': 'application/json'},
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const result = await response.json();
                if (!result.ok) {
                    throw new Error(result.error || i18n('admin.logs.load_instances_failed', 'Unable to load grouped log instances.'));
                }

                if (!loadedOnce) {
                    list.innerHTML = '';
                }
                if (result.html) {
                    list.insertAdjacentHTML('beforeend', result.html);
                }
                setupAdminLogExports();
                nextOffset = Math.max(nextOffset, Number(result.next_offset) || 0);
                loadedOnce = true;
                if (moreButton) {
                    moreButton.hidden = !result.has_more;
                }
                if (state) {
                    state.dataset.uiState = 'success';
                    state.textContent = result.state_text || i18n('admin.logs.instances_loaded', '{count} raw instances loaded.', {count: nextOffset});
                }
            } catch {
                if (state) {
                    state.dataset.uiState = 'error';
                    state.textContent = i18n('admin.logs.load_instances_failed', 'Unable to load grouped log instances.');
                }
            } finally {
                loading = false;
                if (moreButton) {
                    moreButton.disabled = false;
                }
            }
        };

        details.addEventListener('toggle', () => {
            if (details.open && !loadedOnce) {
                loadNextPage();
            }
        });
        if (moreButton) {
            moreButton.addEventListener('click', loadNextPage);
        }
    });
}

// Function `setupAdminLogLiveFilters` executes this focused behavior.
/**
 * Keep visible log rows, filter controls and URL bound to the newest requested filter state.
 *
 * @returns {void} Binds live filtering and delegates export controls to the log workspace.
 */
export function setupAdminLogLiveFilters() {
    // Variable `form` stores this steps working value.
    const form = document.querySelector('[data-admin-log-filter-form]');
    // Variable `tbody` stores this steps working value.
    const tbody = document.querySelector('[data-admin-log-tbody]');
    if (!form || !tbody) {
        return;
    }
    setupAdminLogGroupMembers(tbody);
    setupAdminLogExports();
    // Variable `countLabel` stores this steps working value.
    const countLabel = document.querySelector('[data-admin-log-count]');
    // Variable `stateLabel` stores this steps working value.
    const stateLabel = document.querySelector('[data-admin-log-live-state]');
    // Variable `emptyContainer` stores this steps working value.
    let emptyContainer = document.querySelector('[data-admin-log-empty]');
    // Variable `timeSortLink` stores this steps working value.
    const timeSortLink = document.querySelector('[data-admin-log-time-sort-link]');
    // Variable `pageInput` stores the hidden pagination page controlled by live filters.
    const pageInput = form.querySelector('[data-admin-log-page-input]');
    // Variable `searchInput` stores this steps working value.
    const searchInput = form.querySelector('[data-admin-log-live-search]');
    // Variable `debounceHandle` stores this steps working value.
    let debounceHandle = 0;
    // Variable `activeRequest` stores this steps working value.
    let activeRequest = null;
    // Each input change invalidates older responses before the typing debounce expires.
    let filterGeneration = 0;

    // Variable `liveText` stores translated labels passed from the server-rendered form.
    const liveText = {
        searching: form.dataset.adminLogSearchingText || i18n('admin.logs.searching', 'Searching...'),
        updated: form.dataset.adminLogUpdatedText || i18n('admin.logs.updated', 'Updated.'),
        failed: form.dataset.adminLogFailedText || i18n('admin.logs.live_search_failed', 'Live search failed. Use Apply filters.'),
        shown: form.dataset.adminLogShownText || 'shown',
        when: form.dataset.adminLogWhenText || i18n('admin.logs.when', 'When'),
    };

    // Function `setLiveState` writes compact search progress text for screen readers and admins.
    /**
     * Set live state.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {string} message Message value.
     * @param {string} state Shared feedback state.
     */
    const setLiveState = (message, state) => {
        if (stateLabel) {
            stateLabel.dataset.uiState = state;
            stateLabel.textContent = message;
        }
    };

    // Function `setPage` updates the hidden page input used by filtered requests.
    /**
     * Set page.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {*} page Page number or page data.
     */
    const setPage = (page) => {
        if (pageInput) {
            pageInput.value = String(Math.max(1, Number(page) || 1));
        }
    };

    // Function `updateSeveritySummary` keeps the multi-select state readable during live filtering.
    /**
     * Update severity summary.
     *
     * Used by browser-side gallery behavior.
     */
    const updateSeveritySummary = () => {
        const severityField = form.querySelector('[data-admin-log-severity-filter]');
        const summary = form.querySelector('[data-admin-log-severity-summary]');
        const countBadge = form.querySelector('.admin-log-severity-count');
        if (!severityField || !summary) {
            return;
        }
        const checkedLabels = Array.from(severityField.querySelectorAll('input[type="checkbox"]:checked'))
            .map((input) => input.closest('label')?.textContent?.trim() || '')
            .filter((label) => label !== '');
        if (countBadge) {
            countBadge.textContent = String(checkedLabels.length);
            countBadge.hidden = checkedLabels.length === 0;
        }
        if (checkedLabels.length === 0) {
            summary.textContent = severityField.dataset.allText || i18n('admin.logs.severity_filter_all_summary', 'All severities are shown.');
            return;
        }
        const template = severityField.dataset.activeTemplate || i18n('admin.logs.severity_filter_active_summary', 'Active severities: {values}');
        summary.textContent = template.replace('{values}', checkedLabels.join(', '));
    };

    // Function `buildUrl` creates the filtered request URL used by normal and live requests.
    /**
     * Build url.
     *
     * Used by browser-side gallery behavior.
     *
     * @param {*} includeAjax Include ajax value.
     * @return {string} Text result for the caller.
     */
    const buildUrl = (includeAjax = true) => {
        // Variable `params` stores serialized filter controls from the visible form.
        const params = new URLSearchParams(new FormData(form));
        params.set('page', 'admin_logs');
        if (includeAjax) {
            params.set('ajax', '1');
        } else {
            params.delete('ajax');
        }
        for (const [key, value] of Array.from(params.entries())) {
            if (value === '') {
                params.delete(key);
            }
        }
        return `${form.getAttribute('action') || window.location.pathname}?${params.toString()}`;
    };

    // Function `ensureEmptyContainer` creates the no-results message holder when live filtering needs it.
    /**
     * Ensure empty container.
     *
     * Used by browser-side gallery behavior.
     *
     * @return {*} Result value for the caller.
     */
    const ensureEmptyContainer = () => {
        if (emptyContainer) {
            return emptyContainer;
        }
        // Variable `resultsPanel` stores the surrounding admin log results panel.
        const resultsPanel = document.querySelector('[data-admin-log-results]');
        emptyContainer = document.createElement('div');
        emptyContainer.dataset.adminLogEmpty = '';
        if (resultsPanel) {
            const tableWrap = resultsPanel.querySelector('.admin-log-table-wrap');
            resultsPanel.insertBefore(emptyContainer, tableWrap || null);
        }
        return emptyContainer;
    };

    // Function `refreshLogs` fetches matching rows without a full page navigation.
    /**
     * Refresh logs.
     *
     * Used by browser-side gallery behavior.
     */
    const refreshLogs = async () => {
        window.clearTimeout(debounceHandle);
        if (activeRequest) {
            activeRequest.abort();
        }
        const request = new AbortController();
        activeRequest = request;
        const generation = ++filterGeneration;
        const requestUrl = buildUrl(true);
        setLiveState(liveText.searching, 'working');
        try {
            // Variable `response` stores this steps working value.
            const response = await fetch(requestUrl, {
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
                signal: request.signal,
            });
            if (generation !== filterGeneration || request.signal.aborted) return;
            if (!response.ok) {
                setLiveState(liveText.failed, 'error');
                return;
            }
            // Variable `result` stores this steps working value.
            const result = await response.json();
            if (generation !== filterGeneration || request.signal.aborted) return;
            if (!result.ok) {
                setLiveState(liveText.failed, 'error');
                return;
            }
            tbody.innerHTML = result.rows_html || '';
            setupAdminLogStatusForms();
            setupAdminLogGroupMembers(tbody);
            setupAdminLogExports();
            setPage(result.log_page || 1);
            const resultUrl = new URL(requestUrl, window.location.href);
            resultUrl.searchParams.delete('ajax');
            resultUrl.searchParams.set('log_page', String(result.log_page || 1));
            if (countLabel) {
                countLabel.textContent = `(${result.count_text || `${Number(result.count || 0)} ${liveText.shown}`})`;
            }
            const noResults = Number(result.count || 0) === 0;
            const empty = ensureEmptyContainer();
            empty.innerHTML = noResults ? (result.empty_html || '<p>No log entries match the current filters.</p>') : '';
            empty.hidden = !noResults;
            const pagination = document.querySelector('[data-admin-log-pagination]');
            if (pagination && typeof result.pagination_html === 'string') {
                pagination.outerHTML = result.pagination_html;
            }
            if (timeSortLink) {
                const currentSort = result.time_sort === 'asc' ? 'asc' : 'desc';
                const nextSort = currentSort === 'desc' ? 'asc' : 'desc';
                timeSortLink.dataset.nextSort = nextSort;
                timeSortLink.textContent = `${liveText.when} ${currentSort === 'desc' ? '↓' : '↑'}`;
                const linkUrl = new URL(resultUrl);
                linkUrl.searchParams.set('time_sort', nextSort);
                linkUrl.searchParams.set('log_page', '1');
                timeSortLink.href = linkUrl.toString();
            }
            const diagnosticLink = document.querySelector('[data-admin-log-diagnostic-export]');
            if (diagnosticLink && typeof result.diagnostic_url === 'string') {
                diagnosticLink.href = result.diagnostic_url;
            }
            window.history.replaceState(null, '', resultUrl.toString());
            setLiveState(result.range_error || liveText.updated, result.range_error ? 'error' : 'success');
        } catch (error) {
            if (generation === filterGeneration && error.name !== 'AbortError') {
                setLiveState(liveText.failed, 'error');
            }
        } finally {
            if (generation === filterGeneration) activeRequest = null;
        }
    };

    // Function `scheduleRefresh` debounces typing so the server is not queried on every keystroke.
    /**
     * Schedule refresh.
     *
     * Used by browser-side gallery behavior.
     */
    const scheduleRefresh = () => {
        window.clearTimeout(debounceHandle);
        filterGeneration++;
        if (activeRequest) activeRequest.abort();
        setLiveState(liveText.searching, 'working');
        debounceHandle = window.setTimeout(refreshLogs, ADMIN_LOG_FILTER_DEBOUNCE_MILLISECONDS);
    };

    form.querySelectorAll('[data-admin-log-live-filter]').forEach((control) => {
        control.addEventListener('change', () => {
            if (control.name === 'time_range') {
                const customRange = form.querySelector('#admin-log-custom-range');
                if (customRange) {
                    customRange.hidden = control.value !== 'custom';
                    customRange.disabled = customRange.hidden;
                }
            }
            setPage(1);
            updateSeveritySummary();
            refreshLogs();
        });
    });
    if (searchInput) {
        searchInput.addEventListener('input', () => {
            setPage(1);
            scheduleRefresh();
        });
    }
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        window.clearTimeout(debounceHandle);
        setPage(1);
        refreshLogs();
    });
    if (timeSortLink) {
        timeSortLink.addEventListener('click', (event) => {
            event.preventDefault();
            const sortControl = form.querySelector('select[name="time_sort"]');
            if (sortControl) {
                sortControl.value = timeSortLink.dataset.nextSort === 'asc' ? 'asc' : 'desc';
            }
            setPage(1);
            refreshLogs();
        });
    }
    document.addEventListener('click', (event) => {
        const link = event.target.closest('[data-admin-log-page-link]');
        if (!link || !document.querySelector('[data-admin-log-results]')?.contains(link)) {
            return;
        }
        event.preventDefault();
        if (link.classList.contains('is-disabled')) {
            return;
        }
        setPage(link.dataset.adminLogPageLink || 1);
        refreshLogs();
    });
}
