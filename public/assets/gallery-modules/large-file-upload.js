/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: public/assets/gallery-modules/large-file-upload.js
 * Module Type: Browser Module
 * Purpose: Transfer exact large originals in bounded, replayable fragments.
 * Responsibilities: Hash sources incrementally, retain per-file identity and
 *   retry acknowledged offsets through the canonical large-file endpoint.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import {i18nForElement} from './admin-core.js?v=20261214-stage5b-qualification-r3';

/** Bound each file read used during whole-source hashing.
 * Type: number.
 * Units: bytes.
 * Scope: one large-original source digest operation.
 * Consumers: sha256Blob.
 * Rationale: fixed-size reads prevent full-file ArrayBuffer allocation.
 */
const hashSliceBytes = 1024 * 1024;

/** Parameters for one exact large-original transfer.
 * @typedef {Object} LargeOriginalOptions
 * @property {'pdf'|'image'|'music'} kind Canonical media transport kind.
 * @property {number} [galleryId] Authenticated destination gallery ID.
 * @property {number} [sourceIndex] Stable source order for image registration.
 * @property {number} [occurrenceIndex] Zero-based occurrence among same-kind selections.
 * @property {string} [uploadSessionId] Shared ordering session for related image uploads.
 * @property {boolean} [createThumbnails] Whether server derivatives are requested.
 * @property {boolean} [convertPages] Whether PDF page conversion was explicitly selected.
 * @property {string} [musicRevision] Existing music playlist revision.
 * @property {HTMLElement} [progress] Existing progress surface for cancellation.
 * @property {function({phase:string,uploadedBytes:number,totalBytes:number,occurrenceIndex:number}):void} [onProgress] Observe hashing, transfer and finalization progress.
 */

/** Retained exact transfer state with no file bytes or authentication.
 * @typedef {Object} LargeTransferRecord
 * @property {string} uploadId Stable 64-character server session ID.
 * @property {string|null} digest Whole-source SHA-256, null before hashing.
 * @property {number} nextOffset Last acknowledged byte offset.
 * @property {boolean} begun Whether status reconciliation is required.
 * @property {Record<string, unknown>|null} complete Canonical completion result, if acknowledged.
 * @property {boolean} finalizeSent Whether finalization may have reached the server.
 * @property {number} fragmentBytes Current bounded fragment size.
 * @property {string} sessionId Shared image ordering session.
 * @property {AbortController|null} controller Active fragment request cancellation owner.
 * @property {Promise<boolean>} [cancelling] In-flight server cancellation, if requested.
 * @property {boolean} [cancelled] Whether canonical cancellation was acknowledged.
 */

/** Hash a Blob incrementally without materializing its complete contents.
 * @param {Blob} blob Source bytes.
 * @returns {Promise<string>} Lowercase SHA-256 digest.
 */
export async function sha256Blob(blob) {
    const state = new Sha256State();
    for (let offset = 0; offset < blob.size; offset += hashSliceBytes) {
        state.update(new Uint8Array(await blob.slice(offset, offset + hashSliceBytes).arrayBuffer()));
    }
    return state.digest();
}

/** Retain a large-file transfer's exact identity across explicit form retries.
 * @type {WeakMap<import('./admin-operation-keys.js').AdminOperationIntent, Map<string, LargeTransferRecord>>}
 */
const attempts = new WeakMap();
/** @type {WeakMap<import('./admin-operation-keys.js').AdminOperationIntent, {form:HTMLFormElement,file:File,options:LargeOriginalOptions,owner:import('./admin-operation-keys.js').AdminOperationIntent,record:LargeTransferRecord,recordKey:string}>} Active transfer retained for cancellation. */
const activeTransfers = new WeakMap();
const sessionMetadataPrefix = 'php-gallery-large-upload-v1:';
/** Bound retained transfer identities in the current tab.
 * Type: number.
 * Units: records.
 * Scope: one browser tab's large-upload sessionStorage entries.
 * Consumers: rememberUpload.
 * Rationale: prevent repeated interrupted uploads from consuming unbounded storage.
 */
const maximumStoredTransfers = 64;
/** Limit resumable metadata retention to the private staging recovery window.
 * Type: number.
 * Units: milliseconds.
 * Scope: each transfer identity in one browser tab.
 * Consumers: rememberedUpload, rememberUpload and pruneStoredTransfers.
 * Rationale: keep keys available for the seven-day server receipt window.
 */
