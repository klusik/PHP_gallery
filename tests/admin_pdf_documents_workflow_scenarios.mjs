/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_pdf_documents_workflow_scenarios.mjs
 * Module Type: Regression Test
 * Purpose: Verify attachment-only uploads, delegated conversion admission, lifecycle requests and cancellation.
 * Responsibilities: Exercise the Admin workflow with deterministic DOM, lifecycle and stream adapters.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';
import {ADMIN_PROGRESS_PERCENT_MAX} from '../public/assets/gallery-modules/admin-core.js';

/**
 * Describe one recorded request sent by the PDF workflow.
 * @typedef {Object} PdfWorkflowRequest
 * @property {string} url Form action URL passed to fetch.
 * @property {Map<string, string|{name: string, type: string}>} body Request fields, including the original file adapter, fresh CSRF and lifecycle action.
 * @property {AbortSignal|null|undefined} signal Optional cancellation signal sent with the request.
 */

/**
 * Describe one set of deterministic PDF workflow adapters and observations.
 * @typedef {Object} PdfWorkflowHarness
 * @property {PdfWorkflowSubmitHandler} submit Dispatch the delegated submit listener for a dynamically supplied form and return its status text.
 * @property {PdfWorkflowCancelHandler} cancel Dispatch the delegated cancel click for a form.
 * @property {(operation: {running: boolean, unresolved?: boolean}, file: File|File[], convertPages?: boolean, requestBudget?: number) => Promise<Record<string, unknown>>} attachOnly Submit original PDF adapters with the selected conversion and transport policy.
 * @property {PdfWorkflowRequest[]} requests Requests received by the mocked server.
 * @property {Array<{url: string, options: Record<string, unknown>}>} fetchCalls Full request call details.
 * @property {Array<{url: string, options: Record<string, unknown>}>} streamCalls Protected PDF source and renderer options.
 * @property {Array<{form: PdfWorkflowForm, stream: PdfWorkflowStream}>} streams Created conversion streams.
 * @property {Array<{form: PdfWorkflowForm, progress: PdfWorkflowProgress, operation: PdfWorkflowOperation, stream: PdfWorkflowStream, options: Record<string, unknown>}>} uploads Existing uploader calls.
 * @property {Array<{file: File, options: Record<string, unknown>}>} fragmented Calls to the staged original transport.
 * @property {PdfWorkflowOperation[]} operations Form-scoped operation intent records.
 * @property {string} initialUrl Browser URL before the test actions.
 * @property {{href: string, origin: string}} location Observable mock browser location.
 * @property {number} submitListenerCount Number of document-level submit handlers installed.
 * @property {() => Promise<void>} uploadStarted Resolves when the mocked uploader begins waiting for cancellation.
 */

/**
 * Describe one deterministic mocked server response.
 * @typedef {Object} PdfWorkflowResponse
 * @property {boolean} ok HTTP response success flag.
 * @property {Record<string, unknown>} payload JSON response fields.
 * @property {number} [status] Explicit HTTP status when the transport needs it.
 */

/**
 * Describe the callback selecting a deterministic mocked lifecycle response.
 * @typedef {(request: PdfWorkflowRequest, index: number) => PdfWorkflowResponse} PdfWorkflowResponseSelector
 */

/** @typedef {(file: File, options: Record<string, unknown>) => Record<string, unknown>} PdfWorkflowOriginalResponseSelector */

/** @typedef {(form: PdfWorkflowForm) => Promise<string>} PdfWorkflowSubmitHandler */
/** @typedef {(form: PdfWorkflowForm) => void} PdfWorkflowCancelHandler */
/** @typedef {(selector: string) => boolean} PdfWorkflowMatcher */
/** @typedef {(selector: string) => {value: string}|PdfWorkflowButton|PdfWorkflowStatus|PdfWorkflowProgress|null} PdfWorkflowQueryHandler */
/** @typedef {(selector: string) => PdfWorkflowButton[]} PdfWorkflowButtonQueryHandler */
/** @typedef {(settings: {baseName: string, startPage: number, pageDigits: number}) => void} PdfWorkflowConfigureHandler */
/** @typedef {(selector: string) => ({value: number}|null)} PdfWorkflowProgressQueryHandler */
/** @typedef {() => PdfWorkflowForm|null} PdfWorkflowFormOwnerHandler */
/** @typedef {(...values: unknown[]) => void} PdfWorkflowAppendHandler */

/**
 * Describe the original form's semantic controls and delegated event methods.
 * @typedef {Object} PdfWorkflowForm
 * @property {string} action Same-origin Admin endpoint.
 * @property {boolean} isConnected Whether the original form remains in the document.
 * @property {{pdfUrl: string, pdfRunning?: string}} dataset Protected source URL and running state.
 * @property {Array<[string, string]>} formDataEntries Fresh CSRF and semantic request fields.
 * @property {Map<string, {value: string}>} inputs Queryable semantic form controls.
 * @property {PdfWorkflowMatcher} matches Match one PDF conversion form selector.
 * @property {PdfWorkflowQueryHandler} querySelector Return the named form or progress control.
 * @property {PdfWorkflowButtonQueryHandler} querySelectorAll Find current submit buttons.
 */

/**
 * Describe the conversion operation owner used in this workflow fixture.
 * @typedef {Object} PdfWorkflowOperation
 * @property {boolean} unresolved Whether the server outcome may still be pending.
 * @property {boolean} running Whether this form currently owns a submission.
 * @property {unknown|null} prepared Retained prepared upload retry state, or null before upload preparation.
 * @property {{documentId: string, dpi: number, targetMode: string, convertPages?: boolean}|undefined} pdfSource Frozen source identity and semantic conversion settings.
 */

