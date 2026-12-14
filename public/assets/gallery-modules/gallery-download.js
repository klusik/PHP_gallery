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
/**
 * Maximum number of archive file rows rendered after disclosure expansion.
 * @type {number}
 * Type: number. Units: file rows.
 * Scope: lazy client rendering of validated manifest file details.
 * Consumers: GalleryDownloadController.renderFileList().
 * Rationale: keep large archive summaries bounded while showing a useful sample.
 */
const MAX_VISIBLE_ARCHIVE_PATHS = 100;
/**
 * Minimum delay between progress DOM updates while source chunks arrive.
 * @type {number}
 * Type: number. Units: milliseconds.
 * Scope: live source transfer progress presentation.
 * Consumers: GalleryDownloadController.updateTransferProgress().
 * Rationale: prevent one layout update for each stream chunk.
 */
const PROGRESS_RENDER_INTERVAL_MILLISECONDS = 100;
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
    const text = String(strings()[key] ?? fallback);
    /**
     * Substitute one original placeholder without rescanning inserted text.
     * @param {string} marker Literal placeholder text from the source template.
     * @param {string} name Placeholder key without braces.
     * @returns {string} Replacement value or original unmatched placeholder.
     */
    const replacePlaceholder = (marker, name) => (
        Object.hasOwn(replacements, name) ? String(replacements[name]) : marker
    );
    return text.replace(/\{([^{}]+)\}/gu, replacePlaceholder);
}

/**
 * Resolve the currently rendered interface locale for browser number formatting.
 * @returns {string|undefined} Document language, browser language, or locale default.
 */
function browserLocale() {
    return globalThis.document?.documentElement?.lang
        || globalThis.navigator?.language
        || undefined;
}

/**
 * Format a nonnegative integer count using the current interface locale.
 * @param {number} count Nonnegative integer file or type count.
 * @returns {string} Locale-formatted count without pluralized wording.
 */
function formatCount(count) {
    const value = Math.max(0, Math.trunc(Number(count) || 0));
    return new Intl.NumberFormat(browserLocale(), {maximumFractionDigits: 0}).format(value);
}

/**
 * Format a byte count using binary units for download progress text.
 * @param {number} bytes Nonnegative byte count to display.
 * @returns {string} Human-readable byte count using B, KiB, MiB, GiB, or TiB.
 */
function formatBytes(bytes) {
    const value = Number(bytes) || 0;
    const locale = browserLocale();
    if (value < 1024) {
        return `${new Intl.NumberFormat(locale, {maximumFractionDigits: 0}).format(value)} B`;
    }
    const units = ['KiB', 'MiB', 'GiB', 'TiB'];
    let scaled = value;
    let index = -1;
    do {
        scaled /= 1024;
        index += 1;
    } while (scaled >= 1024 && index < units.length - 1);
    const digits = scaled >= 10 ? 1 : 2;
    const formatted = new Intl.NumberFormat(locale, {
        minimumFractionDigits: 0,
        maximumFractionDigits: digits,
    }).format(scaled);
    return `${formatted} ${units[index]}`;
}

