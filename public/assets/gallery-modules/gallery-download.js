/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/gallery-download.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Runs progressive gallery downloads and assembles the final ZIP in the browser.
 *
 * Responsibilities:
 *   - Fetch and validate the authorized gallery download manifest
 *   - Stream source files sequentially into a standards-compliant ZIP writer
 *   - Prefer direct-to-disk File System Access output and bound Blob fallback memory
 *   - Expose measured progress, cancellation, retry, and safe error handling
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

import {ZipStreamWriter} from './zip-stream-writer.js?v=20260831-client-zip-v3-20261203-r1';

/**
 * Default memory warning threshold for Blob-based ZIP fallback.
 * @type {number}
 * Type: number. Units: bytes.
 * Scope: browser ZIP fallback estimate when no server threshold is supplied.
 * Consumers: galleryDownloadMemoryPolicy().
 * Rationale: warn before the fallback retains a large archive in browser memory.
 */
const DEFAULT_WARNING_BYTES = 256 * 1024 * 1024;
/**
 * Default hard memory estimate limit for Blob-based ZIP fallback.
 * @type {number}
 * Type: number. Units: bytes.
 * Scope: browser ZIP fallback estimate when no server limit is supplied.
 * Consumers: galleryDownloadMemoryPolicy().
 * Rationale: refuse archives whose estimated retained output exceeds this bound.
 */
const DEFAULT_MAX_MEMORY_BYTES = 512 * 1024 * 1024;
/**
 * Header carrying the short-lived capability for authorized progressive reads.
 * @type {string}
 * Type: string. Units: HTTP request header name.
 * Scope: same-origin manifest and file requests in the staged browser download.
 * Consumers: download-start capability validation and fetch request headers.
 * Rationale: keep bearer authority out of URL query strings and referrers. Value: `X-PHP-Gallery-Download-Capability`.
 */
const DOWNLOAD_CAPABILITY_HEADER = 'X-PHP-Gallery-Download-Capability';
/**
 * Maximum accepted capability string length.
 * @type {number}
 * Type: number. Units: characters.
 * Scope: untrusted capability metadata before attaching it to a request.
 * Consumers: validGalleryDownloadStart() and fetchGalleryDownloadEntry().
 * Rationale: bound client-side bearer metadata accepted from the start response.
 */
const MAX_DOWNLOAD_CAPABILITY_LENGTH = 4096;
/**
 * Minimum remaining capability lifetime required before starting a download.
 * @type {number}
 * Type: number. Units: seconds.
 * Scope: capability renewal decision immediately before progressive download.
 * Consumers: GalleryDownloadController.start().
 * Rationale: renew early enough to leave time for sequential file transfers.
 */
const CAPABILITY_RENEWAL_SAFETY_SECONDS = 30;
/**
 * Baseline ZIP directory/header allowance in the in-memory archive estimate.
 * @type {number}
 * Type: number. Units: bytes.
 * Scope: Blob fallback archive estimate.
 * Consumers: galleryDownloadMemoryPolicy().
 * Rationale: reserve baseline bytes for archive records even with no file names.
 */
const ZIP_FALLBACK_BASE_OVERHEAD_BYTES = 1024;
/**
 * Minimum estimated ZIP metadata allowance per file.
 * @type {number}
 * Type: number. Units: bytes per file.
 * Scope: Blob fallback archive estimate.
 * Consumers: galleryDownloadMemoryPolicy().
 * Rationale: retain a conservative floor for local and central entry records.
 */
const ZIP_ENTRY_MINIMUM_METADATA_BYTES = 512;
/**
 * Fixed estimated ZIP metadata allowance per file before its encoded name.
 * @type {number}
 * Type: number. Units: bytes per file.
 * Scope: Blob fallback archive estimate.
 * Consumers: galleryDownloadMemoryPolicy().
 * Rationale: account for fixed local and central directory fields.
 */
const ZIP_ENTRY_FIXED_METADATA_BYTES = 160;
/**
 * Name allowance multiplier for the conservative per-entry ZIP estimate.
 * @type {number}
 * Type: number. Units: estimated bytes per encoded name byte.
 * Scope: Blob fallback archive estimate.
 * Consumers: galleryDownloadMemoryPolicy().
 * Rationale: reserve space for duplicated UTF-8 names in local and central records.
 */
