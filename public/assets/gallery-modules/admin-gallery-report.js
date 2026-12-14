/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-gallery-report.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Handles complete Admin gallery overview report generation.
 *
 * Responsibilities:
 *   - Start report generation only after an explicit Admin action
 *   - Process database image rows through browser-driven Ajax batches
 *   - Convert the finished HTML response into a transient browser download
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
 *   2026-06-15
 */

import { i18n } from './admin-core.js?v=20261214-stage5b-qualification-r3';
import {
    ADMIN_GALLERY_REPORT_DEFAULT_TELEMETRY_DAYS,
    ADMIN_GALLERY_REPORT_MIN_TELEMETRY_DAYS,
    ADMIN_GALLERY_REPORT_MAX_TELEMETRY_DAYS,
    ADMIN_GALLERY_REPORT_REQUEST_ATTEMPT_LIMIT,
    ADMIN_GALLERY_REPORT_RETRY_BASE_DELAY_MS,
    ADMIN_GALLERY_REPORT_RETRY_BACKOFF_FACTOR,
    ADMIN_GALLERY_REPORT_RETRYABLE_HTTP_STATUSES,
} from './admin-interaction-policy.js?v=20260920-admin-interaction-policy-report-v2';

/**
 * Expected report response fields consumed by progress and download rendering.
 * JSON decoding does not validate this shape; the job runner checks completion before creating a download.
 * @typedef {Object} AdminGalleryReportPayload
 * @property {boolean} [ok] Explicit false marks a failed report action.
 * @property {'running'|'complete'|'error'|'missing'} [status] Server-owned report job state.
 * @property {number} [processed] Image database rows processed so far.
 * @property {number} [total] Total image database rows in the report job.
 * @property {number} [percent] Completion percentage; absent or zero uses the existing count-derived fallback.
 * @property {string} [message] Human-readable progress or error description.
 * @property {string} [error] Error description preferred over message on failure.
 * @property {string} [report_html] Complete downloadable HTML, required for successful completion.
 * @property {string} [filename] Suggested download name; absent values use the existing fallback.
 * @property {number} [report_bytes] Server byte count; a nonpositive value uses the generated Blob size.
 */

const reportObjectUrls = new WeakMap();

/**
 * Attach complete gallery overview report behavior.
 * @return {void} Attaches the report click handler to each valid report panel.
 */
export function setupAdminGalleryReport() {
    document.querySelectorAll('[data-admin-gallery-report]').forEach((panel) => {
        if (!(panel instanceof HTMLElement)) {
            return;
        }
        const button = panel.querySelector('[data-admin-gallery-report-button]');
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }
        button.addEventListener('click', () => {
            runAdminGalleryReport(panel, button);
        });
    });
}

/**
 * Run a complete gallery overview report job.
 *
 * @param {HTMLElement} panel Report control panel.
 * @param {HTMLButtonElement} button Button that started the job.
 * @return {Promise<void>} Resolves after the report job and its visible completion state are handled.
 */