/**
 * Describe the page stream returned by the mocked PDF renderer.
 * @typedef {Object} PdfWorkflowStream
 * @property {number} pageCount Discovered PDF page count.
 * @property {number} dpi Output resolution.
 * @property {PdfWorkflowConfigureHandler} configure Apply lifecycle naming and resume settings.
 * @property {() => Promise<void>} dispose Release mock renderer resources.
 */

/**
 * Describe the progress elements accessed by the conversion workflow.
 * @typedef {Object} PdfWorkflowProgress
 * @property {boolean} hidden Whether the progress region is visible.
 * @property {string} innerHTML Markup installed for the progress indicators.
 * @property {PdfWorkflowProgressQueryHandler} querySelector Return the percentage progress control.
 */

/**
 * Describe the cancel control and its form owner.
 * @typedef {Object} PdfWorkflowButton
 * @property {boolean} hidden Whether the cancel action is visible.
 * @property {PdfWorkflowFormOwnerHandler} closest Resolve the owning form.
 */

/**
 * Describe the status element shown during conversion and finalization.
 * @typedef {Object} PdfWorkflowStatus
 * @property {string} textContent Current user-visible status.
 * @property {PdfWorkflowAppendHandler} append Append a generated result link.
 */

/**
 * Create a VM harness that intercepts the real document-delegated PDF form owner.
 * @param {PdfWorkflowResponseSelector} responseFor Select a deterministic response for each endpoint action.
 * @param {boolean} [waitForCancel=false] Keep the uploader pending until the delegated cancel control fires.
 * @param {boolean} [failUpload=false] Reject the uploader after lifecycle admission to retain uncertain intent.
 * @param {PdfWorkflowOriginalResponseSelector|null} [originalResponseFor=null] Optional staged attachment response owner.
 * @returns {Promise<PdfWorkflowHarness>} Form workflow adapters and observable requests.
 */