const sessionMetadataTtlMs = 7 * 24 * 60 * 60 * 1000;

/** Transfer one original file through begin, bounded fragments and finalize.
 * @param {HTMLFormElement} form Original form carrying endpoint configuration and CSRF.
 * @param {File} file Exact source file.
 * @param {LargeOriginalOptions} options Kind, destination, source ordering,
 *     conversion choices and progress surface.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} owner Parent operation intent retaining retries.
 * @returns {Promise<Record<string, unknown>>} Canonical completion result.
 */
export async function uploadLargeOriginal(form, file, options, owner) {
    let records = attempts.get(owner);
    if (!records) {
        records = new Map();
        attempts.set(owner, records);
    }
    const recordKey = `${options.kind}:${Number(options.occurrenceIndex || 0)}`;
    let record = records.get(recordKey);
    if (!record) {
        record = {uploadId: '', digest: null, nextOffset: 0, begun: false, complete: null,
            finalizeSent: false, fragmentBytes: 0, sessionId: '', controller: null};
        records.set(recordKey, record);
    }
    if (record.complete) return record.complete;
    const config = readConfig(form);
    options.onProgress?.({phase: 'preparing', uploadedBytes: 0, totalBytes: file.size,
        occurrenceIndex: Number(options.occurrenceIndex || 0)});
    if (!record.digest) record.digest = await sha256Blob(file);
    if (!record.uploadId) {
        const saved = rememberedUpload(options, file, record.digest);
        if (saved?.mismatch) {
            throw new Error(i18nForElement(form, 'browser_upload.original_reselect', 'Choose the original file again to resume the upload.'));
        }
        record.uploadId = saved?.uploadId || String(options.uploadId || freshUploadId(config));
        record.sessionId = saved?.sessionId || String(options.uploadSessionId || '');
        record.nextOffset = Number(saved?.nextOffset || 0);
        record.begun = Boolean(saved);
        record.finalizeSent = saved?.finalizeSent === true;
    }
    record.sessionId ||= String(options.uploadSessionId || '');
    rememberUpload(options, file, record);
    const common = new FormData();
    common.set('csrf_token', String(form.querySelector('[name="csrf_token"]')?.value || ''));
    common.set('gallery_id', String(options.galleryId || 0));
    common.set('kind', options.kind);
    common.set('upload_id', record.uploadId);
    common.set('name', file.name);
    common.set('size', String(file.size));
    common.set('sha256', record.digest);
    common.set('source_index', String(options.sourceIndex || 0));
    if (record.sessionId) common.set('upload_session_id', record.sessionId);
    if (options.createThumbnails) common.set('create_thumbnails', '1');
    if (options.convertPages) common.set('convert_pages', '1');
    if (options.musicRevision) common.set('music_revision', String(options.musicRevision));
    owner.unresolved = true;
    let begun;
    if (record.begun) {
        try {
            begun = await retryRequest(form, config, common, 'status');
        } catch (error) {
            if (error.code === 'upload_missing' && record.finalizeSent) throw error;
            if (!['upload_missing', 'upload_expired'].includes(error.code)) throw error;
            begun = await retryRequest(form, config, common, 'begin');
        }
    } else {
        begun = await retryRequest(form, config, common, 'begin');
    }
    record.begun = true;
    if (begun.state === 'cancelled') {
        discardDefinitiveLargeOriginal(file, options, owner);
        throw largeUploadCancelled(form);
    }
    if (!['receiving', 'finalizing', 'completed'].includes(String(begun.state || ''))) throw new Error('Large file session state was not acknowledged.');
    record.nextOffset = canonicalOffset(begun.next_offset, file.size);
    if (begun.state === 'completed') {
        record.complete = canonicalResult(begun);
        forgetUpload(options, file, record.digest);
        activeTransfers.delete(owner);
        options.progress?.querySelector('[data-large-upload-cancel]')?.remove();
        return record.complete;
    }
    activeTransfers.set(owner, {form, file, options, owner, record, recordKey});
    installCancelControl(options.progress, owner);
    let fragmentBytes = Math.max(1, Math.min(Number(record.fragmentBytes || config.fragment_bytes || 0), Number(config.original_request_bytes || 0)));
    if (!Number.isSafeInteger(fragmentBytes) || fragmentBytes < 1) throw new Error('Large file transport is unavailable.');
    let rejectedFragments = 0;
    while (record.nextOffset < file.size) {
        const offset = record.nextOffset;
        const fragment = file.slice(offset, Math.min(file.size, offset + fragmentBytes));
        const digest = await sha256Blob(fragment);
        if (record.cancelled || (record.cancelling && await record.cancelling.catch(() => false))) {
            throw largeUploadCancelled(form);
        }
        try {
            const body = new FormData();
            for (const [key, value] of common) body.set(key, value);
            body.set('offset', String(offset));
            body.set('fragment_sha256', digest);
            body.set('fragment', fragment, file.name);
            record.controller = new AbortController();
            let result;
            try { result = await retryRequest(form, config, body, 'fragment', record.controller.signal); }
            finally { record.controller = null; }
            record.nextOffset = canonicalOffset(result.next_offset, file.size);
            if (record.nextOffset <= offset) throw new Error('Large file fragment was not acknowledged.');
            rememberUpload(options, file, record);
            options.onProgress?.({phase: 'uploading', uploadedBytes: record.nextOffset, totalBytes: file.size,
                occurrenceIndex: Number(options.occurrenceIndex || 0)});
        } catch (error) {
            if (record.cancelled || (record.cancelling && await record.cancelling.catch(() => false))) {
                throw largeUploadCancelled(form);
            }
            if (error.status === 413 && rejectedFragments < 4 && fragmentBytes > 1) {
                    const status = await retryRequest(form, config, common, 'status');
                    if (status.state === 'completed') {
                        record.complete = canonicalResult(status);
                        forgetUpload(options, file, record.digest);
                        activeTransfers.delete(owner);
                        options.progress?.querySelector('[data-large-upload-cancel]')?.remove();
                        return record.complete;
                    }
                    const serverOffset = canonicalOffset(status.next_offset, file.size);
                    if (serverOffset > offset) {
                        record.nextOffset = serverOffset;
                        rememberUpload(options, file, record);
                        continue;
                    }
                rejectedFragments++;
                fragmentBytes = Math.max(1, Math.floor(fragmentBytes / 2));
                record.fragmentBytes = fragmentBytes;
                continue;
            }
            throw error;
        }
    }
    if (record.cancelled || (record.cancelling && await record.cancelling.catch(() => false))) {
        throw largeUploadCancelled(form);
    }
    record.finalizeSent = true;
    rememberUpload(options, file, record);
    options.onProgress?.({phase: 'finalizing', uploadedBytes: file.size, totalBytes: file.size,
        occurrenceIndex: Number(options.occurrenceIndex || 0)});
    const finalized = await retryRequest(form, config, common, 'finalize');
    record.complete = canonicalResult(finalized);
    forgetUpload(options, file, record.digest);
    activeTransfers.delete(owner);
    options.progress?.querySelector('[data-large-upload-cancel]')?.remove();
    return record.complete;
}