async function runAdminGalleryReport(panel, button) {
    const endpoint = panel.dataset.generateUrl || '';
    const csrfToken = panel.dataset.csrfToken || '';
    const telemetryDays = readTelemetryDays(panel);
    if (!endpoint || !csrfToken) {
        updateGalleryReportStatus(panel, i18n('admin.gallery_report.progress_failed', 'Gallery report generation failed.'), 'error');
        return;
    }

    revokePreviousReportUrl(panel);
    clearGalleryReportResult(panel);
    const originalLabel = button.textContent || i18n('admin.gallery_report.generate_button', 'Generate complete report');
    button.disabled = true;
    button.textContent = i18n('admin.gallery_report.generate_button_running', 'Generating...');
    setGalleryReportProgress(panel, null, 0, 0, i18n('admin.gallery_report.progress_starting', 'Preparing database and runtime report.'));

    try {
        let payload = await postGalleryReportAction(endpoint, csrfToken, 'start', telemetryDays);
        while (payload && payload.status === 'running') {
            setGalleryReportProgressFromPayload(panel, payload, i18n('admin.gallery_report.progress_scanning', 'Processing image database rows and generated media metadata.'));
            payload = await postGalleryReportAction(endpoint, csrfToken, 'step', telemetryDays);
        }

        if (!payload || payload.ok === false || payload.status === 'error' || payload.status === 'missing') {
            throw new Error(payload?.error || payload?.message || i18n('admin.gallery_report.progress_failed', 'Gallery report generation failed.'));
        }

        if (payload.status !== 'complete' || typeof payload.report_html !== 'string' || payload.report_html === '') {
            throw new Error(i18n('admin.gallery_report.progress_missing_html', 'Gallery report completed without downloadable HTML.'));
        }

        createGalleryReportDownload(panel, payload.report_html, String(payload.filename || 'php-gallery-complete-overview.html'), Number(payload.report_bytes || 0));
        setGalleryReportProgressFromPayload(panel, payload, i18n('admin.gallery_report.progress_done', 'Complete gallery overview report generated.'));
    } catch (error) {
        setGalleryReportProgress(panel, null, 0, 0, error instanceof Error ? error.message : i18n('admin.gallery_report.progress_failed', 'Gallery report generation failed.'), 'error');
    } finally {
        button.disabled = false;
        button.textContent = originalLabel;
    }
}

/**
 * Read the selected telemetry window.
 *
 * @param {HTMLElement} panel Report control panel.
 * @return {number} Finite days clamped to browser policy; existing fractional values are not rounded.
 */
function readTelemetryDays(panel) {
    const input = panel.querySelector('[data-admin-gallery-report-telemetry-days]');
    const value = input instanceof HTMLSelectElement
        ? Number(input.value || ADMIN_GALLERY_REPORT_DEFAULT_TELEMETRY_DAYS)
        : ADMIN_GALLERY_REPORT_DEFAULT_TELEMETRY_DAYS;
    return Math.max(ADMIN_GALLERY_REPORT_MIN_TELEMETRY_DAYS, Math.min(
        ADMIN_GALLERY_REPORT_MAX_TELEMETRY_DAYS,
        Number.isFinite(value) ? value : ADMIN_GALLERY_REPORT_DEFAULT_TELEMETRY_DAYS
    ));
}

/**
 * POST one report generation action to the server.
 * Omit batch_size so the server's Core default controls work per step.
 *
 * @param {string} endpoint Ajax endpoint URL.
 * @param {string} csrfToken CSRF token emitted by the server.
 * @param {'start'|'step'} action Report action name.
 * @param {number} telemetryDays Telemetry window in days.
 * @return {Promise<AdminGalleryReportPayload|null>} Expected JSON payload or completed HTML adapter; rejects HTTP and JSON decoding failures.
 */
async function postGalleryReportAction(endpoint, csrfToken, action, telemetryDays) {
    const body = new FormData();
    body.set('csrf_token', csrfToken);
    body.set('action', action);
    body.set('telemetry_days', String(telemetryDays));

    const response = await fetchGalleryReportWithRetry(endpoint, body);
    if (!response.ok) {
        throw new Error(i18n('admin.gallery_report.progress_failed_http', 'Gallery report request failed.'));
    }

    if (response.headers.get('X-Gallery-Report-Complete') === '1') {
        return {
            ok: true,
            status: 'complete',
            report_html: await response.text(),
            filename: decodeURIComponent(response.headers.get('X-Gallery-Report-Filename') || 'php-gallery-complete-overview.html'),
            report_bytes: Number(response.headers.get('X-Gallery-Report-Bytes') || 0),
        };
    }

    try {
        return await response.json();
    } catch (error) {
        throw new Error(i18n('admin.gallery_report.progress_failed_json', 'Gallery report response was not valid JSON.'));
    }
}