const ZIP_ENTRY_NAME_OVERHEAD_MULTIPLIER = 2;
/**
 * Delay before revoking the temporary Blob URL after the download click.
 * @type {number}
 * Type: number. Units: milliseconds.
 * Scope: Blob fallback URL lifecycle.
 * Consumers: GalleryDownloadController.createOutput().complete().
 * Rationale: allow the browser to begin consuming the clicked download URL.
 */
const BLOB_URL_REVOKE_DELAY_MILLISECONDS = 60000;

/** Stable error used when a progressive bearer capability must be renewed. */
class DownloadCapabilityRejectedError extends Error {
    /**
     * Create the stable client-side signal for an expired or rejected capability.
     * @returns {DownloadCapabilityRejectedError} The named error instance.
     */
    constructor() {
        super(tr('download.progress.authorization_expired', 'Download authorization expired. Retry to restart the download safely.'));
        this.name = 'DownloadCapabilityRejectedError';
    }
}

/**
 * Read the optional PHP Gallery translation dictionary from the browser global.
 * @returns {Record<string,string>} Available translated strings, or an empty map.
 */
function strings() {
    return globalThis.window?.PHP_GALLERY_I18N?.strings || {};
}

/**
 * Translate one key and interpolate named scalar replacement values.
 * @param {string} key Translation dictionary key.
 * @param {string} fallback Text used when the key is unavailable.
 * @param {Record<string,string|number>} [replacements={}] Values replacing matching `{name}` markers.
 * @returns {string} Translated or fallback text with replacements applied.
 */
function tr(key, fallback, replacements = {}) {
    let text = String(strings()[key] ?? fallback);
    Object.entries(replacements).forEach(([name, value]) => {
        text = text.replaceAll(`{${name}}`, String(value));
    });
    return text;
}

/**
 * Format a byte count using binary units for download progress text.
 * @param {number} bytes Nonnegative byte count to display.
 * @returns {string} Human-readable byte count using B, KiB, MiB, GiB, or TiB.
 */
function formatBytes(bytes) {
    const value = Number(bytes) || 0;
    if (value < 1024) return `${value} B`;
    const units = ['KiB', 'MiB', 'GiB', 'TiB'];
    let scaled = value;
    let index = -1;
    do {
        scaled /= 1024;
        index += 1;
    } while (scaled >= 1024 && index < units.length - 1);
    return `${scaled >= 10 ? scaled.toFixed(1) : scaled.toFixed(2)} ${units[index]}`;
}

/**
 * Validate the untrusted file list and aggregate values in a download manifest.
 * @param {unknown} payload Candidate JSON response body; a valid object has
 *   `ok:true`, numeric `total_files` and `total_bytes`, and `files` entries
 *   containing string `name`/`url` and nonnegative integer `size` fields.
 * @returns {boolean} True only for a safe, unique-name manifest with consistent totals.
 */
export function validGalleryDownloadManifest(payload) {
    if (!payload || payload.ok !== true || !Array.isArray(payload.files)) return false;
    if (!Number.isSafeInteger(payload.total_files) || payload.total_files < 0) return false;
    if (!Number.isSafeInteger(payload.total_bytes) || payload.total_bytes < 0) return false;
    if (payload.total_files !== payload.files.length) return false;
    const usedNames = new Set();
    let sum = 0;
    for (const entry of payload.files) {
        if (!entry || typeof entry.name !== 'string' || entry.name.length === 0 || typeof entry.url !== 'string') return false;
        if (!Number.isSafeInteger(entry.size) || entry.size < 0) return false;
        const parts = entry.name.split('/');
        if (entry.name.startsWith('/')
            || entry.name.includes('\\')
            || entry.name.includes(':')
            || /[\u0000-\u001f\u007f]/u.test(entry.name)
            || parts.some((part) => part === '' || part === '.' || part === '..')) return false;
        const nameKey = entry.name.toLocaleLowerCase('en-US');
        if (usedNames.has(nameKey)) return false;
        usedNames.add(nameKey);
        sum += entry.size;
        if (!Number.isSafeInteger(sum)) return false;
    }
    return sum === payload.total_bytes;
}