/**
 * Report a server-confirmed cancellation using the ordinary definitive failure path.
 * @param {HTMLElement} form Originating form with scoped translations.
 * @returns {Error & {definitive:true}} Confirmed terminal cancellation.
 */
function largeUploadCancelled(form) {
    return Object.assign(
        new Error(i18nForElement(form, 'browser_upload.original_cancelled', 'Upload cancelled.')),
        {definitive: true},
    );
}

/** Cancel the current transfer and clear metadata only after a canonical cancelled acknowledgment.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} owner Active parent operation.
 * @returns {Promise<boolean>} True when the server confirms safe cancellation.
 */
export async function cancelActiveLargeOriginal(owner) {
    const active = activeTransfers.get(owner);
    if (!active) return false;
    const {form, file, options, record} = active;
    record.controller?.abort();
    const body = new FormData();
    body.set('csrf_token', String(form.querySelector('[name="csrf_token"]')?.value || ''));
    body.set('gallery_id', String(options.galleryId || 0));
    body.set('kind', options.kind);
    body.set('upload_id', record.uploadId);
    body.set('name', file.name);
    body.set('size', String(file.size));
    body.set('sha256', record.digest || '');
    const response = await retryRequest(form, readConfig(form), body, 'cancel');
    if (response.state !== 'cancelled') return false;
    forgetUpload(options, file, record.digest);
    activeTransfers.delete(owner);
    record.cancelled = true;
    owner.cancelled = true;
    if (!owner.largeUploadGallerySeed) owner.unresolved = false;
    options.progress?.querySelector('[data-large-upload-cancel]')?.remove();
    return true;
}

