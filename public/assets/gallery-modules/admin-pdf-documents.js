/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: public/assets/gallery-modules/admin-pdf-documents.js
 * Module Type: Browser Module
 * Purpose: Keep PDF attachment and page conversion actions in their originating panel.
 * Responsibilities: Own explicit actions, progress, cancellation and canonical completion.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {scanPdfPageCountCells} from './gallery-pdf-metadata.js?v=20261214-stage5b-qualification-r3';
import {createPdfPngUploadStream} from './admin-pdf-conversion.js?v=20261214-stage5b-qualification-r3';
import {uploadBrowserFileStream} from './admin-browser-upload.js?v=20261220-stage5-adoption-v1';
import {beginAdminOperation, finishAdminOperation, assertAdminOperationCurrent} from './admin-operation-keys.js?v=20261214-stage5b-qualification-r3';
import {completeAdminMutation} from './admin-mutation-completion.js?v=20261021-smart-photo-tag-refresh-v1-20261203-r1';
import {i18nForElement, appendUploadProgressLog, createThumbnailProgress, ADMIN_PROGRESS_PERCENT_MAX} from './admin-core.js?v=20261214-stage5b-qualification-r3';
import {uploadLargeOriginal, discardDefinitiveLargeOriginal, createLargeUploadId} from './large-file-upload.js?v=20260618-large-original-v5';

/** @type {WeakMap<HTMLFormElement, AbortController>} Active conversion cancellation owners. */
const conversions = new WeakMap();

/**
 * Bound one inline title save while preserving uncertainty after a lost reply.
 * Type: number. Units: milliseconds. Scope: one PDF title request.
 * Consumers: savePdfTitle. Rationale: 15000 matches isolated Admin autosaves.
 */
const PDF_TITLE_SAVE_TIMEOUT_MS = 15000;

/**
 * Restore the canonical link after a completed or cancelled title edit.
 * @param {HTMLFormElement} form Exact document's title form.
 * @returns {void} Hides its input and restores its pencil without a mutation.
 */
function closePdfTitleEditor(form) {
    form.dataset.pdfTitleEditing = '0';
    const input = form.querySelector('[data-pdf-title-input]');
    input.hidden = true;
    form.closest('[data-pdf-title]').querySelector('[data-pdf-title-link]').hidden = false;
    form.querySelector('[data-pdf-title-edit]').hidden = false;
}

/**
 * Persist one exact document title on Enter or leaving the input.
 * @param {HTMLFormElement} form Server-rendered form with CSRF and prior title.
 * @returns {Promise<void>} Applies only acknowledged canonical text; failures retain the draft.
 */
async function savePdfTitle(form) {
    if (form.dataset.pdfTitleEditing !== '1' || form.dataset.pdfTitleState) return;
    const input = form.querySelector('[data-pdf-title-input]');
    const prior = form.elements.namedItem('expected_title');
    const status = form.querySelector('[data-pdf-title-status]');
    input.value = input.value.trim();
    if (input.value === prior.value) { closePdfTitleEditor(form); return; }
    if (!input.reportValidity()) return;
    const body = new FormData(form);
    form.dataset.pdfTitleState = 'saving';
    input.disabled = true;
    status.textContent = i18nForElement(form, 'pdf.renaming', 'Renaming…');
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), PDF_TITLE_SAVE_TIMEOUT_MS);
    try {
        const result = await pdfRequest(form, body, controller.signal);
        if (typeof result.title !== 'string' || !result.title
            || result.document_id !== body.get('document_id')) throw new Error(
                i18nForElement(form, 'pdf.rename_unknown', 'The title save could not be confirmed. Reload the document list.'));
        const link = form.closest('[data-pdf-title]').querySelector('[data-pdf-title-link]');
        link.textContent = result.title;
        link.title = result.title;
        input.value = result.title;
        prior.value = result.title;
        const download = form.closest('tr')?.querySelector('a[download]');
        if (download) document.querySelectorAll('a[download]').forEach(anchor => {
            if (anchor.href === download.href) anchor.download = result.title;
        });
        closePdfTitleEditor(form);
        status.textContent = '';
        await completeAdminMutation(result, {refreshPanel: async () => true});
        delete form.dataset.pdfTitleState;
        input.disabled = false;
    } catch (error) {
        // The server may have committed. Keep intent and prevent another write
        // until a passive reload establishes its persisted title.
        form.dataset.pdfTitleState = 'unverified';
        status.textContent = (error instanceof Error ? error.message : String(error)) + ' ';
        const reload = document.createElement('a');
        reload.href = new URL(form.getAttribute('action'), window.location.href).href;
        reload.textContent = i18nForElement(form, 'common.reload', 'Reload');
        status.append(reload);
    } finally {
        clearTimeout(timer);
    }
}