async function makeWorkflowHarness(responseFor, waitForCancel = false, failUpload = false, originalResponseFor = null) {
    const source = await readFile(new URL('../public/assets/gallery-modules/admin-pdf-documents.js', import.meta.url), 'utf8');
    const requests = [];
    const fetchCalls = [];
    const streamCalls = [];
    const streams = [];
    const uploads = [];
    const fragmented = [];
    const operations = [];
    const listeners = new Map();
    const intents = new WeakMap();
    let currentUrl = 'https://gallery.example/admin.php?tab=edit&id=17';
    const initialUrl = currentUrl;
    let uploadStartedResolve;
    const uploadStarted = new Promise(resolve => { uploadStartedResolve = resolve; });

    const location = new Proxy({href: currentUrl, origin: 'https://gallery.example'}, {
        set: (target, property, value) => {
            if (property === 'href') currentUrl = String(value);
            target[property] = value;
            return true;
        },
    });
    const document = {
        body: {dataset: {}},
        documentElement: {lang: 'en'},
        matches: () => false,
        querySelectorAll: () => [],
        addEventListener: (type, callback, capture) => {
            const existing = listeners.get(type) || [];
            existing.push({callback, capture});
            listeners.set(type, existing);
        },
        createElement: tag => ({tagName: tag, href: '', textContent: '', dataset: {}, append: () => {}}),
    };
    const fetch = async (url, options) => {
        const body = options.body;
        const request = {url: String(url), body, signal: options.signal};
        requests.push(request);
        fetchCalls.push({url: String(url), options});
        const response = responseFor(request, requests.length - 1);
        return {ok: response.ok, status: response.status ?? (response.ok ? 200 : 422), json: async () => response.payload};
    };
    const createPdfPngUploadStream = async (url, options) => {
        streamCalls.push({url, options});
        const stream = {
            pageCount: 3,
            dpi: options.dpi,
            configured: null,
            disposed: false,
            configure: settings => { stream.configured = settings; },
            dispose: async () => { stream.disposed = true; },
        };
        streams.push({form: activeForm, stream});
        return stream;
    };
    let activeForm = null;
    const uploadBrowserFileStream = async (form, progress, operation, stream, options) => {
        uploads.push({form, progress, operation, stream, options});
        const fill = progress.querySelector('[data-thumbnail-progress-fill]');
        if (fill) fill.value = 92;
        if (waitForCancel) {
            uploadStartedResolve();
            await new Promise((resolve, reject) => {
                options.signal.addEventListener('abort', () => reject(new Error('upload cancelled')), {once: true});
            });
        }
        if (failUpload) throw new Error('prepared page upload outcome is uncertain');
        return {ok: true, uploaded: 3};
    };
    const beginAdminOperation = (form) => {
        let operation = intents.get(form);
        if (!operation) {
            operation = {form, unresolved: false, running: false, prepared: null, pdfSource: undefined};
            intents.set(form, operation);
            operations.push(operation);
        }
        operation.running = true;
        return operation;
    };
    const finishAdminOperation = (operation, completed) => {
        if (!operation) return;
        operation.running = false;
        if (completed) intents.delete(operation.form);
    };
    const assertAdminOperationCurrent = operation => {
        if (!operation?.running) throw new Error('The parent upload operation is no longer current.');
    };
    const completeAdminMutation = async () => {};
    const i18nForElement = (_element, _key, fallback) => fallback;
    let uploadIdentity = 0;
    const context = vm.createContext({
        AbortController,
        ADMIN_PROGRESS_PERCENT_MAX,
        Element: Object,
        HTMLFormElement: Object,
        HTMLButtonElement: function () {},
        MutationObserver: function () { this.observe = () => {}; },
        FormData: function (form) { return new Map(form?.formDataEntries || []); },
        URL,
        window: {location},
        document,
        fetch,
        // Shared PDF metadata has its own production-closure scenarios below.
        scanPdfPageCountCells: () => {},
        createPdfPngUploadStream,
        uploadBrowserFileStream,
        beginAdminOperation,
        finishAdminOperation,
        assertAdminOperationCurrent,
        completeAdminMutation,
        i18nForElement,
        appendUploadProgressLog: () => {},
        createLargeUploadId: () => String(++uploadIdentity).padStart(64, '0'),
        uploadLargeOriginal: async (_form, file, options) => {
            fragmented.push({file, options});
            assert.ok(originalResponseFor, 'This scenario expects only ordinary PDF transport.');
            return originalResponseFor(file, options);
        },
        discardDefinitiveLargeOriginal: () => {},
        console,
    });
    const transformed = source
        .replace(/^import .*;\s*$/gm, '')
        .replace(/^export (?=(?:async )?function )/gm, '')
        .replaceAll('globalThis.setupGalleryPdfDocuments = setupGalleryPdfDocuments;', '');
    vm.runInContext(`${transformed}\nglobalThis.__setupGalleryPdfDocuments = setupGalleryPdfDocuments; globalThis.__uploadGalleryPdfFiles = uploadGalleryPdfFiles;`, context);
    context.__setupGalleryPdfDocuments();

    /**
     * Dispatch one submit event through the installed document-level owner.
     * @param {PdfWorkflowForm} form Newly rendered PDF conversion form.
     * @returns {Promise<void>} Resolves or rejects with the workflow result.
     */
    const submit = async form => {
        activeForm = form;
        const event = {target: form, submitter: null, prevented: false, stopped: false,
            preventDefault: () => { event.prevented = true; },
            stopImmediatePropagation: () => { event.stopped = true; }};
        const listener = (listeners.get('submit') || []).find(item => item.capture)?.callback;
        if (!listener) throw new Error('PDF workflow did not install its delegated submit listener.');
        await listener(event);
        assert.equal(event.prevented, true, 'Delegated PDF action must prevent navigation.');
        assert.equal(event.stopped, true, 'PDF workflow must own its form before generic handlers.');
        return form.querySelector('[data-pdf-status]').textContent;
    };

    /**
     * Dispatch one cancel click against the form currently owned by the PDF workflow.
     * @param {PdfWorkflowForm} form Form whose active conversion should be cancelled.
     * @returns {void} Run the delegated cancel click listener.
     */
    const cancel = form => {
        const button = {closest: selector => selector === '[data-pdf-cancel]' ? button : selector === 'form' ? form : null};
        const event = {target: button, preventDefault: () => {}};
        const clickListeners = listeners.get('click') || [];
        if (!clickListeners.length) throw new Error('PDF workflow did not install its delegated cancel listener.');
        clickListeners.forEach(listener => listener.callback(event));
    };

    const attachOnly = async (operation, file, convertPages = false, requestBudget = 0) => {
        const form = {dataset: {pdfAttachmentUrl: '/admin.php?tab=edit'}, action: '/admin.php?tab=edit',
            closest: () => null,
            querySelector: selector => {
                if (selector === '[name="csrf_token"]') return {value: 'csrf-fresh'};
                if (selector === '[data-browser-upload-toggle]') {
                    return {dataset: {browserUploadConfig: JSON.stringify({original_request_bytes: requestBudget})}};
                }
                return null;
            },
            insertAdjacentElement: () => {}};
        const progress = {querySelector: () => null};
        const files = Array.isArray(file) ? file : [file];
        return context.__uploadGalleryPdfFiles(form, progress, files, {galleryId: 17, targetMode: 'child', dpi: 150,
            convertPages, operation, baseResult: null});
    };
    return {submit, cancel, attachOnly, requests, fetchCalls, streamCalls, streams, uploads, operations,
        fragmented, initialUrl, location,
        submitListenerCount: (listeners.get('submit') || []).length, uploadStarted};
}

/**
 * Build a dynamically rendered conversion form with fresh CSRF and semantic inputs.
 * @param {'child'|'append'} targetMode Requested output destination.
 * @param {number} dpi Output resolution selected by the administrator.
 * @returns {PdfWorkflowForm} Fake form with the same controls read by the production module.
 */
function makeConversionForm(targetMode, dpi = 150) {
    const inputs = new Map([
        ['[name="document_id"]', {value: 'doc-abc'}],
        ['[name="dpi"]', {value: String(dpi)}],
        ['[name="target_mode"]', {value: targetMode}],
        ['[name="id"]', {value: '17'}],
    ]);
    const progressFill = {value: 0};
    const resourceWarning = {hidden: true, textContent: ''};
    const status = {textContent: '', append: () => {}};
    const progress = {
        hidden: true,
        innerHTML: '',
        querySelector: selector => selector === '[data-thumbnail-progress-fill]' ? progressFill : null,
    };
    const cancelButton = {hidden: true, closest: () => form};
    const form = {
        action: '/admin.php?tab=edit&id=17',
        isConnected: true,
        dataset: {pdfUrl: '/pdf/doc-abc/view?access=private'},
        formDataEntries: [['csrf_token', 'csrf-fresh'], ['document_id', 'doc-abc'], ['dpi', String(dpi)],
            ['target_mode', targetMode], ['id', '17'], ['operation_key', 'operation-key-1']],
        inputs,
        matches: selector => selector.includes('[data-pdf-convert-form]'),
        querySelector: selector => inputs.get(selector)
            || (selector === '[data-pdf-cancel]' ? cancelButton : null)
            || (selector === '[data-pdf-status]' ? status : null)
            || (selector === '[data-pdf-resource-warning]' ? resourceWarning : null)
            || (selector === '[data-upload-progress]' ? progress : null),
        querySelectorAll: () => [],
    };
    return form;
}