/** Retire one server-definitive rejected transfer without touching uncertain work.
 * @param {File} file Exact rejected source occurrence.
 * @param {LargeOriginalOptions} options Media identity and destination.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} owner Parent intent.
 * @returns {void} Removes matching local state only after definitive server rejection.
 */
export function discardDefinitiveLargeOriginal(file, options, owner) {
    const record = attempts.get(owner)?.get(`${options.kind}:${Number(options.occurrenceIndex || 0)}`);
    if (!record) return;
    if (record.digest) forgetUpload(options, file, record.digest);
    attempts.get(owner).delete(`${options.kind}:${Number(options.occurrenceIndex || 0)}`);
    if (activeTransfers.get(owner)?.record === record) activeTransfers.delete(owner);
    options.progress?.querySelector('[data-large-upload-cancel]')?.remove();
}

/** Install the existing progress-context cancel action for the active original.
 * @param {HTMLElement|undefined} progress Existing upload progress surface.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} owner Parent intent owning the active form and transfer.
 * @returns {void} Adds one accessible contextual button.
 */
function installCancelControl(progress, owner) {
    if (!(progress instanceof HTMLElement) || progress.querySelector('[data-large-upload-cancel]')) return;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'ui-button ui-button--quiet';
    button.dataset.largeUploadCancel = '';
    button.textContent = i18nForElement(progress, 'browser_upload.cancel_original', 'Cancel upload');
    button.addEventListener('click', async () => {
        button.disabled = true;
        const active = activeTransfers.get(owner);
        if (!active) return;
        active.record.cancelling = cancelActiveLargeOriginal(owner);
        try {
            const cancelled = await active.record.cancelling;
            button.textContent = cancelled
                ? i18nForElement(progress, 'browser_upload.original_cancelled', 'Upload cancelled.')
                : i18nForElement(progress, 'browser_upload.original_cannot_cancel', 'The upload cannot be cancelled safely yet.');
        } catch {
            button.textContent = i18nForElement(progress, 'browser_upload.original_cannot_cancel', 'The upload cannot be cancelled safely yet.');
        } finally {
            delete active.record.cancelling;
            button.disabled = false;
        }
    });
    progress.append(button);
}

/** Read the server-provided browser upload policy from the rendered form.
 * @param {HTMLFormElement} form Configured upload form.
 * @returns {Record<string, unknown>} Policy fields.
 */
function readConfig(form) {
    const source = form.querySelector('[data-browser-upload-toggle]');
    try { return JSON.parse(source?.dataset.browserUploadConfig || form.dataset.browserUploadConfig || '{}'); } catch { return {}; }
}

/** Retry transient transport failures with bounded exponential delay.
 * @param {HTMLFormElement} form Upload form.
 * @param {Record<string, unknown>} config Browser policy.
 * @param {FormData} body Request body.
 * @param {string} action Action name.
 * @param {AbortSignal|undefined} signal Optional active request cancellation signal.
 * @returns {Promise<Record<string, unknown>>} Acknowledgment.
 */
async function retryRequest(form, config, body, action, signal = undefined) {
    for (let attempt = 0; ; attempt++) {
        try { return await request(form, config, body, action, signal); }
        catch (error) {
            if (error.name === 'AbortError' || error.status === 413 || (!error.retryable && error.code !== 'upload_busy')
                || error.status === 401 || attempt >= 3) throw error;
            await new Promise(resolve => setTimeout(resolve, 250 * (2 ** attempt)));
        }
    }
}

/** Validate an acknowledged offset within the exact original length.
 * @param {unknown} value Server acknowledged offset.
 * @param {number} size Original byte count.
 * @returns {number} Valid offset.
 */
function canonicalOffset(value, size) {
    const offset = Number(value);
    if (!Number.isSafeInteger(offset) || offset < 0 || offset > size) throw new Error('Large file server returned an invalid offset.');
    return offset;
}

/** Require a canonical server result after completion.
 * @param {Record<string, unknown>} response Completion response.
 * @returns {Record<string, unknown>} Canonical result envelope.
 */