/**
 * Validate the Stage 3 response before using its capability or manifest URL.
 * @param {unknown} payload Candidate JSON response body; a valid object has
 *   a string `capability`, integer `issued_at`/`expires_at`, header transport
 *   metadata, and a same-origin `manifest_url`.
 * @returns {boolean} True for an unexpired, bounded capability and same-origin HTTP(S) manifest URL.
 */
export function validGalleryDownloadStart(payload) {
    if (!payload || payload.ok !== true) return false;
    if (typeof payload.capability !== 'string' || payload.capability.length < 32 || payload.capability.length > MAX_DOWNLOAD_CAPABILITY_LENGTH) return false;
    if (!Number.isSafeInteger(payload.issued_at) || !Number.isSafeInteger(payload.expires_at) || payload.expires_at <= payload.issued_at) return false;
    if (payload.expires_at <= Math.floor(Date.now() / 1000)) return false;
    if (payload.capability_transport?.type !== 'header' || payload.capability_transport?.header !== DOWNLOAD_CAPABILITY_HEADER) return false;
    if (typeof payload.manifest_url !== 'string' || payload.manifest_url.length === 0) return false;

    try {
        const baseUrl = globalThis.location?.href || 'https://gallery.invalid/';
        const manifestUrl = new URL(payload.manifest_url, baseUrl);
        const baseOrigin = new URL(baseUrl).origin;
        return ['http:', 'https:'].includes(manifestUrl.protocol) && manifestUrl.origin === baseOrigin;
    } catch (_) {
        return false;
    }
}


/**
 * Estimate ZIP output memory and decide warning/admission for the browser fallback.
 * @param {{total_bytes?:number,memory_fallback_warning_bytes?:number,memory_fallback_max_bytes?:number,files?:Array<{name?:string}>}} payload Validated manifest metadata or a partial policy probe.
 * @param {boolean} [directStreaming=supportsDirectFileStreaming()] Whether output streams directly to a file handle.
 * @returns {{directStreaming:boolean,estimatedArchiveBytes:number,warning:boolean,allowed:boolean}} Estimate and fallback decisions.
 */
export function galleryDownloadMemoryPolicy(payload, directStreaming = supportsDirectFileStreaming()) {
    const warningLimit = Number(payload?.memory_fallback_warning_bytes) || DEFAULT_WARNING_BYTES;
    const hardLimit = Number(payload?.memory_fallback_max_bytes) || DEFAULT_MAX_MEMORY_BYTES;
    const sourceBytes = Number(payload?.total_bytes) || 0;
    const encoder = new TextEncoder();
    let zipOverheadBytes = ZIP_FALLBACK_BASE_OVERHEAD_BYTES;
    for (const entry of payload?.files || []) {
        const nameBytes = encoder.encode(String(entry?.name || '')).byteLength;
        zipOverheadBytes += Math.max(
            ZIP_ENTRY_MINIMUM_METADATA_BYTES,
            ZIP_ENTRY_FIXED_METADATA_BYTES
                + (ZIP_ENTRY_NAME_OVERHEAD_MULTIPLIER * nameBytes),
        );
    }
    const estimated = sourceBytes + zipOverheadBytes;
    const estimatedArchiveBytes = Number.isSafeInteger(estimated) ? estimated : Number.POSITIVE_INFINITY;
    return {
        directStreaming,
        estimatedArchiveBytes,
        warning: !directStreaming && estimatedArchiveBytes > warningLimit,
        allowed: directStreaming || estimatedArchiveBytes <= hardLimit,
    };
}

/**
 * Fetch one same-origin file response using the current capability header.
 * @param {{name:string,url:string,size:number}} entry Validated manifest file metadata.
 * @param {AbortSignal} signal Signal controlling cancellation of this request.
 * @param {function(string,RequestInit):Promise<Response>} [fetchImpl=globalThis.fetch] Fetch implementation used by the fixture or browser.
 * @param {string} [capability=''] Current bearer capability; omitted for legacy responses.
 * @returns {Promise<Response>} Successful response with a readable body and matching declared length when provided.
 * @throws {DownloadCapabilityRejectedError} If the capability is malformed or the server rejects it with 403.
 * @throws {Error} If the URL is cross-origin/unsupported, the response fails, or its declared length differs.
 */