/**
 * Send one report request with bounded retry/backoff for transient hosting failures.
 *
 * @param {string} endpoint Ajax endpoint URL.
 * @param {FormData} body Request body.
 * @return {Promise<Response>} Successful, non-retryable or final HTTP response; final transport errors reject unchanged.
 */
async function fetchGalleryReportWithRetry(endpoint, body) {
    const retryableStatuses = new Set(ADMIN_GALLERY_REPORT_RETRYABLE_HTTP_STATUSES);
    let lastError = null;

    for (let attempt = 0; attempt < ADMIN_GALLERY_REPORT_REQUEST_ATTEMPT_LIMIT; attempt += 1) {
        if (attempt > 0) {
            await new Promise(
                /**
                 * Resume this action after its bounded retry delay without scheduling another request directly.
                 * @param {function():void} resolve Continue the awaiting retry loop.
                 * @return {void} Schedules one backoff timer; the initial attempt bypasses this callback.
                 */
                (resolve) => {
                    window.setTimeout(resolve, ADMIN_GALLERY_REPORT_RETRY_BASE_DELAY_MS
                        * (ADMIN_GALLERY_REPORT_RETRY_BACKOFF_FACTOR ** (attempt - 1)));
                }
            );
        }
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                body,
                headers: {'Accept': 'application/json'},
            });
            if (response.ok || !retryableStatuses.has(response.status)
                || attempt === ADMIN_GALLERY_REPORT_REQUEST_ATTEMPT_LIMIT - 1) {
                return response;
            }
            lastError = new Error(`HTTP ${response.status}`);
        } catch (error) {
            lastError = error;
            if (attempt === ADMIN_GALLERY_REPORT_REQUEST_ATTEMPT_LIMIT - 1) {
                throw error;
            }
        }
    }

    throw lastError instanceof Error ? lastError : new Error('Gallery report request failed.');
}

/**
 * Update progress controls from an Ajax payload.
 *
 * @param {HTMLElement} panel Report control panel.
 * @param {AdminGalleryReportPayload|null} payload Expected server progress or completed-report fields.
 * @param {string} fallbackLabel Fallback label.
 * @return {void} Projects the payload into the report progress controls.
 */
function setGalleryReportProgressFromPayload(panel, payload, fallbackLabel) {
    const processed = Number(payload?.processed || 0);
    const total = Number(payload?.total || 0);
    const complete = payload?.status === 'complete';
    let percent = payload?.percent == null ? null : Number(payload.percent);
    if (complete) {
        percent = 100;
    } else if (!percent && total > 0) {
        percent = (processed / total) * 100;
    }
    const label = String(payload?.message || fallbackLabel);
    setGalleryReportProgress(panel, percent, processed, total, label, complete ? 'success' : 'info');
}

/**
 * Update the report generation progress indicator.
 *
 * @param {HTMLElement} panel Report control panel.
 * @param {number|null} percent Completion percentage when measured.
 * @param {number} processed Number of processed image rows.
 * @param {number} total Total image count.
 * @param {string} label Human-readable state.
 * @param {string} [state] Feedback presentation state.
 * @return {void} Updates progress, count, label, and status controls in the report panel.
 */
function setGalleryReportProgress(panel, percent, processed, total, label, state = 'info') {
    const progress = panel.querySelector('[data-admin-gallery-report-progress]');
    if (progress instanceof HTMLElement) {
        progress.hidden = state === 'error';
        progress.dataset.uiState = {
            success: 'complete',
            error: 'failed',
        }[state] || (percent === null ? 'preparing' : 'running');
    }
    const bar = panel.querySelector('[data-admin-gallery-report-progress-fill]');
    if (bar instanceof HTMLProgressElement) {
        if (percent === null || !Number.isFinite(percent)) {
            bar.removeAttribute('value');
        } else {
            bar.value = percent;
        }
    }
    const labelTarget = panel.querySelector('[data-admin-gallery-report-progress-label]');
    if (labelTarget) {
        labelTarget.textContent = label;
    }
    const countTarget = panel.querySelector('[data-admin-gallery-report-progress-count]');
    if (countTarget) {
        countTarget.textContent = total > 0 ? i18n('admin.gallery_report.progress_counts', '{processed} / {total} image database row(s)', {
            processed,
            total,
        }) : '';
    }
    updateGalleryReportStatus(panel, label, state);
}