function canonicalResult(response) {
    if (response?.state !== 'completed' || !response.result || typeof response.result !== 'object'
        || response.result.ok !== true || !response.result.mutation || typeof response.result.mutation !== 'object') {
        throw new Error('Large file completion was not confirmed.');
    }
    return response.result;
}

/** Restore a matching tab-local upload ID without restoring file bytes or credentials.
 * @param {LargeOriginalOptions} options Non-secret destination and occurrence identity.
 * @param {File} file Reselected source file.
 * @param {string} digest Full source digest recomputed from the selected file.
 * @returns {string|null} Matching upload ID or null.
 */
function rememberedUpload(options, file, digest) {
    const key = metadataKey(options, file);
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (!saved || saved.expires < Date.now()
            || saved.kind !== String(options.kind || '')
            || saved.galleryId !== Number(options.galleryId || 0)
            || saved.fileName !== String(file.name || '').slice(0, 255)
            || saved.fileSize !== file.size
            || saved.occurrenceIndex !== Number(options.occurrenceIndex || 0)
            || saved.sourceIndex !== Number(options.sourceIndex || 0)
            || !/^[a-f0-9]{64}$/.test(saved.uploadId || '')) return null;
        if (saved.digest !== digest) return {mismatch: true};
        return saved;
    } catch { return null; }
}

/** Save only bounded retry metadata in this tab's session storage.
 * @param {LargeOriginalOptions} options Non-secret destination and occurrence identity.
 * @param {File} file Original file metadata only.
 * @param {LargeTransferRecord} record Current upload identity and acknowledged offset.
 * @returns {void} Stores an allowlisted record when session storage is available.
 */
function rememberUpload(options, file, record) {
    try {
        pruneStoredTransfers();
        sessionStorage.setItem(metadataKey(options, file), JSON.stringify({
            uploadId: record.uploadId, digest: record.digest,
            sessionId: String(record.sessionId || ''), kind: String(options.kind || ''),
            galleryId: Number(options.galleryId || 0), fileName: String(file.name || '').slice(0, 255),
            fileSize: Number(file.size), occurrenceIndex: Number(options.occurrenceIndex || 0),
            sourceIndex: Number(options.sourceIndex || 0),
            nextOffset: Number(record.nextOffset || 0), finalizeSent: record.finalizeSent === true,
            expires: Date.now() + sessionMetadataTtlMs,
        }));
    } catch {}
}

/** Remove expired and oldest entries until the tab-local record cap is available.
 * @returns {void} Prunes only this module's allowlisted storage keys.
 */
function pruneStoredTransfers() {
    const records = [];
    for (let index = 0; index < sessionStorage.length; index++) {
        const key = sessionStorage.key(index);
        if (!key?.startsWith(sessionMetadataPrefix)) continue;
        try {
            const value = JSON.parse(sessionStorage.getItem(key) || 'null');
            if (!value || Number(value.expires || 0) <= Date.now()) sessionStorage.removeItem(key);
            else records.push({key, expires: Number(value.expires)});
        } catch { sessionStorage.removeItem(key); }
    }
    records.sort((left, right) => left.expires - right.expires);
    while (records.length >= maximumStoredTransfers) sessionStorage.removeItem(records.shift().key);
}

/** Remove one exact upload's tab-local resume metadata.
 * @param {LargeOriginalOptions} options Upload kind, destination and occurrence.
 * @param {File} file Original selected file.
 * @param {string} digest Validated source digest.
 * @returns {void} Removes the matching metadata entry.
 */
function forgetUpload(options, file, digest) {
    const key = metadataKey(options, file);
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (saved?.digest === digest) sessionStorage.removeItem(key);
    } catch {}
}

/** Build a tab-local key from bounded semantic identity fields.
 * @param {LargeOriginalOptions} options Upload kind, destination and occurrence.
 * @param {File} file Original file metadata.
 * @returns {string} Storage key containing a digest of its descriptor.
 */
function metadataKey(options, file) {
    const descriptor = [String(options.kind || ''), String(options.galleryId || 0),
        String(file.name || '').slice(0, 255), String(file.size),
        String(options.occurrenceIndex || 0), String(options.sourceIndex || 0)].join('\u001f');
    let hash = 2166136261;
    for (let index = 0; index < descriptor.length; index++) {
        hash ^= descriptor.charCodeAt(index);
        hash = Math.imul(hash, 16777619) >>> 0;
    }
    return sessionMetadataPrefix + hash.toString(16).padStart(8, '0');
}