/**
 * Retain each selected original and its acknowledged stages for an exact upload retry.
 * @typedef {Object} PdfUploadRecord
 * @property {File} file Original browser file, never a reconstructed copy.
 * @property {Record<string, unknown>|null} attachment Canonical attachment response after acknowledgment.
 * @property {HTMLFormElement|null} conversionForm Server-rendered conversion controls with fresh CSRF.
 * @property {Record<string, unknown>|null} result Canonical finalized conversion response.
 * @property {boolean} fragmented Whether this occurrence uses the resumable transport.
 */

/**
 * Observe page preparation and acknowledgment without owning the transport.
 * @callback PdfUploadObserver
 * @param {import('./admin-pdf-conversion.js').PdfConversionProgress} state Current page phase and counters.
 * @returns {void} Update the originating upload progress surface.
 */

/**
 * Configure original attachment and page conversion from the ordinary upload form.
 * @typedef {Object} GalleryPdfUploadOptions
 * @property {number} galleryId Existing physical source gallery.
 * @property {'child'|'append'} targetMode PNG destination used only for an opted-in conversion.
 * @property {number} dpi Dots per inch used only for an opted-in conversion.
 * @property {boolean} [convertPages=false] Whether the administrator explicitly opted into PNG conversion.
 * @property {import('./admin-operation-keys.js').AdminOperationIntent} operation Parent intent owning the exact file selection.
 * @property {Record<string, unknown>|null} [baseResult] Already acknowledged photo envelope, preserved during aggregation.
 * @property {PdfUploadObserver} [onProgress] Optional caller progress observer.
 */

/** @type {WeakMap<object, {records: PdfUploadRecord[], container: HTMLElement|null, convertPages: boolean}>} Document-local acknowledged stages, optional page-progress surface and frozen conversion choice. */
const pdfUploadAttempts = new WeakMap();

/**
 * Attach selected PDFs and convert pages only when the administrator opted in.
 *
 * Child forms live beside the parent form so their transport fields cannot alter
 * the parent's frozen upload identity. Every server envelope remains available.
 *
 * @param {HTMLFormElement} form Original upload form and current CSRF source.
 * @param {HTMLElement} progress Parent upload progress surface.
 * @param {File[]} files Original PDFs in selection order.
 * @param {GalleryPdfUploadOptions} options Source, destination, explicit conversion choice and parent retry ownership.
 * @returns {Promise<Record<string, unknown>>} Canonical aggregate with all acknowledged envelopes, image IDs and affected contexts.
 */