const successfulResponses = (request, index) => {
    const action = request.body.get('pdf_action');
    if (action === 'begin') return {ok: true, payload: {ok: true, status: 'pending', session_token: 'token-' + index,
        gallery_id: request.body.get('target_mode') === 'append' ? 17 : 99, prefix: 'pdf-doc-page-', page_digits: 4,
        start_page: 1, next_batch_index: 0}};
    if (action === 'finalize') return {ok: true, payload: {ok: true, target_url: ''}};
    if (action === 'cancel') return {ok: true, payload: {ok: true}};
    return {ok: false, payload: {ok: false, message: 'Unexpected PDF action.'}};
};

const workflow = await makeWorkflowHarness(successfulResponses);
const childForm = makeConversionForm('child', 200);
assert.equal(await workflow.submit(childForm), 'Completed');
assert.equal(workflow.submitListenerCount, 1, 'One document-level handler must cover dynamically rendered forms.');
assert.equal(workflow.requests[0].url, childForm.action, 'Lifecycle calls must use the original form action.');
assert.equal(workflow.requests[0].body.get('pdf_action'), 'begin', 'The lifecycle request must explicitly begin conversion.');
assert.equal(workflow.requests[0].body.get('csrf_token'), 'csrf-fresh', 'The lifecycle request must retain fresh form CSRF.');
assert.equal(workflow.requests[0].body.get('target_mode'), 'child', 'The child destination must be sent to lifecycle admission.');
assert.equal(workflow.requests[0].body.get('dpi'), '200', 'The selected DPI must be bound into lifecycle admission.');
assert.equal(workflow.requests[0].body.get('page_count'), '3', 'The discovered PDF page count must be declared before upload.');
assert.equal(workflow.streams[0].stream.configured.baseName, 'pdf-doc-page-');
assert.equal(workflow.streams[0].stream.configured.pageDigits, 4);
assert.equal(workflow.uploads[0].options.galleryId, 99, 'Private-child lifecycle response selects its returned gallery.');
assert.equal(workflow.requests[1].body.get('pdf_action'), 'finalize');
assert.equal(workflow.requests[1].body.get('pdf_conversion_token'), 'token-0');
assert.equal(workflow.requests[1].body.get('target_gallery_id'), '99');
assert.equal(workflow.requests.every(request => request.url === childForm.action), true);
assert.equal(workflow.location.href, workflow.initialUrl, 'PDF conversion must preserve the browser URL.');
assert.equal(workflow.operations[0].pdfSource.documentId, 'doc-abc');
assert.equal(Object.isFrozen(workflow.operations[0].pdfSource), true, 'Unresolved source identity and settings must be immutable.');

const appendForm = makeConversionForm('append', 96);
await workflow.submit(appendForm);
assert.equal(workflow.requests[2].body.get('target_mode'), 'append', 'The dynamically rerendered append destination must reach lifecycle admission.');
assert.equal(workflow.uploads[1].options.galleryId, 17, 'Append uses the existing gallery returned by lifecycle admission.');
assert.equal(workflow.requests[3].body.get('target_gallery_id'), '17', 'Finalization is bound to the existing destination gallery.');
assert.equal(workflow.submitListenerCount, 1, 'The replacement form is handled without adding a second delegated listener.');
assert.equal(workflow.location.href, workflow.initialUrl, 'Dynamically injected append forms remain in place.');

const unresolvedHarness = await makeWorkflowHarness(successfulResponses, false, true);
const unresolvedForm = makeConversionForm('child', 150);
assert.match(await unresolvedHarness.submit(unresolvedForm), /prepared page upload outcome is uncertain/);
assert.equal(unresolvedHarness.operations[0].unresolved, true, 'A failed upload retains its lifecycle intent for exact retry.');
assert.equal(Object.isFrozen(unresolvedHarness.operations[0].pdfSource), true, 'Retry semantics must be immutable once admitted.');
unresolvedForm.querySelector('[name="dpi"]').value = '200';
unresolvedForm.formDataEntries = unresolvedForm.formDataEntries.map(([name, value]) => [name, name === 'dpi' ? '200' : value]);
assert.match(await unresolvedHarness.submit(unresolvedForm), /unresolved/i, 'Changed conversion inputs must be refused before a new begin.');
assert.equal(unresolvedHarness.requests.length, 1, 'The changed retry must not make another lifecycle request.');
assert.equal(unresolvedHarness.streamCalls.length, 1, 'The changed retry must be refused before reopening the PDF.');