/** Send one bounded action and preserve server retry semantics.
 * @param {HTMLFormElement} form Form carrying the configured endpoint.
 * @param {Record<string, unknown>} config Browser upload policy.
 * @param {FormData} body Fresh action body.
 * @param {string} action Contract action.
 * @param {AbortSignal|undefined} signal Optional active request cancellation signal.
 * @returns {Promise<Record<string, unknown>>} Server acknowledgment.
 */
async function request(form, config, body, action, signal = undefined) {
    body.set('large_file_action', action);
    const endpoint = String(config.endpoint || form.dataset.browserUploadEndpoint || '');
    if (!endpoint) throw new Error('Large file transport is unavailable.');
    const endpointUrl = new URL(endpoint, location.href);
    if (endpointUrl.origin !== location.origin) throw new Error('Large file transport is unavailable.');
    let response = await fetchSafely(endpointUrl.href, body, signal);
    let result;
    try { result = await response.json(); } catch { result = {}; }
    if (response.status === 401 || result.error_code === 'upload_csrf') {
        const token = await refreshDrawerCsrfToken(config);
        if (token) {
            body.set('csrf_token', token);
            response = await fetchSafely(endpointUrl.href, body, signal);
            try { result = await response.json(); } catch { result = {}; }
        }
    }
    if (!response.ok || result.ok !== true) {
        const errorMessage = response.status === 401 || result.error_code === 'upload_csrf'
            ? i18nForElement(form, 'browser_upload.original_sign_in', 'Sign in again, then retry the original file.')
            : String(result.error || 'Large file upload failed.');
        const error = new Error(errorMessage);
        error.retryable = result.retryable === true || response.status === 401 || response.status === 413;
        error.status = response.status;
        error.code = String(result.error_code || '');
        error.definitive = result.definitive === true;
        throw error;
    }
    return result;
}

/** Send a same-origin POST and classify transport loss for bounded retry.
 * @param {string} endpoint Checked same-origin URL.
 * @param {FormData} body Fresh action body.
 * @param {AbortSignal|undefined} signal Optional active request cancellation.
 * @returns {Promise<Response>} HTTP response.
 */
async function fetchSafely(endpoint, body, signal) {
    try { return await fetch(endpoint, {method: 'POST', body, credentials: 'same-origin', signal}); }
    catch (error) {
        error.retryable = true;
        throw error;
    }
}

/** Refresh CSRF only from the authenticated endpoint that rendered the current drawer.
 * @param {Record<string, unknown>} config Trusted settings from the current form.
 * @returns {Promise<string|null>} Fresh token or null when no safe drawer endpoint exists.
 */
async function refreshDrawerCsrfToken(config) {
    const source = String(config.original_session_url || '');
    if (!source) return null;
    const url = new URL(source, location.href);
    if (url.origin !== location.origin) return null;
    const response = await fetch(url.href, {credentials: 'same-origin', cache: 'no-store',
        headers: {'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest'}});
    if (!response.ok) return null;
    const html = await response.text();
    const documentFragment = new DOMParser().parseFromString(html, 'text/html');
    return documentFragment.querySelector('[data-gallery-upload-form] input[type="hidden"][name="csrf_token"]')?.value || null;
}

/** Generate a lowercase hexadecimal random identifier.
 * @param {number} byteCount Number of random bytes.
 * @returns {string} Hexadecimal identifier.
 */
function randomHex(byteCount) {
    return Array.from(crypto.getRandomValues(new Uint8Array(byteCount)), byte => byte.toString(16).padStart(2, '0')).join('');
}

/** Mint a bounded-age transfer ID using the server-rendered session epoch.
 * @param {Record<string, unknown>} config Trusted settings from the current form.
 * @returns {string} Eight epoch hex digits followed by 56 random lowercase hex digits.
 */
function freshUploadId(config) {
    const epoch = Number(config.original_session_epoch || 0);
    if (!Number.isSafeInteger(epoch) || epoch < 1 || epoch > 0xffffffff) throw new Error('Large file session is unavailable. Reload the upload form.');
    const prefix = Math.floor(epoch).toString(16).padStart(8, '0');
    return prefix + randomHex(28);
}