export async function uploadGalleryPdfFiles(form, progress, files, options) {
    const endpointValue = String(form.dataset.pdfAttachmentUrl || '');
    if (endpointValue === '') throw new Error(i18nForElement(form, 'pdf.upload.helper_unavailable', 'The PDF upload workflow is unavailable. No PDF was attached.'));
    const endpoint = new URL(endpointValue, window.location.href);
    if (endpoint.origin !== window.location.origin || !Number.isSafeInteger(options.galleryId) || options.galleryId < 1) {
        throw new Error(i18nForElement(form, 'pdf.upload.destination_required', 'Select the destination gallery before starting PDF page upload.'));
    }
    endpoint.searchParams.set('id', String(options.galleryId));
    let attempt = pdfUploadAttempts.get(options.operation);
    if (!attempt) {
        let container = null;
        if (options.convertPages === true) {
            container = document.createElement('section');
            container.className = 'gallery-pdf-upload-workflow';
            container.dataset.pdfUploadWorkflow = 'true';
            form.insertAdjacentElement('afterend', container);
        }
        attempt = {container, records: files.map(file => ({
            file, attachment: null, pdfUploadKey: createLargeUploadId(form),
            conversionForm: null, result: null, fragmented: false,
        })), convertPages: options.convertPages === true};
        pdfUploadAttempts.set(options.operation, attempt);
    }
    if (attempt.convertPages !== (options.convertPages === true)) {
        throw new Error(i18nForElement(form, 'pdf.upload.retry_choice', 'Keep the original PDF selection and conversion choice while retrying this upload.'));
    }
    if (attempt.records.length !== files.length || attempt.records.some((record, index) => record.file !== files[index])) {
        throw new Error(i18nForElement(form, 'pdf.unresolved', 'Keep the original PDF selection while retrying this upload.'));
    }
    const envelopes = options.baseResult ? [options.baseResult] : [];
    const language = form.closest('[data-admin-i18n-language]')?.dataset.adminI18nLanguage || document.documentElement.lang;
    const configInput = form.querySelector('[data-browser-upload-toggle]');
    let uploadConfig = {};
    try { uploadConfig = JSON.parse(configInput?.dataset.browserUploadConfig || '{}'); } catch {}
    const requestBudget = Number(uploadConfig.original_request_bytes || 0);
    for (const [sourceIndex, record] of attempt.records.entries()) {
        assertAdminOperationCurrent(options.operation);
        if (!record.attachment) {
            record.fragmented ||= requestBudget > 0 && record.file.size > requestBudget;
            const earlierReceipt = envelopes.length > 0;
            const originalOptions = {
                kind: 'pdf', galleryId: options.galleryId, occurrenceIndex: sourceIndex,
                uploadId: record.pdfUploadKey, progress, convertPages: attempt.convertPages,
                onProgress: options.onProgress,
            };
            try {
                if (!record.fragmented) {
                    const requestForm = document.createElement('form');
                    const directPdfEndpoint = new URL(endpoint.href);
                    directPdfEndpoint.searchParams.set('original_pdf_upload', '1');
                    requestForm.action = directPdfEndpoint.href;
                    const body = new FormData();
                    body.set('csrf_token', String(form.querySelector('[name="csrf_token"]')?.value || ''));
                    body.set('id', String(options.galleryId));
                    body.set('pdf_action', 'upload');
                    body.set('pdf_upload_key', record.pdfUploadKey);
                    body.set('pdf_file', record.file, record.file.name);
                    body.set('pdf_title', record.file.name);
                    body.set('pdf_ui_language', language);
                    options.operation.unresolved = true;
                    try {
                        record.attachment = await pdfRequest(requestForm, body);
                    } catch (error) {
                        if (error?.status !== 413 || error?.definitive !== true) throw error;
                        record.fragmented = true;
                        if (!earlierReceipt) options.operation.unresolved = false;
                    }
                }
                if (record.fragmented) {
                    record.attachment = await uploadLargeOriginal(form, record.file, originalOptions, options.operation);
                }
            } catch (error) {
                if (error?.definitive === true) {
                    if (record.fragmented) discardDefinitiveLargeOriginal(record.file, originalOptions, options.operation);
                    if (!earlierReceipt) options.operation.unresolved = false;
                }
                throw error;
            }
        }
        options.operation.confirmedOriginals?.set('pdf:' + sourceIndex, record.file);
        envelopes.push(record.attachment);
        if (attempt.convertPages && !record.result) {
            if (!record.conversionForm) {
                const template = document.createElement('template');
                template.innerHTML = String(record.attachment.panel_html || '');
                const conversionForm = Array.from(template.content.querySelectorAll('[data-pdf-convert-form]')).find(candidate => candidate.querySelector('[name="document_id"]')?.value === record.attachment.document_id);
                if (!conversionForm) throw new Error(i18nForElement(form, 'pdf.failed', 'PDF operation failed.'));
                conversionForm.querySelector('[name="target_mode"]').value = options.targetMode;
                conversionForm.querySelector('[name="dpi"]').value = String(options.dpi);
                conversionForm.querySelector('[name="pdf_ui_language"]').value = language;
                // The parent upload form already owns these choices. Keep only
                // page progress and Cancel visible in the child workflow.
                for (const control of conversionForm.querySelectorAll('select, [name="allow_new"], button[type="submit"], p')) {
                    (control.closest('label') || control).hidden = true;
                }
                const heading = document.createElement('h4');
                heading.textContent = record.file.name;
                attempt.container.append(heading, conversionForm);
                record.conversionForm = conversionForm;
            }
            record.conversionForm.dataset.pdfRunning = '1';
            const submitButtons = Array.from(record.conversionForm.querySelectorAll('button[type="submit"]'));
            submitButtons.forEach(button => { button.disabled = true; });
            try {
                record.result = await convertGalleryPdf(record.conversionForm, {
                    completeMutation: false,
                    onProgress: options.onProgress,
                });
            } finally {
                record.conversionForm.dataset.pdfRunning = '0';
                submitButtons.forEach(button => { button.disabled = false; });
            }
        }
        if (record.result) envelopes.push(record.result);
    }
    const last = envelopes[envelopes.length - 1];
    const contexts = new Map();
    const imageIds = new Set();
    for (const envelope of envelopes) {
        for (const context of Array.isArray(envelope.contexts) ? envelope.contexts : []) {
            const key = JSON.stringify([context.type, context.gallery_id, context.postcondition?.type, context.postcondition?.gallery_id]);
            contexts.set(key, context);
        }
        for (const id of Array.isArray(envelope.image_ids) ? envelope.image_ids : []) imageIds.add(Number(id));
    }
    const result = {...last, gallery_id: options.galleryId, contexts: Array.from(contexts.values()),
        image_ids: Array.from(imageIds), mutation_envelopes: envelopes, pdf_documents_uploaded: files.length,
        pdf_document_ids: attempt.records.map(record => record.attachment.document_id),
        panel: {...last.panel, keep_open: true}};
    result.uploaded = imageIds.size;
    result.scanned = envelopes.reduce((count, envelope) => count + Number(envelope.scanned || 0), 0);
    result.thumbnails = envelopes.reduce((count, envelope) => count + Number(envelope.thumbnails || 0), 0);
    result.thumbnail_failed = envelopes.reduce((count, envelope) => count + Number(envelope.thumbnail_failed || 0), 0);
    if (result.mutation?.entity === 'image') result.mutation = {...result.mutation, entity_ids: result.image_ids};
    return result;
}