export async function fetchGalleryDownloadEntry(entry, signal, fetchImpl = globalThis.fetch, capability = '') {
    const baseUrl = globalThis.location?.href || 'https://gallery.invalid/';
    const targetUrl = new URL(entry.url, baseUrl);
    const baseOrigin = new URL(baseUrl).origin;
    if (!['http:', 'https:'].includes(targetUrl.protocol) || targetUrl.origin !== baseOrigin) {
        throw new Error(tr('download.progress.file_failed', 'Could not download {name}.', {name: entry.name}));
    }
    if (capability !== '' && (typeof capability !== 'string' || capability.length > MAX_DOWNLOAD_CAPABILITY_LENGTH)) {
        throw new DownloadCapabilityRejectedError();
    }

    const request = {
        credentials: 'same-origin',
        referrerPolicy: 'no-referrer',
        signal,
    };
    if (capability !== '') {
        request.headers = {[DOWNLOAD_CAPABILITY_HEADER]: capability};
    }
    const response = await fetchImpl(entry.url, request);
    if (response.status === 403 && capability !== '') {
        throw new DownloadCapabilityRejectedError();
    }
    if (!response.ok || !response.body) {
        throw new Error(tr('download.progress.file_failed', 'Could not download {name}.', {name: entry.name}));
    }
    const declaredLength = response.headers.get('Content-Length');
    if (declaredLength !== null && Number(declaredLength) !== entry.size) {
        throw new Error(tr('download.progress.file_failed', 'Could not download {name}.', {name: entry.name}));
    }
    return response;
}

/** Retain ZIP chunks in memory for the bounded Blob fallback. */
class MemorySink {
    /**
     * Initialize an empty in-memory ZIP sink.
     * @returns {MemorySink} The initialized sink instance.
     */
    constructor() {
        this.chunks = [];
        this.size = 0;
    }

    /**
     * Copy one ZIP chunk into the retained output buffer.
     * @param {Uint8Array} bytes Chunk emitted by ZipStreamWriter.
     * @returns {Promise<void>} Resolves after the copied chunk is retained.
     */
    async write(bytes) {
        const copy = bytes.slice();
        this.chunks.push(copy);
        this.size += copy.byteLength;
    }

    /**
     * Combine retained chunks into an application/zip Blob.
     * @returns {Blob} Complete in-memory ZIP archive.
     */
    toBlob() {
        return new Blob(this.chunks, {type: 'application/zip'});
    }

    /**
     * Release all retained chunks and reset the tracked byte count.
     * @returns {void} Clears this sink's in-memory archive state.
     */
    discard() {
        this.chunks.length = 0;
        this.size = 0;
    }
}

/**
 * Check for the browser APIs used to stream output directly to a file.
 * @returns {boolean} True when both File System Access and writable-stream APIs are available.
 */
function supportsDirectFileStreaming() {
    return typeof window.showSaveFilePicker === 'function' && typeof window.WritableStream === 'function';
}

/**
 * Create and attach the hidden dialog used by the progressive download flow.
 * @returns {HTMLDialogElement} The attached download dialog and its controls.
 */
function createPanel() {
    const dialog = document.createElement('dialog');
    dialog.className = 'gallery-download-dialog';
    dialog.hidden = true;
    dialog.setAttribute('aria-labelledby', 'gallery-download-title');
    dialog.setAttribute('aria-describedby', 'gallery-download-status');
    dialog.innerHTML = `
        <section class="gallery-download-panel">
            <header class="gallery-download-header">
                <span class="gallery-download-icon" aria-hidden="true">&#8595;</span>
                <div class="gallery-download-heading-copy">
                    <h2 id="gallery-download-title"></h2>
                    <p class="gallery-download-summary" data-download-summary></p>
                </div>
            </header>
            <p class="gallery-download-warning" data-download-warning hidden></p>
            <div class="gallery-download-progress-wrap" data-download-progress-wrap hidden>
                <progress data-download-progress max="1" value="0"></progress>
                <div class="gallery-download-progress-text" data-download-progress-text></div>
                <div class="gallery-download-current" data-download-current></div>
            </div>
            <p class="gallery-download-status" id="gallery-download-status" data-download-status aria-live="polite"></p>
            <div class="gallery-download-actions">
                <button type="button" class="button" data-download-start></button>
                <button type="button" class="button secondary" data-download-retry hidden></button>
                <button type="button" class="button secondary" data-download-cancel></button>
                <button type="button" class="button secondary" data-download-close hidden></button>
            </div>
        </section>`;
    document.body.appendChild(dialog);
    return dialog;
}