/**
 * Validate the untrusted file list and aggregate values in a download manifest.
 * @param {unknown} payload Candidate JSON response body; a valid object has
 *   `ok:true`, numeric `total_files` and `total_bytes`, and `files` entries
 *   containing string `name`/`url` and nonnegative integer `size` fields.
 *   Optional `width` and `height` values are displayed only when both are
 *   positive safe integers.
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
        this.filenameCaption = panel.querySelector('[data-download-filename-caption]');
        this.filename = panel.querySelector('[data-download-filename]');
        this.fileCount = panel.querySelector('[data-download-file-count]');
        this.sourceSize = panel.querySelector('[data-download-source-size]');
        this.contents = panel.querySelector('[data-download-contents]');
        this.fileList = panel.querySelector('[data-download-files]');
        this.filesMore = panel.querySelector('[data-download-files-more]');
        this.startButton = panel.querySelector('[data-download-start]');
        this.retryButton = panel.querySelector('[data-download-retry]');
        this.cancelButton = panel.querySelector('[data-download-cancel]');
        this.closeButton = panel.querySelector('[data-download-close]');
        this.manifest = null;
        this.startUrl = '';
        this.capability = '';
        this.capabilityExpiresAt = 0;
        this.abortController = null;
        this.phase = 'idle';
        this.returnFocus = null;
        this.operationId = 0;
        this.lastProgressRenderAt = 0;
        this.fallbackModalOpen = false;
        this.fallbackModalToken = 0;

        this.startButton.addEventListener('click', () => this.start());
        this.retryButton.addEventListener('click', () => {
            if (this.startUrl === '' || !['failed', 'cancelled'].includes(this.phase)) return;
            this.prepare(this.startUrl, false);
        });
        this.cancelButton.addEventListener('click', () => this.cancel());
        this.closeButton.addEventListener('click', () => this.close());
        this.contents?.addEventListener('toggle', () => {
            if (this.contents.open && this.manifest) this.renderFileList();
        });
        /** @param {Event} event Native cancel request emitted by the dialog. */
        panel.addEventListener('cancel', (event) => {
            event.preventDefault();
            if (this.canCancel()) this.cancel();
            else if (!this.isRunning()) this.close();
        });
        /** @param {KeyboardEvent} event Key event for the non-native Escape fallback. */
        panel.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && typeof panel.showModal !== 'function') {
                event.preventDefault();
                if (this.canCancel()) this.cancel();
                else if (!this.isRunning()) this.close();
            }
        });
        /** @param {MouseEvent} event Click used to detect activation outside the panel surface. */
        panel.addEventListener('click', (event) => {
            if (event.target !== panel || this.isRunning()) return;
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
            if (!this.panel.hasAttribute('open')) this.panel.showModal();
        } else {
            this.panel.setAttribute('open', '');
            this.fallbackModalOpen = true;
            const token = ++this.fallbackModalToken;
            /** @param {{openPublicModal:function(HTMLElement,HTMLElement|null):void}} lifecycle Reusable public modal lifecycle exports. */
            import('./public-modal-lifecycle.js?v=20261030-smart-paint-v5').then((lifecycle) => {
                if (token === this.fallbackModalToken && this.fallbackModalOpen && this.panel.hasAttribute('open')) {
                    lifecycle.openPublicModal(this.panel, this.opener || null);
                }
            }).catch(() => {});
        }
        if (this.phase === 'preparing') this.cancelButton.focus();
    }

    /**
     * Close an idle dialog, clear its current authorization, and restore focus.
     * @returns {void} Does nothing while a download is running.
     */
    close() {
        if (this.isRunning()) return;
        if (typeof this.panel.close === 'function' && this.panel.hasAttribute('open')) {
            this.panel.close();
        } else {
            this.panel.removeAttribute('open');
        }
        this.panel.hidden = true;
        const restoreAfterFallbackRelease = this.fallbackModalOpen;
        if (restoreAfterFallbackRelease) {
            this.fallbackModalOpen = false;
            const token = ++this.fallbackModalToken;
            /** @param {{closePublicModal:function(HTMLElement,boolean):void}} lifecycle Reusable public modal lifecycle exports. */
            import('./public-modal-lifecycle.js?v=20261030-smart-paint-v5').then((lifecycle) => {
                if (token !== this.fallbackModalToken) return;
                lifecycle.closePublicModal(this.panel, false);
                if (returnFocus?.isConnected && typeof returnFocus.focus === 'function') returnFocus.focus();
            }).catch(() => {
                if (returnFocus?.isConnected && typeof returnFocus.focus === 'function') returnFocus.focus();
            });
        }
        document.body.classList.remove('gallery-download-modal-open');
        this.manifest = null;
        this.startUrl = '';
        this.capability = '';
        this.capabilityExpiresAt = 0;
        this.operationId += 1;
        this.clearMetadata();
        this.setPhase('idle');
        const returnFocus = this.returnFocus;
        this.returnFocus = null;
        this.opener = null;
        this.requestedTitle = '';
        if (!restoreAfterFallbackRelease && returnFocus && returnFocus.isConnected && typeof returnFocus.focus === 'function') {
            returnFocus.focus();
        }
    }

    /**
     * Return whether the current lifecycle phase represents active work.
     * @returns {boolean} True while preparing, choosing output, transferring, or finalizing.
     */
    isRunning() {
        return ['preparing', 'choosing', 'transferring', 'finalizing', 'handing-off'].includes(this.phase);
    }

    /**
     * Report whether aborting is safe in the current phase.
     * @returns {boolean} True for manifest preparation and active source transfer.
     */
    canCancel() {
        return ['preparing', 'transferring'].includes(this.phase);
    }

    /**
     * Set the sole lifecycle phase and derive action availability from it.
     * @param {string} phase Current operation phase from the controller lifecycle.
     * @param {boolean} [handedToBrowser=false] Whether completion was a browser handoff.
     * @returns {void} Updates phase-dependent presentation, visibility, and cancel safety.
     */
    setPhase(phase, handedToBrowser = false) {
        const previousPhase = this.phase;
        this.phase = phase;
        const active = this.isRunning();
        this.cancelButton.hidden = !['preparing', 'ready', 'transferring'].includes(phase);
        this.cancelButton.disabled = false;
        this.startButton.hidden = phase !== 'ready';
        this.retryButton.hidden = !['cancelled', 'failed'].includes(phase) || this.startUrl === '';
        this.closeButton.hidden = !['empty', 'unsupported', 'complete', 'cancelled', 'failed'].includes(phase);
        this.startButton.disabled = active;
        const showManifestSummary = this.manifest !== null
            && ['ready', 'empty', 'unsupported'].includes(phase);
        this.summary.hidden = !showManifestSummary;
        this.contents.hidden = !showManifestSummary || this.manifest.total_files === 0;
        this.filename.hidden = this.manifest === null || phase === 'complete';
        this.filenameCaption.hidden = this.manifest === null || phase === 'complete';
        const presentation = {
            preparing: ['working', ['failed', 'cancelled'].includes(previousPhase) ? 'retrying' : 'preparing'],
            choosing: ['decision', null],
            transferring: ['working', 'transferring'],
            finalizing: ['working', 'confirming'],
            'handing-off': ['saving', 'confirming'],
            ready: ['decision', null],
            empty: ['info', null],
            unsupported: ['warning', null],
            cancelled: ['info', null],
            failed: ['error', null],
            complete: [handedToBrowser ? 'uncertain' : 'saved', null],
        };
        const [feedbackState, progressState] = presentation[phase] ?? ['info', null];
        this.status.dataset.uiState = feedbackState;
        this.progressWrap.hidden = progressState === null;
        if (progressState !== null) this.progressWrap.dataset.uiState = progressState;
        else delete this.progressWrap.dataset.uiState;

        if (phase === 'transferring') {
            this.updateTransferProgress(0, 0, true);
        } else {
            this.progress.removeAttribute('value');
            this.progress.removeAttribute('max');
            this.progressText.textContent = '';
            this.current.textContent = '';
        }
        this.status.classList.toggle('visually-hidden', phase === 'ready');
        if (phase === 'choosing' || phase === 'finalizing') this.status.focus();
        if (phase === 'transferring' && ['ready', 'choosing'].includes(previousPhase)) {
            this.cancelButton.focus();
        }
    }

    /**
     * Clear manifest-derived information and any lazily rendered path rows.
     * @returns {void} Removes metadata from a previous preparation or attempt.
     */
    clearMetadata() {
        this.summary.hidden = true;
        this.filename.hidden = true;
        this.filenameCaption.hidden = true;
        this.filename.textContent = '';
        this.fileCount.textContent = '';
        this.sourceSize.textContent = '';
        this.fileList.replaceChildren();
        this.filesMore.hidden = true;
        this.contents.hidden = true;
        this.contents.open = false;
        this.warning.hidden = true;
    }

    /**
     * Show facts derived from a validated manifest.
     * @param {{filename?:unknown,total_files:number,total_bytes:number,files:Array<{name:string,url:string,size:number,width?:number,height?:number}>}} manifest Validated endpoint metadata and archive entries; dimensions are optional and used only when both values are positive safe integers.
     * @returns {void} Updates the safe archive name, file count, and source size fields.
     */
    renderMetadata(manifest) {
        const filename = this.safeArchiveFilename(manifest.filename);
        this.filename.textContent = filename;
        this.filename.hidden = false;
        this.filenameCaption.hidden = false;
        this.fileCount.textContent = formatCount(manifest.total_files);
        this.sourceSize.textContent = formatBytes(manifest.total_bytes);
        this.contents.hidden = manifest.files.length === 0;
        this.fileList.replaceChildren();
        const remaining = Math.max(0, manifest.files.length - MAX_VISIBLE_ARCHIVE_PATHS);
        this.filesMore.hidden = remaining === 0;
        this.filesMore.textContent = tr('download.progress.more_files', '{count} more files', {count: formatCount(remaining)});
    }

    /**
     * Render bounded archive file details after disclosure expansion.
     * @returns {void} Creates at most MAX_VISIBLE_ARCHIVE_PATHS safe name, size, and optional dimension rows.
     */
    renderFileList() {
        this.fileList.replaceChildren();
        for (const entry of this.manifest.files.slice(0, MAX_VISIBLE_ARCHIVE_PATHS)) {
            const item = document.createElement('li');
            const name = document.createElement('span');
            name.className = 'gallery-download-file-name';
            name.textContent = entry.name;
            const meta = document.createElement('span');
            meta.className = 'gallery-download-file-meta';
            const dimensions = Number.isSafeInteger(entry.width)
                && entry.width > 0
                && Number.isSafeInteger(entry.height)
                && entry.height > 0
                ? `${formatCount(entry.width)} × ${formatCount(entry.height)} px`
                : '';
            meta.textContent = dimensions === ''
                ? formatBytes(entry.size)
                : `${formatBytes(entry.size)} · ${dimensions}`;
            item.append(name, meta);
            this.fileList.appendChild(item);
        }
    }

    /**
     * Constrain a manifest archive filename to a safe display/output name.
     * @param {unknown} name Candidate archive filename from validated metadata.
     * @returns {string} A basename ending in ZIP, or a generic safe fallback.
     */
    safeArchiveFilename(name) {
        if (typeof name !== 'string' || /[\\/\p{Cc}\p{Cf}]/u.test(name)) return 'gallery.zip';
        const basename = name.trim();
        return basename && basename.toLowerCase().endsWith('.zip') ? basename : 'gallery.zip';
    }

    /**
     * Keep a user-selected output basename for truthful completion feedback.
     * @param {unknown} name Browser file handle name selected by the user.
     * @param {string} fallback Safe suggested archive name from the validated manifest.
     * @returns {string} Safe chosen basename, preserving the user's extension when valid.
     */
    safeChosenFilename(name, fallback) {
        if (typeof name !== 'string' || /[\\/\p{Cc}\p{Cf}]/u.test(name)) return fallback;
        const basename = name.trim();
        return basename || fallback;
    }

    /**
     * Update accessible transfer progress at a bounded cadence.
     * @param {number} downloaded Source bytes received across completed/current files.
     * @param {number} completedFiles Number of fully processed source entries.
     * @param {boolean} [force=false] Render immediately at file boundaries.
     * @returns {void} Updates progress without treating archive finalization as complete.
     */
    updateTransferProgress(downloaded, completedFiles, force = false) {
        const now = performance.now();
        if (!force && now - this.lastProgressRenderAt < PROGRESS_RENDER_INTERVAL_MILLISECONDS) return;
        this.lastProgressRenderAt = now;
        const totalBytes = this.manifest.total_bytes;
        const progressMax = totalBytes > 0 ? totalBytes : this.manifest.total_files;
        const progressValue = totalBytes > 0 ? Math.min(downloaded, totalBytes) : completedFiles;
        const percent = Math.floor(progressValue / progressMax * 100);
        this.progress.max = progressMax;
        this.progress.value = progressValue;
        this.progressText.textContent = tr('download.progress.transfer', '{percent}% · {done} / {total} files · {bytes} / {size}', {
            percent,
            done: formatCount(completedFiles),
            total: formatCount(this.manifest.total_files),
            bytes: formatBytes(Math.min(downloaded, totalBytes)),
            size: formatBytes(totalBytes),
        });
    }

    /**
     * Obtain and validate a fresh capability and manifest for a start URL.
     * @param {string} startUrl Same-origin Stage 3 POST endpoint.
     * @param {boolean} [rememberFocus=true] Whether to remember the active element for later dialog close.
     * @returns {Promise<void>} Resolves when the manifest is ready or the UI has handled cancellation/empty/refused output.
     */
    async prepare(startUrl, rememberFocus = true) {
        const allowedPhase = rememberFocus
            ? this.phase === 'idle' && !this.panel.hasAttribute('open')
            : ['ready', 'failed', 'cancelled'].includes(this.phase);
        if (!allowedPhase) return;
        const operationId = ++this.operationId;
        if (rememberFocus) {
            this.returnFocus = this.opener || document.activeElement;
        }
        this.abortController?.abort();
        const prepareController = new AbortController();
        this.abortController = prepareController;
        this.startUrl = startUrl;
        this.manifest = null;
        this.capability = '';
        this.capabilityExpiresAt = 0;
        this.clearMetadata();
        this.setPhase('preparing');
        this.title.textContent = this.requestedTitle || tr('gallery.download', 'Download gallery');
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
            if (operationId !== this.operationId) return;
            if (prepareController.signal.aborted) {
                this.showCancelled();
                return;
            }
            let startPayload = null;
            try {
                startPayload = await startResponse.json();
            } catch (_) {
                throw new Error(tr('download.progress.failed', 'Download failed'));
            }
            if (operationId !== this.operationId) return;
            if (prepareController.signal.aborted) {
                this.showCancelled();
                return;
            }
            if (!startResponse.ok || startPayload?.ok !== true) {
                throw new Error('Download request failed');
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
            if (operationId !== this.operationId) return;
            if (prepareController.signal.aborted) {
                this.showCancelled();
                return;
            }
            let payload = null;
            try {
                payload = await response.json();
            } catch (_) {
                throw new Error(tr('download.progress.invalid_manifest', 'The server returned an invalid download manifest.'));
            }
            if (operationId !== this.operationId) return;
            if (prepareController.signal.aborted) {
                this.showCancelled();
                return;
            }
            if (response.status === 403) {
                throw new DownloadCapabilityRejectedError();
            }
            if (!response.ok || payload?.ok !== true) {
                throw new Error('Manifest request failed');
            }
            if (!validGalleryDownloadManifest(payload)) {
                throw new Error(tr('download.progress.invalid_manifest', 'The server returned an invalid download manifest.'));
            }
            this.manifest = payload;
            this.renderMetadata(payload);
            if (payload.total_files === 0) {
                this.status.textContent = tr('download.progress.empty', 'This gallery has no downloadable files.');
                this.setPhase('empty');
                this.closeButton.focus();
                return;
            }

            const memoryPolicy = galleryDownloadMemoryPolicy(payload);
            if (!memoryPolicy.allowed) {
                this.warning.hidden = false;
                this.warning.textContent = tr('download.progress.memory_too_large', 'Your browser cannot efficiently create an archive this large. Use a Chromium-based browser with direct file saving support.');
                this.status.textContent = tr('download.progress.unsupported', 'This browser cannot create this archive.');
                this.setPhase('unsupported');
                this.closeButton.focus();
                return;
            }
            if (memoryPolicy.warning) {
                this.warning.hidden = false;
                this.warning.textContent = tr('download.progress.memory_warning', 'This browser cannot stream the ZIP directly to disk, so it must temporarily keep the archive in memory.');
            }
            this.status.textContent = tr('download.progress.ready', 'Ready to create the ZIP archive.');
            this.setPhase('ready');
            this.startButton.focus();
        } catch (error) {
            if (operationId !== this.operationId) return;
            if (error?.name === 'AbortError' || prepareController.signal.aborted) {
                this.showCancelled();
                return;
            }
            this.fail(error, operationId);
        } finally {
            if (operationId === this.operationId && this.abortController === prepareController) {
                this.abortController = null;
            }
        }
    }

    /**
     * Choose direct file output or the in-memory Blob fallback.
     * @param {number} operationId Lifecycle identity that invalidates stale picker results.
     * @returns {Promise<{sink:{write:function(Uint8Array):Promise<void>},complete:function():Promise<void>,abort:function():Promise<void>,memory:boolean,name:string}>} Sink, completion/cleanup callbacks, output mode, and safe result name.
     * @throws {Error} Rejects if the user agent cannot create the selected output handle or writable stream.
     */
    async createOutput(operationId) {
        if (supportsDirectFileStreaming()) {
            const suggestedName = this.safeArchiveFilename(this.manifest.filename);
            this.status.textContent = tr('download.progress.choosing', 'Choose where to save the ZIP archive.');
            this.setPhase('choosing');
            const handle = await window.showSaveFilePicker({
                suggestedName,
                types: [{description: 'ZIP archive', accept: {'application/zip': ['.zip']}}],
            });
            if (operationId !== this.operationId) throw new DOMException('Aborted', 'AbortError');
            this.status.textContent = tr('download.progress.preparing', 'Preparing download...');
            const writable = await handle.createWritable({keepExistingData: false});
            if (operationId !== this.operationId) {
                try { await writable.abort(); } catch (_) {}
                throw new DOMException('Aborted', 'AbortError');
            }
            this.status.textContent = tr('download.progress.downloading', 'Downloading files');
            this.setPhase('transferring');
            return {
                sink: {write: (bytes) => writable.write(bytes)},
                complete: () => writable.close(),
                name: this.safeChosenFilename(handle.name, suggestedName),
                abort: async () => {
                    if (typeof writable.abort === 'function') await writable.abort();
                },
                memory: false,
            };
        }

        const sink = new MemorySink();
        this.status.textContent = tr('download.progress.downloading', 'Downloading files');
        this.setPhase('transferring');
        return {
            sink,
            complete: async () => {
                const blob = sink.toBlob();
                const url = URL.createObjectURL(blob);
                try {
                    const anchor = document.createElement('a');
                    anchor.href = url;
                    anchor.download = this.safeArchiveFilename(this.manifest.filename);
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
            name: this.safeArchiveFilename(this.manifest.filename),
        };
    }

    /**
     * Renew near-expiry authority or stream all manifest files into a ZIP output.
     * @returns {Promise<void>} Resolves after UI completion/cancellation; returns immediately if already running or no manifest exists.
     * @throws {Error} Rejects on fetch, stream, ZIP, or output failure after aborting partial output.
     */
    async start() {
        if (this.phase !== 'ready' || !this.manifest) return;
        const nowSeconds = Math.floor(Date.now() / 1000);
        if (this.capability === '' || this.capabilityExpiresAt <= nowSeconds + CAPABILITY_RENEWAL_SAFETY_SECONDS) {
            await this.prepare(this.startUrl, false);
            return;
        }
        const operationId = ++this.operationId;
        this.abortController = new AbortController();

        let output = null;
        let downloaded = 0;
        let completedFiles = 0;
        try {
            output = await this.createOutput(operationId);
            if (operationId !== this.operationId) throw new DOMException('Aborted', 'AbortError');
            this.filename.textContent = output.name;
            const writer = new ZipStreamWriter(output.sink);
            for (const entry of this.manifest.files) {
                if (this.abortController.signal.aborted) throw new DOMException('Aborted', 'AbortError');
                this.current.textContent = tr('download.progress.current', 'Current: {name}', {name: entry.name});
                const response = await fetchGalleryDownloadEntry(entry, this.abortController.signal, globalThis.fetch, this.capability);
                /** @param {number} chunkBytes Source bytes just accepted by the ZIP writer. */
                const onChunk = (chunkBytes) => {
                    downloaded += chunkBytes;
                    this.updateTransferProgress(downloaded, completedFiles);
                };
                await writer.addReadable(entry.name, entry.size, response.body, onChunk);
                completedFiles += 1;
                this.updateTransferProgress(downloaded, completedFiles, completedFiles === this.manifest.total_files);
            }
            if (this.abortController.signal.aborted) throw new DOMException('Aborted', 'AbortError');
            this.status.textContent = tr('download.progress.finalizing', 'Finalizing archive');
            this.setPhase('finalizing');
            await writer.finalize();
            if (this.abortController.signal.aborted) throw new DOMException('Aborted', 'AbortError');
            this.status.textContent = output.memory
                ? tr('download.progress.handing_off', 'Handing the ZIP to the browser.')
                : tr('download.progress.saving', 'Saving');
            this.setPhase('handing-off');
            await output.complete();
            this.status.textContent = tr(output.memory ? 'download.progress.handed_off' : 'download.progress.committed', output.memory ? '{name} handed to the browser · {count} files · {size} source data' : '{name} saved · {count} files · {size} source data', {
                name: output.name,
                count: formatCount(completedFiles),
                size: formatBytes(downloaded),
            });
            this.current.textContent = '';
            this.summary.hidden = true;
            this.contents.hidden = true;
            this.warning.hidden = true;
            this.setPhase('complete', output.memory);
            this.closeButton.focus();
        } catch (error) {
            if (output) {
                try { await output.abort(); } catch (_) {}
            }
            if (operationId !== this.operationId) return;
            if (error?.name === 'AbortError') {
                this.showCancelled();
            } else {
                this.fail(error, operationId);
            }
        } finally {
            if (operationId === this.operationId) {
                this.abortController = null;
            }
        }
    }

    /**
     * Present the cancelled state and expose Retry and Close actions.
     * @returns {void} Updates status, buttons, and focus.
     */
    showCancelled() {
        this.status.textContent = tr('download.progress.cancelled', 'Download cancelled.');
        this.current.textContent = '';
        this.setPhase('cancelled');
        this.retryButton.focus();
    }

    /**
     * Abort the active request or close the dialog when idle.
     * @returns {void} Signals cancellation through the current AbortController.
     */
    cancel() {
        if (!this.isRunning()) {
            this.close();
            return;
        }
        if (this.canCancel()) this.abortController?.abort();
    }

    /**
     * Present a safe failure message and expose retry/close controls.
     * @param {unknown} error Rejected value from preparation, transfer, ZIP, or output.
     * @param {number} [operationId=this.operationId] Lifecycle identity that prevents stale failures from repainting a newer dialog.
     * @returns {void} Updates the dialog and clears stale capability after authorization rejection.
     */
    fail(error, operationId = this.operationId) {
        if (operationId !== this.operationId) return;
        this.abortController?.abort();
        const message = error?.name === 'DownloadCapabilityRejectedError'
            ? tr('download.progress.authorization_expired', 'Download authorization expired. Retry to restart the download safely.')
            : tr('download.progress.failed', 'Download failed');
        this.status.textContent = message;
        this.current.textContent = '';
        if (error?.name === 'DownloadCapabilityRejectedError') {
            this.manifest = null;
            this.capability = '';
            this.capabilityExpiresAt = 0;
        }
        this.setPhase('failed');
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
    const panel = document.querySelector('[data-gallery-download-dialog]');
    if (!panel) return;
    if (!controller || controller.panel !== panel) controller = new GalleryDownloadController(panel);
    for (const control of controls) {
        if (control.dataset.galleryDownloadReady === '1') continue;
        control.dataset.galleryDownloadReady = '1';
        /**
         * Intercept one progressive activation while retaining the no-JavaScript POST fallback.
         * @param {SubmitEvent|MouseEvent} event Form submit or direct-control activation.
         * @returns {void} Opens the shared dialog for an idle controller.
         */
        const activate = (event) => {
            event.preventDefault();
            if (controller.phase !== 'idle' || controller.panel.hasAttribute('open')) return;
            controller.opener = control;
            controller.requestedTitle = control.dataset.galleryDownloadTitle || tr('gallery.download', 'Download gallery');
            controller.prepare(control.dataset.galleryDownloadStartUrl);
        };
        if (control.form) {
            control.form.addEventListener('submit', activate);
        } else {
            control.addEventListener('click', activate);
        }
    }
}