const attachmentOnlyHarness = await makeWorkflowHarness(() => ({ok: true, payload: {
    ok: true, message: 'PDF attached', document_id: 'doc-attachment', contexts: [], image_ids: [],
    mutation: {entity: 'pdf_document', entity_ids: ['doc-attachment']}, panel: {},
}}));
const attachmentOperation = {running: true};
let pdfBody = '%PDF-1.4\n';
const pdfObjects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>',
];
let xref = 'xref\n0 4\n0000000000 65535 f \n';
for (const [index, object] of pdfObjects.entries()) {
    xref += String(pdfBody.length).padStart(10, '0') + ' 00000 n \n';
    pdfBody += `${index + 1} 0 obj\n${object}\nendobj\n`;
}
const pdfTrailer = `trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n${pdfBody.length}\n%%EOF\n`;
const originalPdf = new File([pdfBody, xref, pdfTrailer], 'flight.pdf', {type: 'application/pdf'});
const attached = await attachmentOnlyHarness.attachOnly(attachmentOperation, originalPdf);
assert.equal(attachmentOnlyHarness.requests.length, 1, 'Default PDF upload sends only one original attachment request.');
assert.equal(attachmentOnlyHarness.requests[0].body.get('pdf_action'), 'upload');
assert.equal(attachmentOnlyHarness.requests[0].body.get('pdf_file'), originalPdf, 'Attachment keeps the original selected File identity.');
assert.equal(attachmentOnlyHarness.streamCalls.length, 0, 'Attachment-only upload never opens a PDF conversion stream.');
assert.equal(attachmentOnlyHarness.requests.some(request => request.body.get('pdf_action') === 'begin'), false,
    'Attachment-only upload never starts a page conversion lifecycle.');
assert.equal(attached.pdf_documents_uploaded, 1);
await attachmentOnlyHarness.attachOnly(attachmentOperation, originalPdf);
assert.equal(attachmentOnlyHarness.requests.length, 1, 'Retry after acknowledged attachment does not attach a duplicate document.');
await assert.rejects(attachmentOnlyHarness.attachOnly(attachmentOperation, originalPdf, true), /conversion choice/i,
    'Retry must preserve the originally frozen conversion choice.');
assert.equal(attachmentOnlyHarness.requests.length, 1, 'Changing conversion intent is rejected before another attachment.');

const overBoundaryPdf = new File([originalPdf, '\n'], 'next.pdf', {type: 'application/pdf'});
const boundaryHarness = await makeWorkflowHarness(() => ({ok: true, payload: {
    ok: true, document_id: 'boundary-direct', contexts: [], panel: {},
}}), false, false, () => ({ok: true, document_id: 'boundary-fragmented', contexts: [], panel: {}}));
const boundaryResult = await boundaryHarness.attachOnly(
    {running: true}, [originalPdf, overBoundaryPdf], false, originalPdf.size,
);
assert.equal(boundaryHarness.requests.length, 1, 'A PDF exactly at the budget uses ordinary transport.');
assert.equal(boundaryHarness.requests[0].body.get('pdf_file'), originalPdf);
assert.equal(boundaryHarness.fragmented.length, 1, 'An original one byte over budget uses the staged transport.');
assert.equal(boundaryHarness.fragmented[0].file, overBoundaryPdf);
assert.deepEqual(Array.from(boundaryResult.pdf_document_ids), ['boundary-direct', 'boundary-fragmented']);
assert.equal(boundaryHarness.streamCalls.length, 0, 'Both transport paths retain original PDFs.');

let interruptFallback = true;
const fallbackHarness = await makeWorkflowHarness(() => ({ok: false, status: 413, payload: {
    ok: false, message: 'Request too large',
}}), false, false, () => {
    if (interruptFallback) {
        interruptFallback = false;
        throw new Error('Temporary interruption');
    }
    return {ok: true, document_id: 'recovered-fragments', contexts: [], panel: {}};
});
const fallbackOperation = {running: true};
await assert.rejects(fallbackHarness.attachOnly(fallbackOperation, originalPdf), /Temporary interruption/);
const fallbackResult = await fallbackHarness.attachOnly(fallbackOperation, originalPdf);
assert.equal(fallbackHarness.requests.length, 1, 'Once fragmented, retries skip the rejected full-file request.');
assert.equal(fallbackHarness.fragmented.length, 2);
assert.equal(fallbackHarness.fragmented[0].options.uploadId, fallbackHarness.fragmented[1].options.uploadId);
assert.equal(fallbackHarness.fragmented[0].options.uploadId, fallbackHarness.requests[0].body.get('pdf_upload_key'));
assert.equal(fallbackResult.pdf_document_ids[0], 'recovered-fragments');

const rejectedHarness = await makeWorkflowHarness(() => ({ok: false, status: 422, payload: {
    ok: false, definitive: true, message: 'Invalid PDF',
}}));
const rejectedOperation = {running: true};
await assert.rejects(rejectedHarness.attachOnly(rejectedOperation, originalPdf), /Invalid PDF/);
assert.equal(rejectedOperation.unresolved, false, 'A definitive refusal releases a PDF-only intent.');

const failedFinalizeHarness = await makeWorkflowHarness((request, index) => {
    if (request.body.get('pdf_action') === 'begin') return successfulResponses(request, index);
    if (request.body.get('pdf_action') === 'finalize') return {ok: false, payload: {ok: false, message: 'finalize refused'}};
    return {ok: false, payload: {ok: false, message: 'Unexpected PDF action.'}};
});
const failedFinalizeForm = makeConversionForm('child', 150);
assert.match(await failedFinalizeHarness.submit(failedFinalizeForm), /finalize refused/);
assert.ok(failedFinalizeForm.querySelector('[data-upload-progress]').querySelector('[data-thumbnail-progress-fill]').value < 100,
    'A failed finalize response must never show 100 percent completion.');