/**
 * Bind dynamically injected document forms before generic panel submission handlers.
 * @returns {void} Install delegated document handlers, page-count scanning and PDF table controls once.
 */
export function setupGalleryPdfDocuments() {
    scanPdfPageCountCells(document);
    if (document.body.dataset.pdfDocumentsBound === '1') return;
    document.body.dataset.pdfDocumentsBound = '1';
    document.addEventListener('click', event => {
        const pencil = event.target instanceof Element ? event.target.closest('[data-pdf-title-edit]') : null;
        if (!pencil) return;
        const form = pencil.closest('[data-pdf-title-form]');
        if (!(form instanceof HTMLFormElement) || form.dataset.pdfTitleState) return;
        event.preventDefault();
        const input = form.querySelector('[data-pdf-title-input]');
        form.dataset.pdfTitleEditing = '1';
        form.closest('[data-pdf-title]').querySelector('[data-pdf-title-link]').hidden = true;
        pencil.hidden = true;
        input.hidden = false;
        input.focus();
        input.select();
    });
    document.addEventListener('keydown', event => {
        if (!(event.target instanceof HTMLInputElement) || !event.target.matches('[data-pdf-title-input]')) return;
        const form = event.target.closest('form');
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (form.dataset.pdfTitleState) return;
            event.target.value = form.elements.namedItem('expected_title').value;
            closePdfTitleEditor(form);
            form.querySelector('[data-pdf-title-edit]').focus();
        } else if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            event.stopImmediatePropagation();
            void savePdfTitle(form);
        }
    }, true);
    document.addEventListener('focusout', event => {
        if (event.target instanceof HTMLInputElement && event.target.matches('[data-pdf-title-input]')) {
            void savePdfTitle(event.target.closest('form'));
        }
    });
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (form instanceof HTMLFormElement && form.matches('[data-pdf-title-form]')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            await savePdfTitle(form);
            return;
        }
        if (!(form instanceof HTMLFormElement) || !form.matches('[data-pdf-attachment-form], [data-pdf-convert-form]')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (form.dataset.pdfRunning === '1') return;
        if (form.matches('[data-pdf-attachment-form][data-pdf-delete-confirm]')
            && !window.confirm(form.dataset.pdfDeleteConfirm || 'Delete this PDF document?')) return;
        form.dataset.pdfRunning = '1';
        const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
        buttons.forEach(button => { button.disabled = true; });
        try {
            if (form.matches('[data-pdf-attachment-form]')) await submitPdfAttachment(form, event.submitter);
            else await convertGalleryPdf(form);
        } catch (error) {
            const status = form.querySelector('[data-pdf-status]');
            if (status) {
                status.dataset.uiState = 'error';
                status.textContent = error instanceof Error ? error.message : String(error);
            }
        } finally {
            form.dataset.pdfRunning = '0';
            buttons.forEach(button => { button.disabled = false; });
        }
    }, true);
    document.addEventListener('click', event => {
        const toggle = event.target instanceof Element ? event.target.closest('[data-pdf-toggle]') : null;
        if (toggle instanceof HTMLButtonElement) {
            const controlledId = toggle.getAttribute('aria-controls') || '';
            const row = controlledId ? document.getElementById(controlledId) : null;
            if (row instanceof HTMLTableRowElement) {
                event.preventDefault();
                const willOpen = row.hidden;
                row.hidden = !willOpen;
                toggle.setAttribute('aria-expanded', String(willOpen));
                if (willOpen) row.querySelector('select')?.focus();
            }
            return;
        }
        const button = event.target instanceof Element ? event.target.closest('[data-pdf-cancel]') : null;
        if (!button) return;
        event.preventDefault();
        const form = button.closest('form');
        if (form) conversions.get(form)?.abort();
    });
    // Panel refreshes insert new table cells after setup has already run.
    const observer = new MutationObserver(records => {
        for (const record of records) {
            for (const node of record.addedNodes) {
                if (node instanceof Element || node instanceof DocumentFragment) scanPdfPageCountCells(node);
            }
        }
    });
    observer.observe(document.body, {childList: true, subtree: true});
}