/** Create a server-epoch-bound upload identity for a media occurrence.
 * @param {HTMLFormElement} form Form carrying current server upload configuration.
 * @returns {string} Eight epoch hex digits followed by 56 random hex digits.
 */
export function createLargeUploadId(form) {
    const config = readConfig(form);
    return config.original_session_epoch ? freshUploadId(config) : randomHex(32);
}

/** Incremental SHA-256 state using fixed-size working storage.
 * @class
 */
class Sha256State {
    /** Initialize the standard SHA-256 state.
     * @returns {void} No return value.
     */
    constructor() {
        this.words = new Uint32Array([
            0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
            0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
        ]);
        this.buffer = new Uint8Array(64);
        this.bufferLength = 0;
        this.bytes = 0;
        this.schedule = new Uint32Array(64);
    }
    /** Add bytes to the running hash.
     * @param {Uint8Array} input Next bounded source slice.
     * @returns {void} No return value.
     */
    update(input) {
        this.bytes += input.length;
        for (const byte of input) {
            this.buffer[this.bufferLength++] = byte;
            if (this.bufferLength === this.buffer.length) {
                this.compress(this.buffer);
                this.bufferLength = 0;
            }
        }
    }
    /** Return the final digest.
     * @returns {string} Lowercase SHA-256 hex digest.
     */
    digest() {
        const bitLength = this.bytes * 8;
        // SHA-256 pads with one set bit followed by zeros and a 64-bit length.
        this.buffer[this.bufferLength++] = 0x80;
        if (this.bufferLength > 56) {
            this.buffer.fill(0, this.bufferLength);
            this.compress(this.buffer);
            this.bufferLength = 0;
        }
        this.buffer.fill(0, this.bufferLength, 56);
        const view = new DataView(this.buffer.buffer);
        view.setUint32(56, Math.floor(bitLength / 0x100000000));
        view.setUint32(60, bitLength >>> 0);
        this.compress(this.buffer);
        return Array.from(this.words, word => word.toString(16).padStart(8, '0')).join('');
    }
    /** Compress one SHA-256 block.
     * @param {Uint8Array} block Exactly 64 bytes.
     * @returns {void} No return value.
     */
    compress(block) {
        const schedule = this.schedule;
        const view = new DataView(block.buffer, block.byteOffset, block.byteLength);
        for (let index = 0; index < 16; index++) {
            schedule[index] = view.getUint32(index * 4);
        }
        for (let index = 16; index < schedule.length; index++) {
            const previous = schedule[index - 15];
            const recent = schedule[index - 2];
            const first = rotr(previous, 7) ^ rotr(previous, 18) ^ (previous >>> 3);
            const second = rotr(recent, 17) ^ rotr(recent, 19) ^ (recent >>> 10);
            schedule[index] = (schedule[index - 16] + first + schedule[index - 7] + second) >>> 0;
        }
        // The standard names these eight working registers a through h.
        let [a, b, c, d, e, f, g, h] = this.words;
        for (let index = 0; index < schedule.length; index++) {
            const high = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
            const choice = (e & f) ^ (~e & g);
            const first = (h + high + choice + SHA256_K[index] + schedule[index]) >>> 0;
            const low = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
            const majority = (a & b) ^ (a & c) ^ (b & c);
            const second = (low + majority) >>> 0;
            h = g;
            g = f;
            f = e;
            e = (d + first) >>> 0;
            d = c;
            c = b;
            b = a;
            a = (first + second) >>> 0;
        }
        this.words[0] += a;
        this.words[1] += b;
        this.words[2] += c;
        this.words[3] += d;
        this.words[4] += e;
        this.words[5] += f;
        this.words[6] += g;
        this.words[7] += h;
    }
}

/** Rotate one SHA word right.
 * @param {number} value Word value.
 * @param {number} count Rotation amount.
 * @returns {number} Rotated unsigned word.
 */
function rotr(value, count) {
    return (value >>> count) | (value << (32 - count));
}

/** Standard SHA-256 round constants.
 * Type: Uint32Array.
 * Units: 32-bit words.
 * Scope: incremental source hashing.
 * Consumers: Sha256State.compress.
 * Rationale: fixed algorithm constants required by SHA-256.
 */
const SHA256_K = new Uint32Array([0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2]);