/** Own the download dialog, request lifecycle, progress, and output sinks. */
class GalleryDownloadController {
    /**
     * Bind dialog controls and initialize download state.
     * @param {HTMLDialogElement} panel Dialog containing the required download controls.
     * @returns {GalleryDownloadController} The initialized controller instance.
     */
    constructor(panel) {
        this.panel = panel;
        this.title = panel.querySelector('#gallery-download-title');
        this.summary = panel.querySelector('[data-download-summary]');
        this.warning = panel.querySelector('[data-download-warning]');
        this.progressWrap = panel.querySelector('[data-download-progress-wrap]');
        this.progress = panel.querySelector('[data-download-progress]');
        this.progressText = panel.querySelector('[data-download-progress-text]');
        this.current = panel.querySelector('[data-download-current]');
        this.status = panel.querySelector('[data-download-status]');
        this.startButton = panel.querySelector('[data-download-start]');
        this.retryButton = panel.querySelector('[data-download-retry]');
        this.cancelButton = panel.querySelector('[data-download-cancel]');
        this.closeButton = panel.querySelector('[data-download-close]');
        this.manifest = null;
        this.startUrl = '';
        this.capability = '';
        this.capabilityExpiresAt = 0;
        this.abortController = null;
        this.activeSink = null;
        this.activeWritable = null;
        this.running = false;
        this.returnFocus = null;

        this.startButton.addEventListener('click', () => this.start().catch((error) => this.fail(error)));
        this.retryButton.addEventListener('click', () => {
            if (this.startUrl === '') return;
            this.prepare(this.startUrl, false).catch((error) => this.fail(error));
        });
        this.cancelButton.addEventListener('click', () => this.cancel());
        this.closeButton.addEventListener('click', () => this.close());
        panel.addEventListener('cancel', (event) => {
            event.preventDefault();
            if (this.running) this.cancel(); else this.close();
        });
        panel.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && typeof panel.showModal !== 'function') {
                event.preventDefault();
                if (this.running) this.cancel(); else this.close();
            }
        });
        panel.addEventListener('click', (event) => {
            if (event.target !== panel || this.running) return;
            const bounds = panel.getBoundingClientRect();
            const insidePanel = event.clientX >= bounds.left
                && event.clientX <= bounds.right
                && event.clientY >= bounds.top
                && event.clientY <= bounds.bottom;
            if (!insidePanel) this.close();
        });
    }

    /**
     * Reveal the dialog, set the body presentation state, and focus Cancel.
     * @returns {void} Updates dialog visibility and focus.
     */
    show() {
        this.panel.hidden = false;
        document.body.classList.add('gallery-download-modal-open');
        if (typeof this.panel.showModal === 'function') {
            if (!this.panel.open) this.panel.showModal();
        } else {
            this.panel.setAttribute('open', '');
        }
        this.cancelButton.focus();
    }

    /**
     * Close an idle dialog, clear its current authorization, and restore focus.
     * @returns {void} Does nothing while a download is running.
     */
    close() {
        if (this.running) return;
        if (typeof this.panel.close === 'function' && this.panel.open) {
            this.panel.close();
        } else {
            this.panel.removeAttribute('open');
        }
        this.panel.hidden = true;
        document.body.classList.remove('gallery-download-modal-open');
        this.manifest = null;
        this.startUrl = '';
        this.capability = '';
        this.capabilityExpiresAt = 0;
        const returnFocus = this.returnFocus;
        this.returnFocus = null;
        if (returnFocus && returnFocus.isConnected && typeof returnFocus.focus === 'function') {
            returnFocus.focus();
        }
    }

    /**
     * Restore the initial button visibility and Cancel label.
     * @returns {void} Updates dialog action controls.
     */
    resetButtons() {
        this.startButton.hidden = true;
        this.retryButton.hidden = true;
        this.cancelButton.hidden = false;
        this.cancelButton.textContent = tr('download.progress.cancel', 'Cancel');
        this.closeButton.hidden = true;
    }

    /**
     * Obtain and validate a fresh capability and manifest for a start URL.
     * @param {string} startUrl Same-origin Stage 3 POST endpoint.
     * @param {boolean} [rememberFocus=true] Whether to remember the active element for later dialog close.
     * @returns {Promise<void>} Resolves when the manifest is ready or the UI has handled cancellation/empty/refused output.
     * @throws {Error} Rejects for invalid URLs, failed requests, rejected capability, or an invalid manifest.
     */
    async prepare(startUrl, rememberFocus = true) {
        if (rememberFocus) {
            this.returnFocus = document.activeElement;
        }
        this.abortController?.abort();
        const prepareController = new AbortController();
        this.abortController = prepareController;
        this.startUrl = startUrl;
        this.manifest = null;
        this.capability = '';
        this.capabilityExpiresAt = 0;
        this.running = true;
        this.resetButtons();
        this.title.textContent = tr('gallery.download', 'Download gallery');
        this.summary.textContent = '';
        this.warning.hidden = true;
        this.progressWrap.hidden = true;
        this.status.textContent = tr('download.progress.preparing', 'Preparing download...');
        this.show();

        try {
            const baseUrl = globalThis.location?.href || 'https://gallery.invalid/';
            const resolvedStartUrl = new URL(startUrl, baseUrl);
            if (!['http:', 'https:'].includes(resolvedStartUrl.protocol) || resolvedStartUrl.origin !== new URL(baseUrl).origin) {
                throw new Error(tr('download.progress.failed', 'Download failed'));
            }

            const startResponse = await fetch(resolvedStartUrl.toString(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Accept': 'application/json'},
                referrerPolicy: 'no-referrer',
                signal: prepareController.signal,
            });
            let startPayload = null;
            try {
                startPayload = await startResponse.json();
            } catch (_) {
                throw new Error(tr('download.progress.failed', 'Download failed'));
            }
            if (!startResponse.ok || startPayload?.ok !== true) {
                throw new Error(String(startPayload?.error || tr('download.progress.failed', 'Download failed')));
            }
            if (!validGalleryDownloadStart(startPayload)) {
                throw new Error(tr('download.progress.failed', 'Download failed'));
            }

            this.capability = startPayload.capability;
            this.capabilityExpiresAt = startPayload.expires_at;
            const response = await fetch(startPayload.manifest_url, {
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    [DOWNLOAD_CAPABILITY_HEADER]: this.capability,
                },
                referrerPolicy: 'no-referrer',
                signal: prepareController.signal,
            });
            let payload = null;
            try {
                payload = await response.json();
            } catch (_) {
                throw new Error(tr('download.progress.invalid_manifest', 'The server returned an invalid download manifest.'));
            }
            if (response.status === 403) {
                throw new DownloadCapabilityRejectedError();
            }
            if (!response.ok || payload?.ok !== true) {
                throw new Error(String(payload?.error || tr('download.progress.failed', 'Download failed')));
            }
            if (!validGalleryDownloadManifest(payload)) {
                throw new Error(tr('download.progress.invalid_manifest', 'The server returned an invalid download manifest.'));
            }
            this.manifest = payload;
            this.summary.textContent = `${tr('download.progress.files', '{count} files', {count: payload.total_files})} \u00B7 ${formatBytes(payload.total_bytes)}`;
            if (payload.total_files === 0) {
                this.status.textContent = tr('download.progress.empty', 'This gallery has no downloadable files.');
                this.cancelButton.hidden = true;
                this.closeButton.hidden = false;
                this.closeButton.textContent = tr('download.progress.close', 'Close');
                this.closeButton.focus();
                return;
            }

            const memoryPolicy = galleryDownloadMemoryPolicy(payload);
            if (!memoryPolicy.allowed) {
                this.warning.hidden = false;
                this.warning.textContent = tr('download.progress.memory_too_large', 'Your browser cannot efficiently create an archive this large. Use a Chromium-based browser with direct file saving support.');
                this.status.textContent = this.warning.textContent;
                this.cancelButton.hidden = true;
                this.closeButton.hidden = false;
                this.closeButton.textContent = tr('download.progress.close', 'Close');
                this.closeButton.focus();
                return;
            }
            if (memoryPolicy.warning) {
                this.warning.hidden = false;
                this.warning.textContent = tr('download.progress.memory_warning', 'This browser cannot stream the ZIP directly to disk, so it must temporarily keep the archive in memory.');
            }
            this.status.textContent = '';
            this.startButton.hidden = false;
            this.startButton.textContent = tr('download.progress.start', 'Save ZIP and start');
            this.startButton.focus();
        } catch (error) {
            if (error?.name === 'AbortError') {
                this.showCancelled();
                return;
            }
            throw error;
        } finally {
            if (this.abortController === prepareController) {
                this.abortController = null;
                this.running = false;
            }
        }
    }

    /**
     * Choose direct file output or the in-memory Blob fallback.
     * @returns {Promise<{sink:{write:function(Uint8Array):Promise<void>},complete:function():Promise<void>,abort:function():Promise<void>,memory:boolean}>} Sink and lifecycle callbacks for the selected output path.
     * @throws {Error} Rejects if the user agent cannot create the selected output handle or writable stream.
     */
    async createOutput() {
        if (supportsDirectFileStreaming()) {
            const handle = await window.showSaveFilePicker({
                suggestedName: this.manifest.filename || 'gallery.zip',
                types: [{description: 'ZIP archive', accept: {'application/zip': ['.zip']}}],
            });
            const writable = await handle.createWritable({keepExistingData: false});
            this.activeWritable = writable;
            return {
                sink: {write: (bytes) => writable.write(bytes)},
                complete: () => writable.close(),
                abort: async () => {
                    if (typeof writable.abort === 'function') await writable.abort();
                },
                memory: false,
            };
        }

        const sink = new MemorySink();
        this.activeSink = sink;
        return {
            sink,
            complete: async () => {
                const blob = sink.toBlob();
                const url = URL.createObjectURL(blob);
                try {
                    const anchor = document.createElement('a');
                    anchor.href = url;
                    anchor.download = this.manifest.filename || 'gallery.zip';
                    anchor.hidden = true;
                    document.body.appendChild(anchor);
                    anchor.click();
                    anchor.remove();
                } finally {
                    setTimeout(
                        () => URL.revokeObjectURL(url),
                        BLOB_URL_REVOKE_DELAY_MILLISECONDS,
                    );
                }
            },
            abort: async () => sink.discard(),
            memory: true,
        };
    }

    /**
     * Renew near-expiry authority or stream all manifest files into a ZIP output.
     * @returns {Promise<void>} Resolves after UI completion/cancellation; returns immediately if already running or no manifest exists.
     * @throws {Error} Rejects on fetch, stream, ZIP, or output failure after aborting partial output.
     */
    async start() {
        if (this.running || !this.manifest) return;
        const nowSeconds = Math.floor(Date.now() / 1000);
        if (this.capability === '' || this.capabilityExpiresAt <= nowSeconds + CAPABILITY_RENEWAL_SAFETY_SECONDS) {
            await this.prepare(this.startUrl, false);
            return;
        }
        this.running = true;
        this.resetButtons();
        this.startButton.hidden = true;
        this.retryButton.hidden = true;
        this.progressWrap.hidden = false;
        this.progress.max = Math.max(1, this.manifest.total_bytes);
        this.progress.value = 0;
        this.progressText.textContent = `0 / ${formatBytes(this.manifest.total_bytes)}`;
        this.current.textContent = '';
        this.status.textContent = tr('download.progress.downloading', 'Downloading files');
        this.abortController = new AbortController();

        let output = null;
        let downloaded = 0;
        let completedFiles = 0;
        try {
            output = await this.createOutput();
            const writer = new ZipStreamWriter(output.sink);
            for (const entry of this.manifest.files) {
                if (this.abortController.signal.aborted) throw new DOMException('Aborted', 'AbortError');
                this.current.textContent = tr('download.progress.current', 'Current: {name}', {name: entry.name});
                const response = await fetchGalleryDownloadEntry(entry, this.abortController.signal, globalThis.fetch, this.capability);
                await writer.addReadable(entry.name, entry.size, response.body, (chunkBytes) => {
                    downloaded += chunkBytes;
                    this.progress.value = Math.min(downloaded, this.manifest.total_bytes);
                    this.progressText.textContent = `${formatBytes(Math.min(downloaded, this.manifest.total_bytes))} / ${formatBytes(this.manifest.total_bytes)} \u00B7 ${tr('download.progress.file_count', '{done} / {total} files', {done: completedFiles, total: this.manifest.total_files})}`;
                });
                completedFiles += 1;
                this.progressText.textContent = `${formatBytes(downloaded)} / ${formatBytes(this.manifest.total_bytes)} \u00B7 ${tr('download.progress.file_count', '{done} / {total} files', {done: completedFiles, total: this.manifest.total_files})}`;
            }
            this.status.textContent = tr('download.progress.finalizing', 'Finalizing archive');
            await writer.finalize();
            this.status.textContent = tr('download.progress.saving', 'Saving');
            await output.complete();
            this.status.textContent = tr('download.progress.complete', 'Download complete');
            this.current.textContent = '';
            this.progress.value = this.manifest.total_bytes;
            this.cancelButton.hidden = true;
            this.closeButton.hidden = false;
            this.closeButton.textContent = tr('download.progress.close', 'Close');
            this.closeButton.focus();
        } catch (error) {
            if (output) {
                try { await output.abort(); } catch (_) {}
            }
            if (error?.name === 'AbortError') {
                this.showCancelled();
            } else {
                throw error;
            }
        } finally {
            this.running = false;
            this.abortController = null;
            this.activeSink = null;
            this.activeWritable = null;
        }
    }

    /**
     * Present the cancelled state and expose Retry and Close actions.
     * @returns {void} Updates status, buttons, and focus.
     */
    showCancelled() {
        this.status.textContent = tr('download.progress.cancelled', 'Download cancelled.');
        this.current.textContent = '';
        this.cancelButton.hidden = true;
        this.retryButton.hidden = false;
        this.retryButton.textContent = tr('download.progress.retry', 'Retry');
        this.closeButton.hidden = false;
        this.closeButton.textContent = tr('download.progress.close', 'Close');
        this.retryButton.focus();
    }

    /**
     * Abort the active request or close the dialog when idle.
     * @returns {void} Signals cancellation through the current AbortController.
     */
    cancel() {
        if (!this.running) {
            this.close();
            return;
        }
        this.abortController?.abort();
    }

    /**
     * Present a safe failure message and expose retry/close controls.
     * @param {unknown} error Rejected value from preparation, transfer, ZIP, or output.
     * @returns {void} Updates the dialog and clears stale capability after authorization rejection.
     */
    fail(error) {
        this.running = false;
        this.abortController?.abort();
        this.status.textContent = `${tr('download.progress.failed', 'Download failed')}: ${String(error?.message || error)}`;
        this.current.textContent = '';
        this.startButton.hidden = true;
        this.cancelButton.hidden = true;
        if (error?.name === 'DownloadCapabilityRejectedError') {
            this.manifest = null;
            this.capability = '';
            this.capabilityExpiresAt = 0;
        }
        this.retryButton.hidden = this.startUrl === '';
        this.retryButton.textContent = tr('download.progress.retry', 'Retry');
        this.closeButton.hidden = false;
        this.closeButton.textContent = tr('download.progress.close', 'Close');
        (this.retryButton.hidden ? this.closeButton : this.retryButton).focus();
    }
}

let controller = null;

/**
 * Progressively enhance Stage 4 POST fallback controls with the Stage 3 browser ZIP flow.
 *
 * The server-rendered form remains authoritative when JavaScript is unavailable.
 * Once this module is active, every activation of the download submit control is
 * intercepted so modifier keys cannot accidentally enter the expensive legacy path.
 * @returns {void} Installs one controller and one activation handler per matching control.
 */
export function setupGalleryDownload() {
    const controls = Array.from(document.querySelectorAll('[data-gallery-download][data-gallery-download-start-url]'));
    if (controls.length === 0) return;
    if (!controller) controller = new GalleryDownloadController(createPanel());
    controls.forEach((control) => {
        if (control.dataset.galleryDownloadReady === '1') return;
        control.dataset.galleryDownloadReady = '1';
        /** Intercept one progressive download activation and keep legacy POST as the no-JavaScript fallback. */
        const activate = (event) => {
            event.preventDefault();
            controller.prepare(control.dataset.galleryDownloadStartUrl).catch((error) => controller.fail(error));
        };
        if (control.form) {
            control.form.addEventListener('submit', activate);
        } else {
            control.addEventListener('click', activate);
        }
    });
}