/**
 * Send one fresh authenticated form request without retaining transport secrets.
 * @param {HTMLFormElement} form Original server-rendered form.
 * @param {FormData} body Current request controls and operation identity.
 * @param {AbortSignal|null} signal Optional request cancellation.
 * @returns {Promise<Record<string, unknown>>} Canonical response or an actionable refusal.
 */
async function pdfRequest(form, body, signal = null) {
    body.set('ajax', '1');
    const response = await fetch(form.action, {method: 'POST', body, signal, credentials: 'same-origin',
        headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
    let result;
    try { result = await response.json(); }
    catch {
        const error = new Error(i18nForElement(form, 'pdf.session_error', 'The PDF request was not acknowledged. Check your session and PHP upload limits, then retry.'));
        error.status = response.status;
        error.responseReceived = response.status > 0;
        error.definitive = response.status === 413;
        throw error;
    }
    if (!response.ok || result.ok !== true) {
        const error = new Error(String(result.message || result.error || i18nForElement(form, 'pdf.failed', 'PDF operation failed.')));
        error.responseReceived = true;
        error.status = response.status;
        error.definitive = response.status === 413 || result.definitive === true;
        error.pdfRestartAvailable = result.pdf_restart_available === true;
        throw error;
    }
    return result;
}

/**
 * Persist an attachment, refresh its document surface and optionally open the relevant conversion controls.
 * @param {HTMLFormElement} form Attachment upload/replacement/deletion form.
 * @param {HTMLElement|null} submitter Explicit clicked mutation button.
 * @returns {Promise<void>} Resolve after canonical mutation completion and optional conversion.
 */
async function submitPdfAttachment(form, submitter) {
    const container = form.closest('[data-gallery-pdf-documents]');
    const body = new FormData(form);
    if (submitter?.getAttribute('name')) body.set(submitter.getAttribute('name'), submitter.getAttribute('value') || '');
    if (form.hasAttribute('data-pdf-delete-confirm')) body.set('confirmed', '1');
    const mode = String(body.get('target_mode') || 'none');
    const dpi = String(body.get('dpi') || '150');
    const result = await pdfRequest(form, body);
    // The shared coordinator owns public refresh and stale-read retries; this owner replaces only its document card.
    let replacement = null;
    await completeAdminMutation(result, {refreshPanel: async (_panel, _envelope, guard) => {
        if (!guard.isCurrent() || !container?.isConnected || typeof result.panel_html !== 'string') return false;
        const template = document.createElement('template');
        template.innerHTML = result.panel_html;
        replacement = template.content.querySelector('[data-gallery-pdf-documents]');
        if (replacement) {
            container.replaceWith(replacement);
        } else if (result.panel_html === '') {
            const layout = container.closest('.gallery-description-documents');
            const applets = container.closest('[data-gallery-attachment-applets]');
            container.remove();
            if (applets && !applets.querySelector(
                '[data-gallery-pdf-documents], [data-gallery-music]'
            )) applets.remove();
            if (layout && !layout.querySelector(
                '[data-gallery-pdf-documents], [data-gallery-music]'
            )) layout.replaceWith(...layout.childNodes);
            return true;
        }
        return Boolean(replacement);
    }});
    if (replacement?.isConnected) {
        if (mode !== 'none' && typeof result.document_id === 'string') {
            const next = Array.from(replacement.querySelectorAll('[data-pdf-convert-form]')).find(candidate => candidate.querySelector('[name="document_id"]')?.value === result.document_id);
            if (next) {
                const controlsRow = next.closest('[data-pdf-controls]');
                if (controlsRow instanceof HTMLTableRowElement) {
                    controlsRow.hidden = false;
                    const toggle = replacement.querySelector(`[aria-controls="${CSS.escape(controlsRow.id)}"]`);
                    toggle?.setAttribute('aria-expanded', 'true');
                } else {
                    const details = next.closest('details');
                    if (details) details.open = true;
                }
                next.querySelector('[name="target_mode"]').value = mode;
                next.querySelector('[name="dpi"]').value = dpi;
                next.requestSubmit();
            }
        }
    }
}

/**
 * Render incrementally into the selected existing gallery or a private child.
 * @param {HTMLFormElement} form Original conversion form with fresh CSRF and protected PDF URL.
 * @param {{completeMutation?:boolean,onProgress?:PdfUploadObserver}} options Optional parent workflow completion and progress ownership.
 * @returns {Promise<Record<string, unknown>>} Canonical result after all pages and finalization are acknowledged.
 */
async function convertGalleryPdf(form, options = {}) {
    const abort = new AbortController();
    conversions.set(form, abort);
    const cancel = form.querySelector('[data-pdf-cancel]');
    const status = form.querySelector('[data-pdf-status]');
    const progress = form.querySelector('[data-upload-progress]');
    let resourceWarning = form.querySelector('[data-pdf-resource-warning]');
    if (!resourceWarning) {
        resourceWarning = document.createElement('p');
        resourceWarning.dataset.pdfResourceWarning = 'true';
        resourceWarning.className = 'gallery-pdf-resource-warning ui-feedback ui-feedback--notice';
        resourceWarning.dataset.uiState = 'warning';
        resourceWarning.setAttribute('role', 'status');
        progress.insertAdjacentElement('beforebegin', resourceWarning);
    }
    resourceWarning.hidden = true;
    if (cancel) cancel.hidden = false;
    progress.hidden = false;
    if (!progress.querySelector('[data-thumbnail-progress-fill]')) {
        progress.replaceChildren(...createThumbnailProgress().childNodes);
    }
    let stream = null;
    let operation = null;
    let lifecycle = null;
    let uploadResult = null;
    let completed = false;
    const showProgress = state => {
        if (typeof options.onProgress === 'function') options.onProgress(state);
        if (state.phase === 'warning') {
            const message = i18nForElement(form, 'pdf.conversion.large_page_warning', 'Page {page}: {width} × {height} pixels, about {memory} MiB for the canvas. Rendering may exhaust browser memory.',
                {page: state.page, width: state.width, height: state.height, memory: state.memoryMiB});
            resourceWarning.textContent = message;
            resourceWarning.hidden = false;
            status.dataset.uiState = 'warning';
            status.textContent = message;
            appendUploadProgressLog(progress, message);
            return;
        }
        const phase = i18nForElement(form, `pdf.phase.${state.phase}`, state.phase);
        status.dataset.uiState = 'working';
        status.textContent = `${phase} · ${state.page} / ${state.pages}`;
        if (Number.isFinite(state.batch)) {
            status.textContent += ' · ' + i18nForElement(form, 'pdf.upload_status', 'Batch {batch} · {uploaded}/{bytes} bytes',
                {batch: state.batch, uploaded: state.uploadedBytes || 0, bytes: state.bytes || 0});
        }
    };
    try {
        operation = beginAdminOperation(form, 'prepared-pdf');
        const sourceIntent = {
            documentId: String(form.querySelector('[name="document_id"]').value),
            dpi: Number(form.querySelector('[name="dpi"]').value),
            targetMode: String(form.querySelector('[name="target_mode"]').value),
        };
        if (operation.pdfSource && (operation.pdfSource.documentId !== sourceIntent.documentId
            || operation.pdfSource.dpi !== sourceIntent.dpi || operation.pdfSource.targetMode !== sourceIntent.targetMode)) {
            throw new Error(i18nForElement(form, 'pdf.unresolved', 'An earlier PDF conversion is unresolved. Restore its original document, DPI and destination and retry before starting different work.'));
        }
        operation.pdfSource = Object.freeze(sourceIntent);
        status.textContent = i18nForElement(form, 'pdf.phase.loading', 'Loading PDF');
        stream = await createPdfPngUploadStream(form.dataset.pdfUrl, {dpi: Number(form.querySelector('[name="dpi"]').value), signal: abort.signal, onProgress: showProgress});
        const begin = new FormData(form);
        begin.set('document_id', sourceIntent.documentId);
        begin.set('dpi', String(sourceIntent.dpi));
        begin.set('target_mode', sourceIntent.targetMode);
        begin.set('pdf_action', 'begin');
        begin.set('page_count', String(stream.pageCount));
        operation.unresolved = true;
        try {
            lifecycle = await pdfRequest(form, begin, abort.signal);
        } catch (error) {
            if (error?.pdfRestartAvailable !== true || begin.get('allow_new') === '1'
                || !window.confirm(i18nForElement(form, 'pdf.restart_confirm', 'The previous destination is missing or changed. Create a new private result and preserve all previous files and galleries?'))) throw error;
            begin.set('allow_new', '1');
            const confirmation = form.querySelector('[name="allow_new"]');
            if (confirmation) confirmation.checked = true;
            lifecycle = await pdfRequest(form, begin, abort.signal);
        }
        if (lifecycle.created === true && operation.prepared && String(operation.prepared.uploadSessionId) !== String(lifecycle.session_id)) {
            if (Number(lifecycle.start_page) !== 1 || Number(lifecycle.next_batch_index) !== 0
                || (operation.prepared.acknowledgedBatches?.size > 0 && begin.get('allow_new') !== '1')) {
                throw new Error(i18nForElement(form, 'pdf.unresolved', 'An earlier PDF conversion is unresolved. Preserve its acknowledged pages and review the result.'));
            }
            await operation.prepared.batcher.abort();
            operation.prepared = null;
        }
        if (lifecycle.status !== 'complete') {
            const startPage = operation.prepared ? Number(operation.prepared.nextSourceIndex || 0) + 1 : Number(lifecycle.start_page || 1);
            stream.configure({baseName: String(lifecycle.prefix), startPage, pageDigits: Number(lifecycle.page_digits)});
            if (startPage <= stream.pageCount || operation.prepared) {
                uploadResult = await uploadBrowserFileStream(form, progress, operation, stream, {signal: abort.signal,
                    galleryId: Number(lifecycle.gallery_id), uploadSessionId: String(lifecycle.session_id),
                    conversionToken: String(lifecycle.session_token), sourceGalleryId: Number(form.querySelector('[name="id"]').value),
                    startPage, startBatchIndex: Number(lifecycle.next_batch_index || 0), onProgress: showProgress});
            }
        }
        status.dataset.uiState = 'working';
        status.textContent = i18nForElement(form, 'pdf.phase.finalizing', 'Finalizing / indexing');
        const finish = new FormData(form);
        finish.set('pdf_action', 'finalize');
        finish.set('pdf_conversion_token', String(lifecycle.session_token));
        finish.set('target_gallery_id', String(lifecycle.gallery_id));
        const result = await pdfRequest(form, finish, abort.signal);
        result.uploaded = Number(uploadResult?.uploaded || result.image_ids?.length || 0);
        result.scanned = Number(uploadResult?.scanned || result.image_ids?.length || 0);
        result.thumbnails = Number(uploadResult?.thumbnails || 0);
        result.thumbnail_failed = Number(uploadResult?.thumbnail_failed || 0);
        if (options.completeMutation !== false) await completeAdminMutation(result, {refreshPanel: async () => form.isConnected});
        completed = true;
        const meter = progress.querySelector('[data-thumbnail-progress-fill]');
        meter.max = ADMIN_PROGRESS_PERCENT_MAX;
        meter.value = ADMIN_PROGRESS_PERCENT_MAX;
        meter.hidden = false;
        meter.parentElement?.setAttribute('data-ui-state', 'complete');
        status.dataset.uiState = 'success';
        status.textContent = i18nForElement(form, 'pdf.phase.completed', 'Completed');
        if (typeof result.target_url === 'string' && result.target_url) {
            const link = document.createElement('a');
            link.href = result.target_url;
            link.textContent = i18nForElement(form, 'pdf.open_result', 'Open gallery');
            status.append(' · ', link);
        }
        return result;
    } catch (error) {
        if (abort.signal.aborted && lifecycle) {
            const body = new FormData(form);
            body.set('pdf_action', 'cancel');
            body.set('pdf_conversion_token', String(lifecycle.session_token));
            body.set('target_gallery_id', String(lifecycle.gallery_id));
            await pdfRequest(form, body).catch(() => {});
        }
        throw new Error(abort.signal.aborted
            ? i18nForElement(form, 'pdf.cancelled', 'Cancelled. Acknowledged pages are preserved; retry to resume safely.')
            : (error instanceof Error ? error.message : String(error)));
    } finally {
        finishAdminOperation(operation, completed);
        if (stream) await stream.dispose();
        if (cancel) cancel.hidden = true;
        conversions.delete(form);
    }
}