const cancelHarness = await makeWorkflowHarness(successfulResponses, true);
const cancelForm = makeConversionForm('append', 150);
const cancelSubmission = cancelHarness.submit(cancelForm);
await cancelHarness.uploadStarted;
cancelHarness.cancel(cancelForm);
assert.match(await cancelSubmission, /Cancelled\./);
const cancelRequest = cancelHarness.requests.find(request => request.body.get('pdf_action') === 'cancel');
assert.ok(cancelRequest, 'The delegated cancel action must notify the conversion lifecycle.');
assert.equal(cancelRequest.body.get('pdf_conversion_token'), 'token-0');
assert.equal(cancelRequest.body.get('target_gallery_id'), '17');
assert.equal(cancelRequest.body.get('csrf_token'), 'csrf-fresh');
assert.equal(cancelRequest.url, cancelForm.action);
assert.equal(cancelHarness.location.href, cancelHarness.initialUrl, 'Cancellation must preserve the form URL.');

// Gallery-editor placement regression (#200): Media owns capability-scoped
// subsections while document actions stay outside the shared settings form.
const editorSourcePaths = [
    'app/controllers/admin_galleries_edit_page/overview.php',
    'app/controllers/admin_galleries_edit_page/controller.php',
    'app/controllers/admin_galleries_edit_page/tab_documents.php',
    'app/controllers/admin_galleries_edit_page/tab_tools.php',
    'app/controllers/admin_galleries_edit_page.php',
    'app/controllers/admin_galleries_edit_actions.php',
    'app/controllers/admin_galleries_edit_page/pdf_documents.php',
    'app/controllers/admin_galleries_edit_page/post_actions.php',
];
const editorSources = await Promise.all(editorSourcePaths.map(path =>
    readFile(new URL('../' + path, import.meta.url), 'utf8')));
const [overviewSource, editorSource, documentsSource, apiSource, entrySource,
    editActionsSource, pdfPostSource, ofpPostSource] = editorSources;