/**
 * Update the report generation status line.
 *
 * @param {HTMLElement} panel Report control panel.
 * @param {string} label Human-readable state.
 * @param {string} state Feedback presentation state.
 * @return {void} Updates the report status element when present.
 */
function updateGalleryReportStatus(panel, label, state) {
    const status = panel.querySelector('[data-admin-gallery-report-status]');
    if (status) {
        status.textContent = label;
        status.dataset.uiState = state;
    }
}

/**
 * Remove the previous generated download link.
 *
 * @param {HTMLElement} panel Report control panel.
 * @return {void} Clears and hides any generated report result markup in the panel.
 */
function clearGalleryReportResult(panel) {
    const result = panel.querySelector('[data-admin-gallery-report-result]');
    if (result instanceof HTMLElement) {
        result.hidden = true;
        result.replaceChildren();
    }
}

/**
 * Build a browser-owned download for the generated HTML report.
 *
 * @param {HTMLElement} panel Report control panel.
 * @param {string} html Complete report HTML.
 * @param {string} filename Download filename.
 * @param {number} serverByteCount Server-side byte count.
 * @return {void} Creates a transient report object URL, renders the download link when the result region exists, and records the URL for cleanup.
 */
function createGalleryReportDownload(panel, html, filename, serverByteCount) {
    const blob = new Blob([html], {type: 'text/html;charset=utf-8'});
    const objectUrl = URL.createObjectURL(blob);
    reportObjectUrls.set(panel, objectUrl);

    const result = panel.querySelector('[data-admin-gallery-report-result]');
    if (!(result instanceof HTMLElement)) {
        return;
    }

    const title = document.createElement('strong');
    title.textContent = i18n('admin.gallery_report.download_ready', 'Report ready');

    const description = document.createElement('span');
    description.textContent = i18n('admin.gallery_report.download_ready_hint', 'The generated HTML report is available as a browser download. Nothing was saved on the server.');

    const link = document.createElement('a');
    link.className = 'ui-button ui-button--secondary';
    link.href = objectUrl;
    link.download = filename;
    link.textContent = i18n('admin.gallery_report.download_button', 'Download generated HTML');

    const meta = document.createElement('small');
    meta.className = 'muted';
    meta.textContent = i18n('admin.gallery_report.download_meta', '{filename}, {size}', {
        filename,
        size: formatBytes(serverByteCount > 0 ? serverByteCount : blob.size),
    });

    result.replaceChildren(title, description, link, meta);
    result.hidden = false;
    link.click();
}

/**
 * Revoke the previous object URL for this panel.
 *
 * @param {HTMLElement} panel Report control panel.
 * @return {void} Revokes and forgets the panel's previous report object URL when one exists.
 */
function revokePreviousReportUrl(panel) {
    const previousUrl = reportObjectUrls.get(panel);
    if (previousUrl) {
        URL.revokeObjectURL(previousUrl);
        reportObjectUrls.delete(panel);
    }
}

/**
 * Format a byte count for browser status text.
 *
 * @param {number} bytes Byte count.
 * @return {string} Human-readable size.
 */
function formatBytes(bytes) {
    const value = Math.max(0, Number.isFinite(bytes) ? bytes : 0);
    if (value < 1024) {
        return `${value.toFixed(0)} B`;
    }
    const units = ['KB', 'MB', 'GB', 'TB'];
    let current = value / 1024;
    let index = 0;
    while (current >= 1024 && index < units.length - 1) {
        current /= 1024;
        index += 1;
    }
    return `${current.toFixed(current >= 10 ? 1 : 2)} ${units[index]}`;
}