assert.match(overviewSource,
    /'id' => 'admin-edit-media',\s*'label' => t\('admin\.gallery_editor\.upload_media'/,
    'The gallery editor must expose the unified localized Media management tab.');
assert.doesNotMatch(overviewSource, /'id'\s*=>\s*'admin-edit-images'/,
    'Images must not remain a separate main editor tab.');
assert.doesNotMatch(overviewSource, /'id'\s*=>\s*'admin-edit-documents'/,
    'Documents must not remain a second main gallery-editor tab.');
assert.match(entrySource, /require_once __DIR__ \. '\/admin_galleries_edit_page\/tab_documents\.php'/,
    'The gallery editor must load the controller that prepares Media subsections.');
assert.match(editorSource,
    /if \(\(string\) \(\$_GET\['tab'\]\s*\?\?\s*''\) === 'admin-edit-documents'\)\s*\{\s*\$redirectParams\s*=\s*\[\s*'id' => \(int\) \$gallery\['id'\],\s*'tab' => 'admin-edit-media',\s*'media_section' => 'pdf'/,
    'A legacy Documents page request must redirect to Media with its PDF subsection selected.');
assert.match(editActionsSource,
    /if \(in_array\(\$tab, \['admin-edit-documents', 'admin-edit-images'\], true\)\)\s*\{\s*return 'admin-edit-media';/,
    'Legacy Documents and Images URLs must normalize to Media management.');
assert.match(editActionsSource,
    /if \(\$tab === 'admin-edit-documents'\)\s*\{\s*\$params\['media_section'\]\s*=\s*'pdf';/,
    'The Documents alias must retain the PDF subsection when it normalizes.');
assert.match(documentsSource,
    /\$documentsHtml\s*=\s*admin_gallery_pdf_documents_html\(\$gallery\)\s*\.\s*admin_edit_gallery_simbrief_legacy_panel_html\(\$gallery\)/,
    'The historical SimBrief PDF attachment must remain within the PDF subsection.');
assert.match(documentsSource, /'documents_html'\s*=>\s*\$documentsHtml/,
    'The combined PDF fragment must feed the unified Media subsection model.');
assert.match(documentsSource, /view_render_admin_gallery_media_tab\(/,
    'The prepared media fragments must use the presentation-owned tab wrapper.');
const mediaView = await readFile(new URL(
    '../app/views/admin_gallery_edit_tabs.php', import.meta.url
), 'utf8');
const layoutSource = await readFile(new URL(
    '../app/controllers/shared_layout.php', import.meta.url
), 'utf8');
const publicMediaSource = await readFile(new URL(
    '../app/views/public_gallery_lightbox.php', import.meta.url
), 'utf8');
const musicViewSource = await readFile(new URL(
    '../app/views/gallery_music.php', import.meta.url
), 'utf8');
const pdfViewSource = await readFile(new URL(
    '../app/views/gallery_pdf_documents.php', import.meta.url
), 'utf8');
const adminMediaStyles = await readFile(new URL(
    '../public/assets/styles/admin-gallery-media.css', import.meta.url
), 'utf8');
const publicMediaStyles = await readFile(new URL(
    '../public/assets/styles/lightbox.css', import.meta.url
), 'utf8');
const adminStyleOwnerStart = layoutSource.indexOf(
    'function shared_layout_admin_stylesheet_files()',
);
const publicStyleOwnerStart = layoutSource.indexOf(
    'function shared_layout_public_stylesheet_files()',
);
const adminStyleOwner = layoutSource.slice(
    adminStyleOwnerStart,
    publicStyleOwnerStart,
);
assert.ok(adminStyleOwnerStart >= 0 && publicStyleOwnerStart > adminStyleOwnerStart,
    'The fixture must inspect the actual shared Admin and public stylesheet owners.');
assert.ok(adminStyleOwner.indexOf("'assets/styles/lightbox.css'")
    < adminStyleOwner.indexOf("'assets/styles/admin.css'")
    && adminStyleOwner.indexOf("'assets/styles/admin-gallery-media.css'")
        > adminStyleOwner.indexOf("'assets/styles/admin.css'"),
'The real Admin cascade includes lightbox.css before Admin overrides and the scoped Media owner afterward.');
assert.ok(layoutSource.includes("'assets/styles/public-shared.css'")
    && layoutSource.includes("'assets/styles/public-content-widgets.css'"),
    'The separate public drawer fixture must load its public shared widget cascade.');
assert.match(publicMediaSource,
    /function view_media_panel_start\([\s\S]*?bool \$inline = false,[\s\S]*?string \$toolbarHtml = ''\s*,?\s*\)/,
    'The inline editor and public disclosure fixture must follow the production panel helper signature.');
assert.match(publicMediaSource,
    /if \(\$inline\)\s*\{[\s\S]*?gallery-media-inline[\s\S]*?return;[\s\S]*?<details class="gallery-media-widget"/,
    'Inline authenticated media and native public disclosure must remain separate branches of one owner.');
assert.match(musicViewSource,
    /\$headerControls = \$model\['editor'\] && \$model\['tracks'\] !== \[\]\s*\? view_music_player_controls\(false\) : '';/,
    'Music must prepare the inline player only for an editor with tracks.');
assert.match(musicViewSource,
    /view_media_panel_start\([\s\S]*?view_music_control_icon\('music'\),\s*\$model\['editor'\],\s*\$headerControls,/,
    'Music must route editor mode and its inline toolbar through the shared panel helper.');
assert.match(musicViewSource,
    /view_media_panel_end\(\$model\['editor'\]\)/,
    'Music must close the exact inline or public panel shape selected at its start.');
assert.match(pdfViewSource,
    /view_media_panel_start\([\s\S]*?view_music_control_icon\('document'\),\s*\$model\['editor'\],/,
    'PDF editing must use the shared helper inline while public output keeps its disclosure default.');
assert.match(pdfViewSource,
    /view_media_panel_end\(\$model\['editor'\]\)/,
    'PDF documents must close the exact panel shape selected by their editor mode.');
assert.match(pdfViewSource,
    /\$adminEditor\s*=\s*\$model\['editor'\]\s*&&\s*\$model\['admin'\];[\s\S]*?\$iconClass\s*=\s*\$adminEditor\s*\?\s*' ui-button ui-button--quiet ui-button--icon'\s*:\s*'';/,
    'Only the authenticated inline PDF editor adds the shared compact icon classes.');
// The renderer can emit attribute separators as dedicated PHP string fragments.
const pdfLinkSource = pdfViewSource.replace(/'\s*\.\s*"\\n +"\s*\.\s*'/g, ' ');
assert.match(pdfLinkSource,
    /'<a class="gallery-pdf-icon'\s*\.\s*\$iconClass\s*\.\s*'" href="'\s*\.\s*e\(\$document\['view_url'\]\)\s*\.\s*'" data-simbrief-ofp-open data-ofp-url="'/,
    'Both PDF view branches retain a native authorized link and the viewer hook.');
assert.match(pdfLinkSource,
    /'<a class="gallery-pdf-icon'\s*\.\s*\$iconClass\s*\.\s*'" href="'\s*\.\s*e\(\$document\['download_url'\]\)\s*\.\s*'" download="'\s*\.\s*e\(\$document\['filename'\]\)/,
    'Both PDF download branches retain a native link and the original filename.');
assert.doesNotMatch(adminMediaStyles,
    /#admin-edit-media \.gallery-pdf-icon\s*\{[^}]*\b(?:width|height|background|color|border(?:-radius)?|padding)\s*:/,
    'Admin PDF icon appearance and hit targets belong to the shared button.');
assert.match(publicMediaStyles,
    /\.gallery-pdf-documents \.gallery-pdf-icon:where\(:not\(\.ui-button\)\)\s*\{[^}]*\bwidth:\s*1\.65em;[^}]*\bbackground:\s*transparent;/,
    'Visitor PDF icons retain their compact styling without overriding shared buttons.');
assert.doesNotMatch(publicMediaStyles,
    /\.gallery-pdf-documents \.gallery-pdf-icon\s*\{[^}]*\b(?:width|height|background|color|border(?:-radius)?|padding)\s*:/,
    'PDF icon paint in the public stylesheet must exclude canonical buttons.');
assert.match(mediaView, /view_render_admin_tab_panel\(\s*'admin-edit-media'/,
    'The unified media view must own the single native main-tab identity.');
assert.match(mediaView, /class="admin-subtabs ui-tabs ui-tabs--nested gallery-editor-media-tabs"\s*'\s*\.\s*' data-admin-subtabs role="tablist"/,
    'Documents must contain the existing shared nested-tab owner for local media sections.');
for (const sectionKey of ['images', 'music', 'pdf', 'presentation', 'artwork']) {
    assert.ok(mediaView.includes("$sections['" + sectionKey + "'] ="),
        'The production media tab view must retain the ' + sectionKey + ' subsection.');
}
assert.match(mediaView,
    /\$panelId\s*=\s*'admin-gallery-media-'\s*\.\s*\$sectionKey/,
    'Nested panel IDs must be derived from their enabled Media subsection keys.');
assert.match(mediaView, /data-admin-subtab-panel/,
    'Nested Music, PDF, Presentation and Artwork sections must remain independently addressable panels.');
assert.match(mediaView, /if \(\$model\['music_html'\] !== ''\)/,
    'A disabled Music capability must omit its tab and panel.');
assert.match(mediaView, /if \(\$model\['documents_html'\] !== ''\)/,
    'A disabled PDF capability must omit its tab and panel.');
assert.match(mediaView, /if \(\$model\['presentation_html'\] !== ''\)/,
    'A disabled Presentation capability must omit its tab and panel.');
assert.match(mediaView,
    /\$formAttribute\s*=\s*' form="'\s*\.\s*e\(\$viewModel\['settings_form_id'\]\)/,
    'Artwork controls must be natively associated with the shared settings form.');
assert.match(mediaView,
    /\$sections\['artwork'\]\s*=\s*\[/,
    'The Artwork subsection must remain present in the unified Media renderer.');
assert.doesNotMatch(apiSource, /admin_gallery_pdf_documents_html|admin_edit_gallery_simbrief_legacy_panel_html/,
    'The API tab must not render PDF or SimBrief document forms.');
const closeSettingsFormAt = editorSource.search(/\bview_render_admin_gallery_editor_form_close\(\s*\[/);
const renderDocumentsAt = editorSource.search(/\badmin_edit_gallery_render_documents_tab\(\s*\$gallery,\s*\$activeEditTab,\s*\$imagesHtml\s*,?\s*\);/);
assert.ok(closeSettingsFormAt >= 0 && renderDocumentsAt > closeSettingsFormAt,
    'Independent PDF upload/conversion forms must render after the shared settings form closes.');
assert.match(pdfPostSource,
    /'tab' => 'admin-edit-media',\s*'media_section' => 'pdf'/,
    'PDF mutation metadata must return to the PDF subsection of Media.');
assert.match(ofpPostSource, /redirect_to\(\s*admin_edit_gallery_tab_url\(\s*\$galleryId,\s*'admin-edit-documents'\s*,?\s*\)\s*,?\s*\)/,
    'Legacy OFP non-JavaScript upload fallback must return to Documents.');

// Exercise the actual shared metadata queue independently of upload adapters.
// Two equal sources share one read; a changed version must reopen the original.
const metadataSource = await readFile(new URL(
    '../public/assets/gallery-modules/gallery-pdf-metadata.js', import.meta.url
), 'utf8');
let metadataActive = 0;
let metadataPeak = 0;
const metadataReads = [];
const metadataDisposals = [];
const pageTotal = {
    textContent: '…', removeAttribute: () => {},
};
const metadataSection = {
    querySelector: () => pageTotal,
    querySelectorAll: () => metadataCells,
};
const metadataCells = ['/one', '/one', '/two'].map(pdfUrl => ({
    dataset: {pdfUrl, pdfVersion: 'v1'}, isConnected: true, textContent: '…',
    closest: () => metadataSection, removeAttribute: () => {},
}));
const metadataRoot = {
    matches: () => false, querySelectorAll: () => metadataCells,
};
const metadataContext = vm.createContext({
    Element: Object,
    createPdfPngUploadStream: async url => {
        metadataReads.push(url);
        metadataActive += 1;
        metadataPeak = Math.max(metadataPeak, metadataActive);
        return {
            pageCount: url === '/one' ? 3 : 5,
            dispose: async () => {
                metadataActive -= 1;
                metadataDisposals.push(url);
            },
        };
    },
});
vm.runInContext(metadataSource
    .replace(/^import[^]*?;\s*$/m, '')
    .replace(/^export /gm, '')
    .replace('void drainPdfPageCounts();',
        'globalThis.metadataWork = drainPdfPageCounts();'), metadataContext);
metadataContext.scanPdfPageCountCells(metadataRoot);
assert.equal(pageTotal.textContent, '…', 'Pending pages must not become zero.');
await metadataContext.metadataWork;
assert.equal(pageTotal.textContent, '11', 'Sum all three authorized PDF rows.');
assert.deepEqual(metadataReads, ['/one', '/two'], 'Reuse exact-version metadata.');
assert.equal(metadataPeak, 1, 'PDF streams must never overlap.');
assert.deepEqual(metadataDisposals, ['/one', '/two'], 'Release every stream.');

const changedCell = {
    ...metadataCells[0], dataset: {pdfUrl: '/one', pdfVersion: 'v2'},
};
metadataCells.splice(0, metadataCells.length, changedCell);
metadataContext.scanPdfPageCountCells(metadataRoot);
await metadataContext.metadataWork;
assert.equal(metadataReads.length, 3, 'Changed source version must be reread.');
assert.equal(pageTotal.textContent, '3');

metadataContext.createPdfPngUploadStream = async () => {
    throw new Error('Denied or malformed original');
};
metadataCells.push({
    ...changedCell, dataset: {pdfUrl: '/denied', pdfVersion: 'v1'},
});
metadataContext.scanPdfPageCountCells(metadataRoot);
await metadataContext.metadataWork;
assert.equal(pageTotal.textContent, '—', 'Unknown pages must not be omitted.');
assert.equal(metadataCells[1].textContent, '—');

console.log('Admin PDF document workflow tests passed.');
