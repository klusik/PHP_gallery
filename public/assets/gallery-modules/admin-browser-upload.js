/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-browser-upload.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Coordinates the browser-side upload preparation path.
 *
 * Responsibilities:
 *   - Detect browser support before changing upload behavior
 *   - Run thumbnail preparation in a bounded worker pool
 *   - Package prepared originals and thumbnails into store-only ZIP batches
 *   - Upload batches with retry and acknowledgement cleanup
 *   - Return control to the normal upload path when no side effect happened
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
 *   2026-09-02
 */

import { appendUploadProgressLog, i18n, i18nForElement, updateBasicProgress } from './admin-core.js?v=20261214-stage5b-qualification-r3';
import {adminOperationBody, assertAdminOperationCurrent} from './admin-operation-keys.js?v=20261214-stage5b-qualification-r3';
import {isBrowserUploadAudioFile, uploadGalleryMusicFiles} from './gallery-music-upload.js?v=20260618-large-original-v5';
import {createBrowserUploadSelectionStream} from './browser-upload-archive-stream.js?v=20261214-stage5b-qualification-r3';
import {uploadLargeOriginal, discardDefinitiveLargeOriginal} from './large-file-upload.js?v=20260618-large-original-v5';

/**
 * Prepared uploader's existing session retained only for the current document's explicit retries.
 * @typedef {Object} PreparedSelectionUploadAttempt
 * @property {File[]} files Expanded immutable originals in upload order; no
 *     duplicate file-byte copy.
 * @property {ReturnType<typeof browserUploadConfig>} processingConfig
 *     Frozen-by-ownership preparation settings from the original attempt.
 * @property {ReturnType<typeof createBrowserProgressState>} progressState
 *     Pre-upload progress snapshot; byte counters use bytes.
 * @property {string} uploadSessionId Existing prepared-batch replay identity,
 *     not a classic operation key or credential.
 * @property {Awaited<ReturnType<typeof createBrowserBatcher>>} batcher Original
 *     package owner and acknowledged-cleanup callbacks.
 * @property {Array<{index: number, blob: Blob, itemCount: number, cleanup:
 *     function(): Promise<void>}>} batches Original indexed ZIP blobs and their
 *     existing cleanup callbacks.
 * @property {Array<{file: File, sourceIndex: number}>} largeImageSourceEntries
 *     Originals sent as fragments with their positions in the selection.
 * @property {boolean} serverSideStarted Whether server work may have started
 *     and automatic package abandonment is unsafe.
 * @property {Record<string, unknown>} [acknowledgedPhotoResult] Canonical photo
 *     aggregate retained after package cleanup while subsequent PDFs are
 *     unresolved.
 */

/** Describe the retained state of an incremental PDF or ordinary-image upload.
 * @typedef {Object} PreparedFileStreamUploadAttempt
 * @property {'pdf-file-stream'|'image-file-stream'} kind Source preparation
 *     contract selected for this intent.
 * @property {ReturnType<typeof browserUploadConfig>} processingConfig Original
 *     image and batch preparation settings.
 * @property {ReturnType<typeof createBrowserProgressState>} progressState
 *     Mutable byte/count counters owned by this upload.
 * @property {string} uploadSessionId Stable prepared-batch replay identity.
 * @property {Awaited<ReturnType<typeof createBrowserBatcher>>} batcher Original
 *     IndexedDB package owner.
 * @property {PdfUploadBatch[]} batches Original batch identities; acknowledged blobs are cleared.
 * @property {Set<number>} acknowledgedBatches Batch indices whose result has
 *     been merged exactly once.
 * @property {boolean} serverSideStarted Whether automatic abandonment is unsafe.
 * @property {Record<string, unknown>|null} gallerySeed Canonical acknowledged
 *     creation envelope, absent before creation or for an existing target.
 * @property {number} galleryId Destination ID, zero until a new private gallery is acknowledged.
 * @property {string} endpoint Original checked same-origin upload endpoint.
 * @property {string} conversionToken PDF conversion token; empty for ordinary images.
 * @property {number} sourceGalleryId Source PDF gallery; zero for ordinary images.
 * @property {number} startPage One-based original starting source position.
 * @property {number} nextSourceIndex Zero-based next source item not yet persisted by the batcher.
 * @property {import('./browser-upload-archive-stream.js').BrowserUploadSelectionStream} [selectionStream] Immutable manual source descriptors and retry cursor, without extracted image arrays.
 * @property {Record<string, unknown>} [acknowledgedPhotoResult] Completed photo aggregate retained while later attachments await retry.
 * @property {ReturnType<typeof emptyBrowserAggregate>} aggregate Canonical
 *     merged server result and counters.
 * @property {(PdfUploadStreamOptions & {endpoint:string,
 *     uploadSessionId:string, galleryId:number, conversionToken:string,
 *     sourceGalleryId:number, preparedThumbnailsRequired:boolean,
 *     processingConfig:ReturnType<typeof browserUploadConfig>,
 *     progressState:ReturnType<typeof createBrowserProgressState>,
 *     pageCount:number, dpi:number})|null} transportOptions Current attempt
 *     signal/callbacks and retained transport identity; null before transport
 *     setup.
 */

/** Describe either existing selection packages or an incremental source retained for exact retry.
 * @typedef {PreparedSelectionUploadAttempt|PreparedFileStreamUploadAttempt} PreparedUploadAttempt
 */

const workerScriptUrl = new URL('./browser-image-worker.js?v=20261013-icloud-auto-v2-20261203-r1', import.meta.url);
const tempDatabaseName = 'php_gallery_browser_uploads';
const tempStoreName = 'prepared_batches';

/**
 * Bound temporary buffers used to verify that image-worker output retains a page PNG unchanged.
 * Type: number.
 * Units: bytes per comparison slice.
 * Scope: one input/output PNG pair in the browser uploader.
 * Consumers: filesHaveSameBytes.
 * Rationale: compare every source byte without duplicating a large page into full-size buffers.
 */
const maximumPngCompareChunkBytes = 1024 * 1024;

/**
 * Describe a pull-driven ordered File source; PDF callers provide generated PNG pages.
 * @typedef {Object} PdfUploadFileStream
 * @property {number|undefined} pageCount Total source File count when known;
 *     PDF counts pages and image streams count admitted images.
 * @property {number|undefined} dpi Output resolution in dots per inch when known.
 * @property {string|undefined} sourceId Caller-owned source document identity.
 * @property {() => AsyncIterator<File>} [Symbol.asyncIterator] Create the ordered page iterator.
 * @property {(() => Promise<void>)|undefined} cancel Cancel current PDF work when supported.
 * @property {(() => Promise<void>)|undefined} dispose Release renderer resources when supported.
 * Image-mode callers provide supported originals; pageCount/startIndex retain
 *     the existing ordered stream cursor.
 */

/**
 * Describe incremental stream upload settings and progress callbacks.
 * @typedef {Object} PdfUploadStreamOptions
 * @property {AbortSignal|null} [signal] Cancellation signal for rendering and requests.
 * @property {string} [endpoint] Protected same-origin prepared-upload endpoint.
 * @property {string} [uploadSessionId] Server replay identity for prepared ZIP batches.
 * @property {number} [galleryId] Existing destination gallery identifier.
 * @property {string} [conversionToken] Opaque server-issued PDF conversion session token.
 * @property {number} [sourceGalleryId] Gallery that owns the source PDF document.
 * @property {number} [startPage] One-based first source page to upload.
 * @property {number} [startBatchIndex] First batch index for resumed upload.
 * @property {PdfUploadProgressHandler} [onProgress] Observe render, packaging and upload progress.
 * @property {PdfUploadAcknowledgmentHandler} [onBatchAcknowledged] Observe
 *     durable batch acknowledgment.
 * @property {'pdf'|'images'|'selection'} [sourceKind] PDF retains strict PNG checks;
 *     images restrict automatic new targets to private visibility; selection
 *     preserves the manual form's server-validated new-gallery visibility.
 */

/**
 * Describe progress emitted while pages are rendered or uploaded.
 * @typedef {Object} PdfUploadProgress
 * @property {string} phase Current lifecycle phase such as prepared, packaging,
 *     uploading or acknowledged.
 * @property {number} page One-based source page associated with the update.
 * @property {number} pages Total source PDF page count.
 * @property {number} dpi Output resolution in dots per inch.
 * @property {number|undefined} [batch] One-based ZIP batch number.
 * @property {number|undefined} [bytes] Current batch size in bytes.
 * @property {number|undefined} [uploadedBytes] Bytes acknowledged in the current batch.
 */

/** @typedef {(progress: PdfUploadProgress) => void} PdfUploadProgressHandler */

/**
 * Describe a durable server acknowledgment for one prepared page batch.
 * @typedef {Object} PdfUploadBatchAcknowledgment
 * @property {number} batchIndex Zero-based batch index.
 * @property {number} itemCount Number of page PNG files in the batch.
 * @property {Record<string, unknown>} result Server acknowledgment fields.
 */

/** @typedef {(acknowledgment: PdfUploadBatchAcknowledgment) => Promise<void>|void} PdfUploadAcknowledgmentHandler */

/**
 * Describe a prepared ZIP batch owned by the existing browser upload batcher.
 * @typedef {Object} PdfUploadBatch
 * @property {string} id Stable batch storage identifier.
 * @property {number} index Zero-based batch index.
 * @property {Blob|null} blob Store-only ZIP bytes retained until acknowledgment, then cleared.
 * @property {number} itemCount Number of ordered images in the batch; PDF callers supply PNG pages.
 * @property {number|undefined} [firstSourceIndex] Zero-based first source page index.
 * @property {number|undefined} [lastSourceIndex] Zero-based final source page index.
 * @property {() => Promise<void>} cleanup Remove the batch's temporary store data.
 */

/**
 * Describe one XMLHttpRequest byte progress event.
 * @typedef {Object} PdfUploadXhrProgress
 * @property {boolean} lengthComputable Whether the browser reports a complete request length.
 * @property {number} total Total request bytes when computable.
 * @property {number} loaded Request bytes sent so far.
 */

/** @typedef {(event: PdfUploadXhrProgress) => void} PdfUploadXhrProgressHandler */

/**
 * Return whether the browser-side upload path is enabled for this form submission.
 *
 * @param {HTMLFormElement} form Upload form.
 * @return {boolean} True when image preparation is selected or PDF/audio
 *     attachments require the protected browser workflow.
 */
export function browserUploadRequested(form) {
    if (selectedBrowserUploadPdfFiles(form).length > 0
        || selectedBrowserUploadMusicFiles(form).length > 0) return true;
    const toggle = form.querySelector('[data-browser-upload-toggle]');
    return toggle instanceof HTMLInputElement && toggle.checked && !toggle.disabled;
}

/**
 * Package and upload an ordered File stream through the existing prepared-image path.
 *
 * Files are consumed serially, stored by the existing IndexedDB batcher, and packaged
 * with its store-only ZIP worker. The stream is never expanded into a document-wide
 * File array. An uncertain upload retains the original ZIP batches on the operation
 * for an exact retry, while each acknowledged batch is reported before local cleanup.
 *
 * @param {HTMLFormElement} form Existing Admin upload or create-gallery form.
 * @param {HTMLElement} progress Existing upload progress container.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} operation Active form intent that owns retry identity.
 * @param {PdfUploadFileStream|import('./browser-upload-archive-stream.js').BrowserArchiveStream|import('./browser-upload-archive-stream.js').BrowserUploadSelectionStream} fileStream Ordered File stream, including optional PDF metadata or archive cursor and cleanup methods.
 * @param {PdfUploadStreamOptions} options Stream transport and acknowledgment options.
 * @returns {Promise<Record<string, unknown>>} Canonical merged server acknowledgment fields and accumulated upload counters.
 */
export async function uploadBrowserFileStream(form, progress, operation, fileStream, options = {}) {
    const imageMode = options.sourceKind === 'images' || options.sourceKind === 'selection';
    const imageText = (key, parameters = {}) => i18nForElement(form, key, i18n(key, ''), parameters);
    const preparedKind = imageMode ? 'image-file-stream' : 'pdf-file-stream';
    if (!fileStream || typeof fileStream[Symbol.asyncIterator] !== 'function') {
        throw new Error(imageMode ? imageText('admin.icloud.image_prepare_failed') : i18n('pdf.upload.stream_unavailable', 'The browser upload stream is unavailable.'));
    }
    const config = browserUploadConfig(form);
    const endpoint = String(options.endpoint || config.endpoint || '');
    const endpointUrl = new URL(endpoint, window.location.href);
    if (!config.enabled || !endpoint || endpointUrl.origin !== window.location.origin) {
        throw new Error(imageMode ? imageText('admin.browser_upload.strict_unavailable') : i18n('pdf.upload.endpoint_unavailable', 'The protected browser upload endpoint is unavailable. No pages were uploaded.'));
    }
    const signal = options.signal || null;
    const startPage = Math.max(1, Math.floor(Number(options.startPage || 1)));
    const pageCount = Math.max(0, Math.floor(Number(fileStream.pageCount || 0)));
    const totalFiles = pageCount > 0 ? Math.max(0, pageCount - startPage + 1) : 0;
    let prepared = operation.prepared;
    const displayStartPage = Number(prepared?.startPage || startPage);
    const isResume = Boolean(prepared);
    let batcher = null;
    let serverSideStarted = Boolean(prepared?.serverSideStarted);
    let processingConfig;
    let uploadSessionId;
    let progressState;
    const prepareThumbnails = Boolean(form.querySelector('input[name="create_thumbnails"]')?.checked);

    if (prepared) {
        if (prepared.kind !== preparedKind) {
            throw new Error(imageMode ? imageText('admin.operation.client_unresolved') : i18n('pdf.upload.retry_pending', 'Another prepared upload is awaiting an exact retry. Keep the original upload form open.'));
        }
        if (startPage !== Number(prepared.nextSourceIndex || 0) + 1) {
            throw new Error(imageMode ? imageText('admin.operation.client_unresolved') : i18n('pdf.upload.resume_page', 'Resume this PDF conversion at page {page}.', {page: Number(prepared.nextSourceIndex || 0) + 1}));
        }
        ({processingConfig, uploadSessionId, progressState, batcher} = prepared);
    } else {
        processingConfig = {
            ...config,
            thumbnailSizes: prepareThumbnails ? config.thumbnailSizes : [],
            thumbnailFormats: prepareThumbnails ? config.thumbnailFormats : [],
            workerCount: 1,
        };
        uploadSessionId = String(options.uploadSessionId || browserUploadSessionId());
        progressState = {
            totalFiles: pageCount,
            displayTotalFiles: pageCount,
            totalOriginalBytes: 0,
            displayTotalOriginalBytes: 0,
            preparedFiles: startPage - 1,
            preparedOriginalBytes: 0,
            preparedPackageBytes: 0,
            exifFiles: 0,
            gpsFiles: 0,
            exifObservedFiles: 0,
            totalBatches: 0,
            totalZipBytes: 0,
            preparedZipBytes: 0,
            uploadedBatches: 0,
            uploadedFiles: imageMode ? 0 : startPage - 1,
            uploadedZipBytes: 0,
            currentBatchIndex: 0,
            currentBatchBytes: 0,
            currentBatchUploadedBytes: 0,
            currentBatchStatus: '',
        };
    }

    try {
        if (!prepared) {
            batcher = await createBrowserBatcher({...processingConfig, expectedItemCount: pageCount, startBatchIndex: options.startBatchIndex}, uploadSessionId, {
                onBatchPackaging: (batchIndex, itemCount, byteCount) => {
                    appendUploadProgressLog(progress, imageMode ? imageText('admin.browser_upload.log_packaging_batch', {index: batchIndex + 1, count: itemCount, bytes: formatFileSize(byteCount)}) : i18n('pdf.upload.packaging', 'Packaging PDF pages ZIP {batch}: {count} page(s), estimated {bytes}.', {batch: batchIndex + 1, count: itemCount, bytes: formatFileSize(byteCount)}));
                    if (typeof options.onProgress === 'function') options.onProgress({phase: 'packaging', page: Number(prepared?.nextSourceIndex || 0), pages: pageCount, dpi: Number(fileStream.dpi || 150), batch: batchIndex + 1, bytes: byteCount, uploadedBytes: 0});
                },
                onBatchReady: async (batch) => {
                    progressState.preparedZipBytes += Number(batch.blob?.size || 0);
                    renderBrowserProgressMetrics(progress, progressState);
                    appendUploadProgressLog(progress, imageMode ? imageText('admin.browser_upload.log_packaged_batch', {index: batch.index + 1, count: batch.itemCount, bytes: formatFileSize(batch.blob.size)}) : i18n('pdf.upload.batch_ready', 'PDF pages ZIP {batch} ready: {count} page(s), {bytes}.', {batch: batch.index + 1, count: batch.itemCount, bytes: formatFileSize(batch.blob.size)}));
                    await acknowledgePdfUploadBatch(form, progress, operation, batch, prepared.transportOptions);
                },
            });
            updateBrowserUploadPhase(progress, 'preparing', imageMode ? imageText('admin.browser_upload.preparing') : i18n('pdf.upload.preparing', 'Preparing {count} PDF page image(s) in the browser...', {count: totalFiles || 'PDF'}));
            let sourceIndex = startPage - 1;
            const existingGalleryId = Number(options.galleryId || selectedBrowserGalleryId(form) || 0);
            if (!existingGalleryId && !imageMode) throw new Error(i18n('pdf.upload.destination_required', 'Select the destination gallery before starting PDF page upload.'));
            if (!existingGalleryId && imageMode && (
                form.querySelector('[name="upload_mode"]')?.value !== 'new'
                || (options.sourceKind !== 'selection'
                    && !['private', 'unpublished', 'draft'].includes(form.querySelector('[name="visibility"]')?.value))
            )) throw new Error(imageText('admin.icloud.private_required'));
            prepared = {
                kind: preparedKind,
                processingConfig,
                uploadSessionId,
                progressState,
                batcher,
                batches: batcher.batches,
                acknowledgedBatches: new Set(),
                serverSideStarted: false,
                gallerySeed: null,
                galleryId: existingGalleryId,
                endpoint: endpointUrl.href,
                conversionToken: String(options.conversionToken || ''),
                sourceGalleryId: Number(options.sourceGalleryId || 0),
                startPage,
                nextSourceIndex: sourceIndex,
                aggregate: emptyBrowserAggregate(null, existingGalleryId, 0),
                transportOptions: null,
            };
            operation.prepared = prepared;
        }
        progressState = prepared.progressState;
        prepared.transportOptions = {
            endpoint: prepared.endpoint || endpointUrl.href,
            uploadSessionId: prepared.uploadSessionId || uploadSessionId,
            galleryId: Number(prepared.galleryId || options.galleryId || selectedBrowserGalleryId(form) || 0),
            conversionToken: prepared.conversionToken || String(options.conversionToken || ''),
            sourceGalleryId: Number(prepared.sourceGalleryId || options.sourceGalleryId || 0),
            preparedThumbnailsRequired: prepareThumbnails,
            originalRequestBytes: config.originalRequestBytes,
            originalSessionId: uploadSessionId,
            signal,
            onBatchAcknowledged: options.onBatchAcknowledged,
            onProgress: options.onProgress,
            processingConfig: prepared.processingConfig,
            progressState,
            pageCount,
            dpi: Number(fileStream.dpi || 150),
        };
        renderBrowserProgressMetrics(progress, progressState);
        if (isResume) {
            for (const batch of prepared.batches) {
                if (batch.blob && !prepared.acknowledgedBatches.has(batch.index)) {
                    await acknowledgePdfUploadBatch(form, progress, operation, batch, prepared.transportOptions);
                }
            }
        }
        await consumePdfPageStream(form, operation, fileStream, startPage, pageCount, progress, batcher, prepared, prepared.transportOptions, options.onProgress);
        if (prepared.nextSourceIndex < (imageMode ? fileStream.pageCount : pageCount)) {
            throw new Error(imageMode ? imageText('admin.icloud.download_incomplete') : i18n('pdf.upload.stream_ended_early', 'PDF conversion ended before page {page}.', {page: prepared.nextSourceIndex + 1}));
        }
        await batcher.finish();
        progressState.totalBatches = prepared.batches.length;
        progressState.totalZipBytes = progressState.preparedZipBytes;
        if (imageMode) progressState.displayTotalFiles = progressState.preparedFiles;
        if (displayStartPage === 1) progressState.displayTotalOriginalBytes = progressState.preparedOriginalBytes;
        renderBrowserProgressMetrics(progress, progressState);
        if (!prepared.batches.length && !(imageMode && Number(prepared.aggregate.uploaded || 0) > 0)) throw new Error(imageMode ? imageText('admin.browser_upload.zip_no_supported_images') : i18n('pdf.upload.no_batches', 'The PDF conversion produced no upload batches.'));
        for (const batch of prepared.batches) {
            if (batch.blob && !prepared.acknowledgedBatches.has(batch.index)) {
                await acknowledgePdfUploadBatch(form, progress, operation, batch, {
                    ...prepared.transportOptions,
                });
            }
        }
        await batcher.cleanupPrepared();
        if (imageMode) progressState.totalFiles = fileStream.pageCount;
        updateBrowserUploadPhase(progress, 'confirming', imageMode ? imageText('admin.icloud.finalizing') : i18n('pdf.upload.finishing', 'Finishing PDF page upload...'));
        const aggregate = prepared.aggregate;
        aggregate.total_files = progressState.totalFiles;
        aggregate.redirect_url = appendUploadResultParams(aggregate.redirect_url || window.location.href, aggregate.uploaded, aggregate.scanned, aggregate.thumbnails, aggregate.thumbnail_failed);
        aggregate.fallback = {...(aggregate.fallback || {}), redirect_url: aggregate.redirect_url};
        if (aggregate.created_gallery && aggregate.gallery_id > 0) {
            aggregate.mutation = {type: 'gallery.create_with_upload', entity: 'gallery', action: 'create', entity_ids: [aggregate.gallery_id]};
        } else if (aggregate.mutation && typeof aggregate.mutation === 'object') {
            aggregate.mutation = {...aggregate.mutation, entity_ids: aggregate.image_ids.slice()};
        }
        return aggregate;
    } catch (error) {
        if (fileStream && typeof fileStream.cancel === 'function' && signal?.aborted) await fileStream.cancel();
        if (batcher && !serverSideStarted && !prepared?.serverSideStarted) {
            await batcher.abort();
            operation.prepared = null;
        }
        throw error;
    } finally {
        if (fileStream && typeof fileStream.dispose === 'function') await fileStream.dispose();
    }
}

/**
 * Consume ordered source Files one at a time and upload each ready batch before pulling again.
 * @param {HTMLFormElement} form Original upload form providing the current request policy.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} operation Exact owner of retries.
 * @param {PdfUploadFileStream|import('./browser-upload-archive-stream.js').BrowserArchiveStream|import('./browser-upload-archive-stream.js').BrowserUploadSelectionStream} fileStream Pull-driven source; PDF requires PNGs and image mode uses ordinary preparation.
 * @param {number} startPage One-based first source page in this stream.
 * @param {number} pageCount Initial admitted source count; archive integrity skips can reduce fileStream.pageCount.
 * @param {HTMLElement} progress Existing upload progress surface.
 * @param {Awaited<ReturnType<typeof createBrowserBatcher>>} batcher Existing ZIP batcher.
 * @param {{kind:'pdf-file-stream'|'image-file-stream',processingConfig: Record<string, unknown>, progressState: Record<string, number|string>, nextSourceIndex: number}} prepared Retained source kind, preparation and cursor state.
 * @param {PdfUploadStreamOptions & {endpoint: string, uploadSessionId: string, galleryId: number, conversionToken: string, sourceGalleryId: number, preparedThumbnailsRequired: boolean, dpi: number, pageCount: number, processingConfig: Record<string, unknown>, progressState: Record<string, number|string>}} transportOptions Current batch transport, progress counters and callbacks.
 * @param {PdfUploadProgressHandler|undefined} onProgress Optional conversion and upload progress callback.
 * @returns {Promise<void>} Resolves after each page has been staged and eligible batches acknowledged.
 */
async function consumePdfPageStream(form, operation, fileStream, startPage, pageCount, progress, batcher, prepared, transportOptions, onProgress) {
    let sourceIndex = startPage - 1;
    const iterator = fileStream[Symbol.asyncIterator]();
    let exhausted = false;
    try {
        while (true) {
            throwIfUploadStreamAborted(transportOptions.signal);
            const next = await iterator.next();
            if (next.done) {
                exhausted = true;
                break;
            }
            const file = next.value;
            throwIfUploadStreamAborted(transportOptions.signal);
            const imageMode = prepared.kind === 'image-file-stream';
            if (!(file instanceof File) || (!imageMode && (file.type !== 'image/png' || !/\.png$/i.test(file.name)))) {
                throw new Error(imageMode ? i18nForElement(progress, 'admin.icloud.image_prepare_failed', i18n('admin.icloud.image_prepare_failed', 'Image preparation failed.')) : i18n('pdf.upload.invalid_page_file', 'The PDF converter must provide genuine PNG Files in page order.'));
            }
            if (imageMode && transportOptions.originalRequestBytes > 0
                && file.size > transportOptions.originalRequestBytes
            ) {
                await batcher.flush();
                if (!prepared.galleryId) {
                    operation.unresolved = true;
                    prepared.serverSideStarted = true;
                    const seed = await createGalleryForBrowserUpload(form, operation);
                    prepared.galleryId = Number(seed.gallery_id || 0);
                    if (!prepared.galleryId) throw new Error(i18n('admin.browser_upload.gallery_create_failed'));
                    prepared.gallerySeed = seed;
                    prepared.aggregate = emptyBrowserAggregate(seed, prepared.galleryId, 0);
                    prepared.aggregate.created_gallery = true;
                    appendServerUploadEvents(progress, seed.upload_events || []);
                }
                const originalOptions = {
                    kind: 'image', galleryId: prepared.galleryId, sourceIndex,
                    occurrenceIndex: sourceIndex, uploadSessionId: transportOptions.originalSessionId,
                    createThumbnails: transportOptions.preparedThumbnailsRequired,
                    progress, onProgress: state => updateLargeOriginalProgress(progress, file, state),
                };
                let result;
                try { result = await uploadLargeOriginal(form, file, originalOptions, operation); }
                catch (error) {
                    if (error?.definitive) discardDefinitiveLargeOriginal(file, originalOptions, operation);
                    throw error;
                }
                mergeBrowserResult(prepared.aggregate, result);
                prepared.progressState.preparedFiles++;
                prepared.progressState.preparedOriginalBytes += file.size;
                prepared.progressState.totalOriginalBytes += file.size;
                prepared.progressState.uploadedFiles += Number(result.uploaded || 0);
                sourceIndex++;
                prepared.nextSourceIndex = sourceIndex;
                if (typeof onProgress === 'function') onProgress({phase: 'acknowledged', page: sourceIndex, pages: pageCount});
                continue;
            }
            const item = imageMode
                ? await prepareStreamImageFile(file, {...prepared.processingConfig, signal: transportOptions.signal}, sourceIndex)
                : await prepareStreamPngFile(file, prepared.processingConfig, sourceIndex);
            if (!item) throw new Error(i18nForElement(progress, 'admin.icloud.image_prepare_failed', i18n('admin.icloud.image_prepare_failed', 'Image preparation failed.')));
            throwIfUploadStreamAborted(transportOptions.signal);
            if (batcher.shouldFlushBefore(item)) await batcher.flush();
            const added = await batcher.addItem(item);
            prepared.progressState.preparedFiles++;
            prepared.progressState.totalOriginalBytes += file.size;
            prepared.progressState.preparedOriginalBytes += file.size;
            prepared.progressState.preparedPackageBytes += added.itemBytes;
            if (item.originalDetectedFormat === 'jpg') {
                prepared.progressState.exifObservedFiles++;
            }
            if (item.clientExif && typeof item.clientExif === 'object') {
                prepared.progressState.exifFiles++;
                if (clientExifHasGps(item.clientExif)) prepared.progressState.gpsFiles++;
            }
            if (imageMode) prepared.progressState.displayTotalFiles = fileStream.pageCount;
            sourceIndex++;
            prepared.nextSourceIndex = sourceIndex;
            updateBrowserUploadPhase(progress, 'preparing', imageMode ? i18nForElement(progress, 'admin.browser_upload.prepared_count', '', {count: sourceIndex, total: fileStream.pageCount}) : i18n('pdf.upload.prepared_page', 'Prepared PDF page {page} in the browser.', {page: sourceIndex}));
            renderBrowserProgressMetrics(progress, prepared.progressState);
            if (typeof onProgress === 'function') {
                onProgress({phase: 'prepared', page: sourceIndex, pages: pageCount, dpi: Number(fileStream.dpi || 150)});
            }
            if (added.flushRequired) await batcher.flush();
        }
    } finally {
        if (!exhausted && typeof iterator.return === 'function') await iterator.return();
    }
}

/**
 * Upload one newly packaged File-stream batch and release its bytes only after acknowledgment.
 * @param {HTMLFormElement} form Original upload form with current CSRF fields.
 * @param {HTMLElement} progress Upload progress surface.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} operation Active upload intent.
 * @param {PdfUploadBatch} batch One pending prepared ZIP batch with its original blob.
 * @param {PdfUploadStreamOptions & {endpoint: string, uploadSessionId: string, galleryId: number, conversionToken: string, sourceGalleryId: number, preparedThumbnailsRequired: boolean, processingConfig: Record<string, unknown>, progressState: Record<string, number|string>, pageCount: number, dpi?: number}} options Batch transport and progress state.
 * @returns {Promise<void>} Resolves after durable acknowledgment and local batch cleanup.
 */
async function acknowledgePdfUploadBatch(form, progress, operation, batch, options) {
    throwIfUploadStreamAborted(options.signal);
    assertAdminOperationCurrent(operation);
    if (operation.prepared.kind === 'image-file-stream' && !operation.prepared.galleryId) {
        operation.unresolved = true;
        operation.prepared.serverSideStarted = true;
        const seed = await createGalleryForBrowserUpload(form, operation);
        const galleryId = Number(seed.gallery_id || 0);
        if (!galleryId) throw new Error(i18n('admin.browser_upload.gallery_create_failed'));
        operation.prepared.gallerySeed = seed;
        operation.prepared.galleryId = galleryId;
        options.galleryId = galleryId;
        operation.prepared.aggregate = emptyBrowserAggregate(seed, galleryId, 0);
        operation.prepared.aggregate.created_gallery = true;
        operation.prepared.aggregate.gallery_id = galleryId;
        appendServerUploadEvents(progress, seed.upload_events || []);
    }
    if (operation.prepared.kind === 'image-file-stream') options.galleryId = operation.prepared.galleryId;
    operation.unresolved = true;
    operation.prepared.serverSideStarted = true;
    const progressState = options.progressState;
    const uploadedBeforeBatch = progressState.uploadedZipBytes;
    progressState.currentBatchIndex = batch.index + 1;
    progressState.currentBatchBytes = Number(batch.blob.size || 0);
    progressState.currentBatchUploadedBytes = 0;
    progressState.currentBatchStatus = 'sending';
    if (progress.hasAttribute?.('data-mounted-browser-upload-progress')) {
        updateBrowserUploadPhase(progress, 'transferring', uploadStatus(progress, 'sending'));
    }
    renderBrowserProgressMetrics(progress, progressState);
    const batchPage = Math.max(0, Number(batch.lastSourceIndex ?? operation.prepared.nextSourceIndex - 1) + 1);
    if (typeof options.onProgress === 'function') options.onProgress({phase: 'uploading', page: batchPage, pages: options.pageCount, dpi: Number(options.dpi || 150), batch: batch.index + 1, bytes: progressState.currentBatchBytes, uploadedBytes: 0});
    const transport = {
        endpoint: options.endpoint,
        conversionToken: options.conversionToken,
        sourceGalleryId: options.sourceGalleryId,
        signal: options.signal,
        onRetry: (attempt, total) => reportBrowserUploadRetry(progress, progressState, attempt, total),
    };
    const result = await uploadPreparedBatchWithRetry(form, options.processingConfig, options.galleryId, options.uploadSessionId, batch, batch.index, 0, options.preparedThumbnailsRequired, (event) => {
        const previousStatus = progressState.currentBatchStatus;
        progressState.currentBatchStatus = event.lengthComputable && event.total > 0 && event.loaded >= event.total ? 'awaiting_ack' : 'sending';
        if (progress.hasAttribute?.('data-mounted-browser-upload-progress')
            && previousStatus !== progressState.currentBatchStatus) {
            const awaiting = progressState.currentBatchStatus === 'awaiting_ack';
            updateBrowserUploadPhase(progress, awaiting ? 'confirming' : 'transferring',
                uploadStatus(progress, progressState.currentBatchStatus));
        }
        if (event.lengthComputable && event.total > 0) {
            progressState.currentBatchUploadedBytes = Math.round(Number(batch.blob.size || 0) * Math.max(0, Math.min(1, event.loaded / event.total)));
        }
        renderBrowserProgressMetrics(progress, progressState);
        if (typeof options.onProgress === 'function') options.onProgress({phase: 'uploading', page: batchPage, pages: options.pageCount, dpi: Number(options.dpi || 150), batch: batch.index + 1, bytes: progressState.currentBatchBytes, uploadedBytes: progressState.currentBatchUploadedBytes});
    }, transport).catch((error) => {
        progressState.currentBatchStatus = 'failed';
        renderBrowserProgressMetrics(progress, progressState);
        throw error;
    });
    progressState.uploadedBatches++;
    progressState.uploadedFiles += Number(result.uploaded || 0);
    progressState.uploadedZipBytes = uploadedBeforeBatch + Number(batch.blob.size || 0);
    progressState.currentBatchUploadedBytes = Number(batch.blob.size || 0);
    progressState.currentBatchStatus = 'acknowledged';
    renderBrowserProgressMetrics(progress, progressState);
    if (typeof options.onProgress === 'function') options.onProgress({phase: 'acknowledged', page: batchPage, pages: options.pageCount, dpi: Number(options.dpi || 150), batch: batch.index + 1, bytes: progressState.currentBatchBytes, uploadedBytes: progressState.currentBatchBytes});
    appendServerUploadEvents(progress, result.upload_events || []);
    mergeBrowserResult(operation.prepared.aggregate, result);
    if (typeof options.onBatchAcknowledged === 'function') {
        await options.onBatchAcknowledged({batchIndex: batch.index, itemCount: Number(batch.itemCount || 0), result});
    }
    operation.prepared.acknowledgedBatches.add(batch.index);
    await batch.cleanup();
    batch.blob = null;
}

/**
 * Throw when an upload stream has been cancelled by its owning form workflow.
 * @param {AbortSignal|null} signal Optional PDF or automatic archive cancellation signal.
 * @returns {void} No value when the operation remains active.
 */
function throwIfUploadStreamAborted(signal) {
    if (signal && signal.aborted) throw new Error(i18n('admin.icloud.cancelled', 'Import cancelled. Keep this form open and retry to reconcile any batch already sent.'));
}

/**
 * Prepare one rendered PNG with the existing image worker while preserving its original bytes.
 * @param {File} file Rendered PNG page from the PDF converter.
 * @param {Record<string, unknown>} config Existing thumbnail preparation settings.
 * @param {number} sourceIndex Stable zero-based page order for ZIP manifests.
 * @returns {Promise<{originalFile: File, originalDetectedFormat: string, originalPath: string, originalName: string, originalSize: number, variants: Array<{path: string, blob: Blob}>, sourceIndex: number}>} Prepared image metadata with the exact input PNG as originalFile.
 */
async function prepareStreamPngFile(file, config, sourceIndex) {
    const prepared = await prepareStreamImageFile(file, config, sourceIndex);
    if (!prepared || prepared.originalDetectedFormat !== 'png' || !(await filesHaveSameBytes(prepared.originalFile, file))) {
        throw new Error(i18n('pdf.upload.page_prepare_failed', 'Rendered PDF page {page} failed PNG preparation.', {page: sourceIndex + 1}));
    }
    return prepared;
}

/** Prepare one ordered ordinary image through the existing worker pool without retaining other source images.
 * @param {File} file One verified ZIP image or rendered PDF page.
 * @param {Record<string, unknown>} config Existing image-worker settings including optional cancellation.
 * @param {number} sourceIndex Stable zero-based File-stream index used by the existing manifest/batcher.
 * @returns {Promise<{originalFile:File,originalDetectedFormat:string,originalPath:string,originalName:string,originalSize:number,variants:Array<{path:string,blob:Blob}>,sourceIndex:number}|null>} Ordinary prepared original/variants, or null if no worker item was produced so the source-specific caller can report failure.
 */
async function prepareStreamImageFile(file, config, sourceIndex) {
    let prepared = null;
    await processFilesWithWorkerPool([file], {...config, workerCount: 1, workerItemIdOffset: sourceIndex}, async item => { prepared = {...item, sourceIndex}; });
    return prepared;
}

/**
 * Compare a worker-returned original with its input without retaining whole-document data.
 * @param {File} preparedFile Original File returned by the image worker.
 * @param {File} inputFile Exact rendered PNG supplied to the worker.
 * @returns {Promise<boolean>} True only when MIME, size and every byte match.
 */
async function filesHaveSameBytes(preparedFile, inputFile) {
    if (!(preparedFile instanceof File) || preparedFile.type !== inputFile.type || preparedFile.size !== inputFile.size) return false;
    for (let offset = 0; offset < inputFile.size; offset += maximumPngCompareChunkBytes) {
        const end = Math.min(inputFile.size, offset + maximumPngCompareChunkBytes);
        const [left, right] = await Promise.all([
            preparedFile.slice(offset, end).arrayBuffer(),
            inputFile.slice(offset, end).arrayBuffer(),
        ]);
        const first = new Uint8Array(left);
        const second = new Uint8Array(right);
        for (let index = 0; index < first.length; index++) {
            if (first[index] !== second[index]) return false;
        }
    }
    return true;
}

/**
 * Run the browser upload path or ask the caller to use the default path.
 *
 * @param {HTMLFormElement} form Upload form.
 * @param {HTMLElement} progress Progress container.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} operation
 *     Original form intent; retains this uploader's own session/batches after
 *     uncertainty.
 * @param {AbortSignal|null} signal Optional assisted-import cancellation;
 *     retains uncertain prepared batches for exact replay.
 * @return
 *     {Promise<import('./admin-side-panel.js').AdminPanelResponse|{fallback:true,
 *     reason:string}>} Canonical upload response or no-files fallback request.
 */
export async function runBrowserGalleryUpload(form, progress, operation, signal = null) {
    throwIfUploadStreamAborted(signal);
    operation.confirmedOriginals ||= new Map();
    const config = browserUploadConfig(form);
    const selectedFiles = selectedBrowserUploadFiles(form);
    const pdfFiles = selectedBrowserUploadPdfFiles(form);
    const musicFiles = selectedBrowserUploadMusicFiles(form);
    await validateSelectedPdfSources(pdfFiles);
    validateOriginalSelection(config, selectedFiles, pdfFiles, musicFiles);
    const hasAttachments = pdfFiles.length > 0 || musicFiles.length > 0;
    const archiveSelected = selectedFiles.some(isBrowserUploadZipFile);
    const prepareThumbnails = Boolean(form.querySelector('input[name="create_thumbnails"]')?.checked);
    if (hasAttachments) {
        if (!Object.prototype.hasOwnProperty.call(form.dataset, 'pdfOriginalCloseOnSuccess')) {
            form.dataset.pdfOriginalCloseOnSuccess = form.hasAttribute('data-gallery-panel-close-on-success')
                ? form.getAttribute('data-gallery-panel-close-on-success') || ''
                : '__absent__';
        }
        form.setAttribute('data-gallery-panel-close-on-success', '0');
    } else if (Object.prototype.hasOwnProperty.call(form.dataset, 'pdfOriginalCloseOnSuccess')) {
        const originalValue = form.dataset.pdfOriginalCloseOnSuccess;
        if (originalValue === '__absent__') form.removeAttribute('data-gallery-panel-close-on-success');
        else form.setAttribute('data-gallery-panel-close-on-success', originalValue);
        delete form.dataset.pdfOriginalCloseOnSuccess;
    }
    if (selectedFiles.length === 0 && !hasAttachments) {
        return {fallback: true, reason: 'no_files'};
    }
    if (!config.enabled && selectedFiles.length > 0) {
        throw new Error(i18n('admin.browser_upload.strict_unavailable', 'Browser-side processing is enabled for this upload, but it is unavailable. No files were uploaded. Uncheck browser-side processing to use the server path instead.'));
    }
    const capability = selectedFiles.length ? browserUploadCapability(config, selectedFiles) : {ok: true};
    if (!capability.ok) {
        if (archiveSelected) throw new Error(i18n('admin.browser_upload.zip_browser_required', 'ZIP import requires the browser-assisted upload path and a compatible browser.'));
        throw new Error(browserUploadStrictCapabilityMessage(capability.reason));
    }
    if (hasAttachments && operation.prepared?.acknowledgedPhotoResult) {
        assertAdminOperationCurrent(operation);
        return uploadSelectedGalleryAttachments(
            form, progress, pdfFiles, musicFiles, operation,
            operation.prepared.acknowledgedPhotoResult
        );
    }

    const processingConfig = operation.prepared?.processingConfig || {
        ...config,
        thumbnailSizes: prepareThumbnails ? config.thumbnailSizes : [],
        thumbnailFormats: prepareThumbnails ? config.thumbnailFormats : [],
    };

    updateBrowserUploadPhase(progress, 'preparing', archiveSelected ? i18n('admin.browser_upload.extracting_archives', 'Inspecting selected ZIP archives in the browser...') : i18n('admin.browser_upload.preparing', 'Preparing images in the browser...'));
    const preserveOrder = Boolean(form.querySelector('[data-gallery-upload-preview]'));
    if (archiveSelected) {
        const activeSignal = signal || new AbortController().signal;
        const stream = operation.prepared?.selectionStream
            || await createBrowserUploadSelectionStream(selectedFiles,
                processingConfig, progress, activeSignal,
                preserveOrder ? null : compareUploadFilesByDefaultFolderOrder);
        stream.signal = activeSignal;
        stream.startIndex = Number(operation.prepared?.nextSourceIndex || 0);
        if (!stream.pageCount && hasAttachments) {
            return uploadSelectedGalleryAttachments(
                form, progress, pdfFiles, musicFiles, operation, null);
        }
        try {
            const result = await uploadBrowserFileStream(form, progress,
                operation, stream, {signal: activeSignal,
                    sourceKind: 'selection', startPage: stream.startIndex + 1});
            if (hasAttachments) {
                operation.prepared.acknowledgedPhotoResult = result;
                return await uploadSelectedGalleryAttachments(
                    form, progress, pdfFiles, musicFiles, operation, result);
            }
            return result;
        } catch (error) {
            if (!operation.prepared?.serverSideStarted
                && ['QuotaExceededError', 'InvalidStateError', 'SecurityError', 'UnknownError'].includes(error?.name)) {
                throw new Error(i18n('admin.icloud.storage_failed'));
            }
            throw error;
        } finally {
            if (operation.prepared?.kind === 'image-file-stream') {
                operation.prepared.selectionStream = stream;
            }
        }
    }
    const files = operation.prepared?.files || (preserveOrder
        ? selectedFiles : selectedFiles.slice().sort(compareUploadFilesByDefaultFolderOrder));
    if (files.length === 0 && hasAttachments) {
        let attachmentGalleryId = selectedBrowserGalleryId(form);
        let attachmentSeed = operation.largeUploadGallerySeed || null;
        if (!attachmentGalleryId) {
            attachmentSeed ||= await createGalleryForBrowserUpload(form, operation);
            attachmentGalleryId = Number(attachmentSeed.gallery_id || 0);
            if (!attachmentGalleryId) throw new Error(i18n('admin.browser_upload.gallery_create_failed', 'The gallery was created, but no gallery id was returned.'));
            operation.largeUploadGallerySeed = attachmentSeed;
        }
        return uploadSelectedGalleryAttachments(
            form, progress, pdfFiles, musicFiles, operation,
            attachmentSeed ? emptyBrowserAggregate(attachmentSeed, attachmentGalleryId, 0) : null
        );
    }
    if (files.length === 0) throw new Error(i18n('admin.browser_upload.zip_no_supported_images', 'No supported images were found in the selected ZIP archives.'));
    const progressState = operation.prepared?.progressState ?? createBrowserProgressState(files);
    updateBrowserUploadPhase(progress, 'preparing', i18n('admin.browser_upload.preparing', 'Preparing images in the browser...'));
    renderBrowserProgressMetrics(progress, progressState);
    appendUploadProgressLog(progress, i18n('admin.browser_upload.log_selected', 'Selected {count} image(s), {bytes} original data.', {count: files.length, bytes: formatFileSize(progressState.totalOriginalBytes)}));
    const uploadSessionId = operation.prepared?.uploadSessionId || browserUploadSessionId();
    const originalRequestBudget = Number(config.originalRequestBytes || 0);
    const largeImageSourceEntries = operation.prepared?.largeImageSourceEntries || (!operation.prepared && originalRequestBudget > 0
        ? files.map((file, sourceIndex) => ({file, sourceIndex})).filter(entry => entry.file.size > originalRequestBudget) : []);
    const preparedSourceIndexes = files.map((file, index) => ({file, index})).filter(entry =>
        !originalRequestBudget || entry.file.size <= originalRequestBudget);
    const preparedFiles = preparedSourceIndexes.map(entry => entry.file);
    let batcher = operation.prepared?.batcher || null;
    let serverSideStarted = operation.prepared?.serverSideStarted || false;

    try {
        if (!operation.prepared && preparedFiles.length) {
            batcher = await createBrowserBatcher(processingConfig, uploadSessionId, {
                onBatchPackaging: (batchIndex, itemCount, byteCount) => {
                    appendUploadProgressLog(progress, i18n('admin.browser_upload.log_packaging_batch', 'Packaging ZIP {index}: {count} image(s), estimated {bytes}.', {index: batchIndex + 1, count: itemCount, bytes: formatFileSize(byteCount)}));
                },
                onBatchReady: (batch) => {
                    appendUploadProgressLog(progress, i18n('admin.browser_upload.log_packaged_batch', 'ZIP {index} ready: {count} image(s), {bytes}.', {index: batch.index + 1, count: batch.itemCount || 0, bytes: formatFileSize(batch.blob?.size || 0)}));
                },
            });
            await processFilesWithWorkerPool(preparedFiles, {...processingConfig, signal}, async (item, completed, total) => {
                const localIndex = item.sourceIndex;
                const sourceIndex = Number(preparedSourceIndexes[localIndex]?.index ?? localIndex);
                item.sourceIndex = sourceIndex;
                if (config.originalRequestBytes > 0
                    && preparedItemByteSize(item) > config.originalRequestBytes
                ) {
                    largeImageSourceEntries.push({file: preparedFiles[localIndex], sourceIndex});
                    appendUploadProgressLog(progress, i18n('browser_upload.original_preparing', 'Preparing {filename}…', {filename: String(item.originalName || '')}));
                    return;
                }
                const prepared = await batcher.addItem(item);
                progressState.preparedFiles++;
                progressState.preparedOriginalBytes += Number(item.originalSize || 0);
                progressState.preparedPackageBytes += Number(prepared.itemBytes || 0);
                if (item.originalDetectedFormat === 'jpg') {
                    progressState.exifObservedFiles++;
                }
                if (item.clientExif && typeof item.clientExif === 'object') {
                    progressState.exifFiles++;
                    if (clientExifHasGps(item.clientExif)) {
                        progressState.gpsFiles++;
                    }
                }
                updateBrowserUploadPhase(progress, 'preparing', i18n('admin.browser_upload.prepared_count', 'Prepared {count} of {total} image(s) in the browser.', {count: completed, total}));
                renderBrowserProgressMetrics(progress, progressState);
                appendUploadProgressLog(progress, i18n('admin.browser_upload.log_prepared_image', 'Prepared {current}/{total}: {name}, source {source}, package {packageSize}.', {current: completed, total, name: String(item.originalName || ''), source: formatFileSize(item.originalSize || 0), packageSize: formatFileSize(prepared.itemBytes || 0)}));
            });
            updateBrowserUploadPhase(progress, 'preparing', i18n('admin.browser_upload.packaging', 'Packaging prepared images into upload ZIP batches...'));
            appendUploadProgressLog(progress, i18n('admin.browser_upload.log_packaging_started', 'All images are prepared. Building upload ZIP files now.'));
            const batches = await batcher.finish();
            throwIfUploadStreamAborted(signal);
            if (batches.length === 0 && largeImageSourceEntries.length === 0) {
                throw new Error(i18n('admin.browser_upload.strict_empty_batches', 'Browser-side processing produced no upload batches. No files were uploaded; the server-side fallback was not started.'));
            }
            // Keep the existing prepared session and exact ZIP blobs for an explicit
            // retry. Never generate a second session after an uncertain batch response.
            operation.prepared = {files, processingConfig, progressState, uploadSessionId, batcher, batches, largeImageSourceEntries, serverSideStarted: false};
        } else if (!operation.prepared) {
            operation.prepared = {files, processingConfig, progressState, uploadSessionId, batcher: null,
                batches: [], largeImageSourceEntries, serverSideStarted: false};
        }
        const batches = operation.prepared?.batches || [];
        progressState.totalBatches = batches.length;
        progressState.totalZipBytes = batches.reduce((sum, batch) => sum + Number(batch.blob?.size || 0), 0);
        renderBrowserProgressMetrics(progress, progressState);
        appendUploadProgressLog(progress, i18n('admin.browser_upload.log_packaging_finished', 'Created {count} ZIP upload file(s), total {bytes}.', {count: batches.length, bytes: formatFileSize(progressState.totalZipBytes)}));

        let gallerySeed = null;
        let galleryId = selectedBrowserGalleryId(form);
        throwIfUploadStreamAborted(signal);
        if (!galleryId) {
            updateBrowserUploadPhase(progress, 'confirming', i18n('admin.browser_upload.creating_gallery', 'Creating gallery before uploading prepared batches...'));
            appendUploadProgressLog(progress, i18n('admin.browser_upload.log_creating_gallery', 'Creating target gallery before uploading ZIP files.'));
            assertAdminOperationCurrent(operation);
            serverSideStarted = true;
            operation.prepared.serverSideStarted = true;
            gallerySeed = await createGalleryForBrowserUpload(form, operation);
            galleryId = Number(gallerySeed.gallery_id || 0);
            appendServerUploadEvents(progress, gallerySeed.upload_events || []);
            if (!galleryId) {
                throw new Error(i18n('admin.browser_upload.gallery_create_failed', 'The gallery was created, but no gallery id was returned.'));
            }
        }

        const aggregate = emptyBrowserAggregate(gallerySeed, galleryId, batches.length);
        for (const {file, sourceIndex} of largeImageSourceEntries) {
            assertAdminOperationCurrent(operation);
            serverSideStarted = true;
            operation.prepared.serverSideStarted = true;
            const originalOptions = {
                kind: 'image', galleryId, sourceIndex, uploadSessionId,
                occurrenceIndex: sourceIndex,
                createThumbnails: prepareThumbnails,
                progress,
                onProgress: state => updateLargeOriginalProgress(progress, file, state),
            };
            let result;
            try { result = await uploadLargeOriginal(form, file, originalOptions, operation); }
            catch (error) {
                if (error?.definitive) discardDefinitiveLargeOriginal(file, originalOptions, operation);
                throw error;
            }
            mergeBrowserResult(aggregate, result);
            const occurrenceKey = 'image:' + sourceIndex;
            if (!operation.confirmedOriginals.has(occurrenceKey)) {
                operation.confirmedOriginals.set(occurrenceKey, file);
                progressState.preparedFiles++;
                progressState.preparedOriginalBytes += file.size;
                progressState.uploadedFiles += Number(result.uploaded || 0);
                renderBrowserProgressMetrics(progress, progressState);
            }
        }
        for (let index = 0; index < batches.length; index++) {
            throwIfUploadStreamAborted(signal);
            const batch = batches[index];
            const uploadedBeforeBatch = progressState.uploadedZipBytes;
            progressState.currentBatchIndex = index + 1;
            progressState.currentBatchBytes = Number(batch.blob?.size || 0);
            progressState.currentBatchUploadedBytes = 0;
            progressState.currentBatchStatus = 'sending';
            updateBrowserUploadPhase(progress, 'transferring', i18n('admin.browser_upload.uploading_batch', 'Uploading prepared ZIP batch {current} of {total}...', {current: index + 1, total: batches.length}));
            renderBrowserProgressMetrics(progress, progressState);
            appendUploadProgressLog(progress, i18n('admin.browser_upload.log_uploading_batch', 'Uploading ZIP {current}/{total}: {count} image(s), {bytes}.', {current: index + 1, total: batches.length, count: batch.itemCount || 0, bytes: formatFileSize(batch.blob?.size || 0)}));
            assertAdminOperationCurrent(operation);
            serverSideStarted = true;
            operation.prepared.serverSideStarted = true;
            operation.unresolved = true;
            const result = await uploadPreparedBatchWithRetry(form, processingConfig, galleryId, uploadSessionId, batch, index, batches.length, prepareThumbnails, (event) => {
                const previousStatus = progressState.currentBatchStatus;
                progressState.currentBatchStatus = event.lengthComputable && event.total > 0 && event.loaded >= event.total ? 'awaiting_ack' : 'sending';
                if (progress.hasAttribute?.('data-mounted-browser-upload-progress')
                    && previousStatus !== progressState.currentBatchStatus) {
                    const awaiting = progressState.currentBatchStatus === 'awaiting_ack';
                    updateBrowserUploadPhase(progress, awaiting ? 'confirming' : 'transferring',
                        uploadStatus(progress, progressState.currentBatchStatus));
                }
                if (event.lengthComputable && event.total > 0) {
                    const ratio = Math.max(0, Math.min(1, event.loaded / event.total));
                    progressState.currentBatchUploadedBytes = Math.round(Number(batch.blob?.size || 0) * ratio);
                }
                renderBrowserProgressMetrics(progress, progressState);
            }, {
                signal,
                onRetry: (attempt, total) => reportBrowserUploadRetry(progress, progressState, attempt, total),
            }).catch((error) => {
                progressState.currentBatchStatus = 'failed';
                renderBrowserProgressMetrics(progress, progressState);
                throw error;
            });
            if (index >= progressState.uploadedBatches) {
                progressState.uploadedBatches++;
                progressState.uploadedFiles += Number(result.uploaded || 0);
                progressState.uploadedZipBytes = uploadedBeforeBatch + Number(batch.blob?.size || 0);
            }
            progressState.currentBatchUploadedBytes = Number(batch.blob?.size || 0);
            progressState.currentBatchStatus = 'acknowledged';
            renderBrowserProgressMetrics(progress, progressState);
            appendServerUploadEvents(progress, result.upload_events || []);
            appendUploadProgressLog(progress, i18n('admin.browser_upload.log_batch_finished', 'Finished ZIP {current}/{total}: {uploaded} image(s), {thumbs} prepared thumbnail file(s).', {current: index + 1, total: batches.length, uploaded: Number(result.uploaded || 0), thumbs: Number(result.thumbnails || 0)}));
            mergeBrowserResult(aggregate, result);
            await batch.cleanup();
        }
        if (batcher && typeof batcher.cleanupPrepared === 'function') {
            await batcher.cleanupPrepared();
        }
        updateBrowserUploadPhase(progress, 'confirming', i18n('admin.browser_upload.finishing', 'Finishing browser-prepared upload...'));
        aggregate.total_files = files.length;
        aggregate.redirect_url = appendUploadResultParams(aggregate.redirect_url || window.location.href, aggregate.uploaded, aggregate.scanned, aggregate.thumbnails, aggregate.thumbnail_failed);
        aggregate.fallback = {...(aggregate.fallback || {}), redirect_url: aggregate.redirect_url};
        if (aggregate.created_gallery && aggregate.gallery_id > 0) {
            aggregate.mutation = {
                type: 'gallery.create_with_upload',
                entity: 'gallery',
                action: 'create',
                entity_ids: [aggregate.gallery_id],
            };
        } else if (aggregate.mutation && typeof aggregate.mutation === 'object') {
            aggregate.mutation = {
                ...aggregate.mutation,
                entity_ids: aggregate.image_ids.slice(),
            };
        }
        if (hasAttachments) {
            // Photo batches have already been acknowledged and their temporary
            // packages cleaned. A PDF retry must reuse that response, not replay
            // the retired photo packages or create another photo upload.
            operation.prepared.acknowledgedPhotoResult = aggregate;
            return await uploadSelectedGalleryAttachments(
                form, progress, pdfFiles, musicFiles, operation, aggregate
            );
        }
        return aggregate;
    } catch (error) {
        if (batcher && !serverSideStarted) {
            await batcher.abort();
            operation.prepared = null;
        }
        if (!serverSideStarted && ['QuotaExceededError', 'InvalidStateError', 'SecurityError', 'UnknownError'].includes(error?.name)) {
            throw new Error(i18n('admin.icloud.storage_failed'));
        }
        if (!serverSideStarted && !archiveSelected) {
            const reason = error instanceof Error ? error.message : String(error || 'preparation_failed');
            throw new Error(i18n('admin.browser_upload.strict_preparation_failed', 'Browser-side preparation failed before anything was written to the server. No server-side fallback was started. Details: {error}', {error: reason}));
        }
        throw error;
    }
}

/**
 * Return a readable strict-mode failure for a missing browser capability.
 *
 * Browser-side processing is an explicit checkbox choice. When selected files
 * cannot use that path, fail before persistence instead of silently changing the
 * thumbnail-processing location to PHP.
 *
 * @param {string} reason Capability reason identifier.
 * @return {string} Browser-visible failure message.
 */
function browserUploadStrictCapabilityMessage(reason) {
    const detail = {
        missing_core_browser_api: 'Required browser APIs are unavailable.',
        missing_indexeddb: 'IndexedDB is unavailable.',
        missing_canvas_worker_api: 'OffscreenCanvas or createImageBitmap is unavailable.',
        unsupported_file_type: 'At least one selected file type cannot be prepared in the browser.',
        single_file_larger_than_upload_limit: 'At least one selected file is larger than the server can accept in one prepared batch.',
    }[String(reason || '')] || 'Browser capability validation failed.';
    return i18n('admin.browser_upload.strict_capability_failed', 'Browser-side processing cannot be used for this upload. No files were uploaded and the server-side fallback was not started. {reason} Uncheck browser-side processing to use the server path instead.', {reason: detail});
}

/**
 * Read JSON configuration emitted by PHP near the browser-side preparation checkbox.
 *
 * @param {HTMLFormElement} form Upload form.
 * @return {Record<string, *>} Normalized browser configuration.
 */
function browserUploadConfig(form) {
    const toggle = form.querySelector('[data-browser-upload-toggle]');
    let parsed = {};
    if (toggle instanceof HTMLInputElement) {
        try {
            parsed = JSON.parse(toggle.dataset.browserUploadConfig || '{}');
        } catch (error) {
            parsed = {};
        }
    }
    const hardCap = clampInteger(parsed.hard_worker_cap, 32, 1, 32);
    const maxWorkers = clampInteger(parsed.max_worker_count, hardCap, 1, hardCap);
    const workerCount = clampInteger(parsed.worker_count, 8, 1, maxWorkers);
    const uploadLimitBytes = clampInteger(parsed.upload_limit_bytes, 8 * 1024 * 1024, 1, Number.MAX_SAFE_INTEGER);
    const batchTargetBytes = clampInteger(parsed.batch_target_bytes, Math.floor(uploadLimitBytes * 0.8), 1, uploadLimitBytes);
    const maxItemsPerBatch = clampInteger(parsed.max_items_per_batch, 8, 1, 64);
    const formats = Array.isArray(parsed.thumbnail_formats) ? parsed.thumbnail_formats.filter((format) => ['jpg', 'webp'].includes(String(format))) : ['webp'];
    const sizes = Array.isArray(parsed.thumbnail_sizes) ? parsed.thumbnail_sizes.map((size) => Number(size)).filter((size) => Number.isInteger(size) && size > 0) : [300, 600, 800, 960, 1280, 1600];
    return {
        enabled: Boolean(parsed.enabled),
        endpoint: String(parsed.endpoint || ''),
        originalRequestBytes: clampInteger(parsed.original_request_bytes, uploadLimitBytes, 1, Number.MAX_SAFE_INTEGER),
        fragmentBytes: clampInteger(parsed.fragment_bytes, batchTargetBytes, 1, Number.MAX_SAFE_INTEGER),
        originalSessionEpoch: clampInteger(parsed.original_session_epoch, 0, 0, Number.MAX_SAFE_INTEGER),
        pdfOriginalMaxBytes: clampInteger(parsed.pdf_original_max_bytes, Number.MAX_SAFE_INTEGER, 1, Number.MAX_SAFE_INTEGER),
        imageOriginalMaxBytes: clampInteger(parsed.image_original_max_bytes, uploadLimitBytes, 1, Number.MAX_SAFE_INTEGER),
        musicOriginalMaxBytes: clampInteger(parsed.music_original_max_bytes, Number.MAX_SAFE_INTEGER, 1, Number.MAX_SAFE_INTEGER),
        workerCount,
        maxWorkers,
        hardCap,
        uploadLimitBytes,
        batchTargetBytes,
        maxItemsPerBatch,
        thumbnailFormats: formats.length ? formats : ['webp'],
        thumbnailSizes: sizes.length ? sizes : [300, 600, 800, 960, 1280, 1600],
        jpegQuality: clampQuality(parsed.jpeg_quality, 82),
        webpQuality: clampQuality(parsed.webp_quality, 82),
        supportedMimeTypes: Array.isArray(parsed.supported_mime_types) ? parsed.supported_mime_types.map(String) : ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
    };
}

/** Reject original sources above server logical limits before gallery creation or staging.
 * @param {ReturnType<typeof browserUploadConfig>} config Effective browser/server policy.
 * @param {File[]} images Selected image originals.
 * @param {File[]} pdfs Selected PDF originals.
 * @param {File[]} music Selected audio originals.
 * @returns {void} Throws a localized admission error before any request starts.
 */
function validateOriginalSelection(config, images, pdfs, music) {
    const oversized = [
        ...images.filter(file => !isBrowserUploadZipFile(file) && file.size > config.imageOriginalMaxBytes),
        ...pdfs.filter(file => file.size > config.pdfOriginalMaxBytes),
        ...music.filter(file => file.size > config.musicOriginalMaxBytes),
    ];
    if (oversized.length) {
        throw new Error(i18n('browser_upload.original_size', 'One or more selected originals exceed the configured maximum file size. No upload was started.'));
    }
}

/** Validate every selected PDF header before gallery creation or upload staging.
 * @param {File[]} files Selected PDF source files.
 * @returns {Promise<void>} Resolves for readable PDF headers; otherwise rejects before requests.
 */
async function validateSelectedPdfSources(files) {
    for (const file of files) {
        if (!(file instanceof File) || file.size < 8) {
            throw new Error(i18n('browser_upload.original_invalid', 'Choose a readable PDF file and try again.'));
        }
        const header = await file.slice(0, Math.min(1024, file.size)).text();
        if (!/%PDF-[0-9]\.[0-9]/.test(header)) {
            throw new Error(i18n('browser_upload.original_invalid', 'Choose a readable PDF file and try again.'));
        }
    }
}

/** Expose the existing effective per-image limit to the ZIP File-stream adapter without a second policy owner.
 * @param {HTMLFormElement} form Existing protected upload form.
 * @returns {{uploadLimitBytes:number}} Existing server-aligned image admission limit.
 */
export function browserArchiveUploadConfig(form) {
    return {uploadLimitBytes: browserUploadConfig(form).uploadLimitBytes};
}

/**
 * Clamp an integer value.
 *
 * @param {unknown} value Input value.
 * @param {number} fallback Fallback value.
 * @param {number} minimum Minimum value.
 * @param {number} maximum Maximum value.
 * @return {number} Clamped integer.
 */
function clampInteger(value, fallback, minimum, maximum) {
    const parsed = Number.parseInt(String(value), 10);
    const number = Number.isFinite(parsed) ? parsed : fallback;
    return Math.max(minimum, Math.min(maximum, number));
}

/**
 * Normalize image export quality from a 0 to 100 PHP setting.
 *
 * @param {unknown} value Input value.
 * @param {number} fallback Fallback percentage.
 * @return {number} Canvas quality from 0.1 to 0.95.
 */
function clampQuality(value, fallback) {
    const parsed = Number.parseFloat(String(value));
    const percent = Number.isFinite(parsed) ? parsed : fallback;
    return Math.max(0.1, Math.min(0.95, percent / 100));
}


/**
 * Return a readable byte count for upload progress text.
 *
 * @param {number|string|null|undefined} value Byte count or numeric scalar; absent values display zero bytes.
 * @return {string} Human-readable byte count.
 */
export function formatFileSize(value) {
    const bytes = Math.max(0, Number(value || 0));
    if (bytes < 1024) {
        return `${Math.round(bytes)} B`;
    }
    const units = ['KB', 'MB', 'GB', 'TB'];
    let number = bytes / 1024;
    let unitIndex = 0;
    while (number >= 1024 && unitIndex < units.length - 1) {
        number /= 1024;
        unitIndex++;
    }
    const digits = number >= 100 || unitIndex === 0 ? 0 : 1;
    return `${number.toFixed(digits)} ${units[unitIndex]}`;
}

/**
 * Build the mutable progress state used by the browser upload UI.
 *
 * @param {File[]} files Selected source files.
 * @return {Record<string, number|string>} Progress state.
 */
function createBrowserProgressState(files) {
    return {
        totalFiles: files.length,
        totalOriginalBytes: files.reduce((sum, file) => sum + Number(file.size || 0), 0),
        preparedFiles: 0,
        preparedOriginalBytes: 0,
        preparedPackageBytes: 0,
        exifFiles: 0,
        gpsFiles: 0,
        exifObservedFiles: 0,
        totalBatches: 0,
        totalZipBytes: 0,
        preparedZipBytes: 0,
        uploadedBatches: 0,
        uploadedFiles: 0,
        uploadedZipBytes: 0,
        currentBatchIndex: 0,
        currentBatchBytes: 0,
        currentBatchUploadedBytes: 0,
        currentBatchStatus: '',
    };
}

/**
 * Project preparation, transfer and server acknowledgment into fixed metric rows.
 *
 * @param {{preparedFiles:number,totalFiles:number,displayTotalFiles?:number,uploadedFiles:number,preparedOriginalBytes:number,totalOriginalBytes:number,displayTotalOriginalBytes?:number,preparedPackageBytes:number,uploadedBatches:number,totalBatches:number,uploadedZipBytes:number,totalZipBytes:number,currentBatchIndex:number,currentBatchBytes:number,currentBatchUploadedBytes:number,currentBatchStatus?:string,exifFiles:number,gpsFiles:number,exifObservedFiles:number}} state Progress state and observed metadata counts.
 * @param {HTMLElement} progress Existing progress surface used to resolve the active language.
 * @return {Array<{id:string,label:string,value:string,status?:string,current?:number,total?:number}>} Ordered meter and metadata rows with labels and absolute values.
 */
function browserProgressMetrics(state, progress) {
    const totalFiles = Number(state.displayTotalFiles ?? state.totalFiles);
    const totalOriginalBytes = Number(state.displayTotalOriginalBytes ?? state.totalOriginalBytes);
    const transferredZipBytes = state.uploadedZipBytes + currentAttemptBytes(state);
    const currentZipLabel = state.currentBatchIndex > 0
        ? `${uploadMetricLabel(progress, 'zip_current', 'Current ZIP')} ${state.currentBatchIndex}`
        : uploadMetricLabel(progress, 'zip_current', 'Current ZIP');
    return [
        {id: 'prepared', label: uploadMetricLabel(progress, 'prepared', 'Photos prepared'), value: countValue(state.preparedFiles, totalFiles), current: state.preparedFiles, total: totalFiles},
        {id: 'uploaded', label: uploadMetricLabel(progress, 'uploaded', 'Photos stored'), value: countValue(state.uploadedFiles, totalFiles), current: state.uploadedFiles, total: totalFiles},
        {id: 'originals', label: uploadMetricLabel(progress, 'originals', 'Originals prepared'), value: byteValue(state.preparedOriginalBytes, totalOriginalBytes), current: state.preparedOriginalBytes, total: totalOriginalBytes},
        {id: 'batches', label: uploadMetricLabel(progress, 'batches', 'ZIP batches confirmed'), value: countValue(state.uploadedBatches, state.totalBatches), current: state.uploadedBatches, total: state.totalBatches},
        {id: 'zip-total', label: uploadMetricLabel(progress, 'zip_total', 'ZIP data transferred'), value: byteValue(transferredZipBytes, state.totalZipBytes), current: transferredZipBytes, total: state.totalZipBytes},
        {id: 'zip-current', label: currentZipLabel, value: state.currentBatchIndex > 0 ? byteValue(state.currentBatchUploadedBytes, state.currentBatchBytes) : '—', status: state.currentBatchIndex > 0 ? uploadStatus(progress, state.currentBatchStatus) : '', current: state.currentBatchUploadedBytes, total: state.currentBatchBytes},
        {id: 'exif', label: uploadMetricLabel(progress, 'exif', 'EXIF detected'), value: Number(state.exifObservedFiles) > 0 ? `${state.exifFiles} / ${state.exifObservedFiles} ${uploadMetricLabel(progress, 'jpeg_files', 'JPEGs')}` : uploadMetricLabel(progress, 'not_observed', '—')},
        {id: 'gps', label: uploadMetricLabel(progress, 'gps', 'GPS detected'), value: Number(state.exifObservedFiles) > 0 ? `${state.gpsFiles} / ${state.exifObservedFiles} ${uploadMetricLabel(progress, 'jpeg_files', 'JPEGs')}` : uploadMetricLabel(progress, 'not_observed', '—')},
        {id: 'package', label: uploadMetricLabel(progress, 'package', 'Prepared package'), value: formatFileSize(state.preparedPackageBytes)},
    ];
}

/**
 * Format a count whose denominator may not be known for streamed sources.
 * @param {number} current Observed completed count.
 * @param {number} total Known total, or zero when unknown.
 * @returns {string} Stable count text with an explicit unknown denominator.
 */
function countValue(current, total) {
    return total > 0 ? `${current}/${total}` : `${current}/?`;
}

/**
 * Format byte progress while preserving an unknown total.
 * @param {number} current Observed bytes.
 * @param {number} total Known total bytes, or zero when unknown.
 * @returns {string} Human-readable byte progress.
 */
function byteValue(current, total) {
    return total > 0 ? `${formatFileSize(current)} / ${formatFileSize(total)}` : `${formatFileSize(current)} / ?`;
}

/**
 * Return only current-attempt bytes that are not already part of an acknowledged batch.
 * @param {Record<string, number|string>} state Current upload progress counters.
 * @returns {number} Live attempt bytes, excluding ACKed replays and finished batches.
 */
function currentAttemptBytes(state) {
    if (state.currentBatchStatus === 'acknowledged'
        || Number(state.currentBatchIndex) <= Number(state.uploadedBatches)) {
        return 0;
    }
    return Math.max(0, Number(state.currentBatchUploadedBytes || 0));
}

/**
 * Return a translated upload status label.
 * @param {HTMLElement} progress Existing scoped progress container for translated labels.
 * @param {'sending'|'awaiting_ack'|'acknowledged'|'retrying'|'failed'} state Status key.
 * @returns {string} Localized visible status text.
 */
function uploadStatus(progress, state) {
    const messages = {
        sending: ['admin.browser_upload.status_sending', 'Sending'],
        awaiting_ack: ['admin.browser_upload.status_awaiting_ack', 'Waiting for server'],
        acknowledged: ['admin.browser_upload.status_acknowledged', 'Server confirmed'],
        retrying: ['admin.operations.working', 'Working...'],
        failed: ['admin.browser_upload.status_failed', 'Failed'],
    };
    const [key, fallback] = messages[state];
    return i18nForElement(progress, key, fallback);
}

/**
 * Return one translated compact upload metric label.
 * @param {HTMLElement} progress Existing scoped progress container for translated labels.
 * @param {'prepared'|'uploaded'|'originals'|'batches'|'zip_total'|'zip_current'|'exif'|'gps'|'jpeg_files'|'not_observed'|'package'} key Metric label key.
 * @param {string} fallback English fallback label.
 * @param {Record<string, number|string>} [parameters={}] Optional translated placeholders.
 * @returns {string} Localized visible metric label.
 */
function uploadMetricLabel(progress, key, fallback, parameters = {}) {
    return i18nForElement(progress, `admin.browser_upload.metric_${key}`, fallback, parameters);
}

/**
 * Record the mounted browser route for its scoped transport and recovery behavior.
 * @param {HTMLElement} progress Existing shared progress surface.
 * @param {boolean} enabled Whether this submission uses mounted browser upload.
 * @returns {void} Resets detailed counters only when the upload route changes.
 */
export function configureBrowserUploadProgress(progress, enabled) {
    const current = progress.hasAttribute('data-mounted-browser-upload-progress');
    if (current === enabled) return;
    progress.toggleAttribute('data-mounted-browser-upload-progress', enabled);
    const metrics = progress.querySelector('[data-upload-progress-metrics]');
    metrics.replaceChildren();
    metrics.hidden = true;
}

/**
 * Present the current upload phase alongside the measured file and byte counters.
 * @param {HTMLElement} progress Existing upload progress surface.
 * @param {'preparing'|'transferring'|'confirming'|'complete'|'retrying'|'failed'|'waiting'} state Current upload phase.
 * @param {string} label Localized message that describes the phase.
 * @param {boolean} [warning=false] Whether acknowledged completion included derivative failures.
 * @returns {void} Publishes a phase update and leaves measurable counts in the detailed metrics.
 */
export function updateBrowserUploadPhase(progress, state, label, warning = false) {
    const feedbackState = {
        preparing: 'working', transferring: 'working', confirming: 'waiting',
        complete: warning ? 'warning' : 'success', retrying: 'recovering',
        failed: 'error', waiting: 'uncertain',
    };
    updateBasicProgress(progress, state === 'complete' ? 100 : null, label, state, feedbackState[state]);
}

/**
 * Publish the wait before a scheduled retry without changing retry policy.
 * @param {HTMLElement} progress Existing upload progress surface.
 * @param {Record<string, number|string|boolean>} state Current browser upload counters.
 * @param {number} attempt Next attempt number.
 * @param {number} total Total permitted attempts.
 * @returns {void} Reports retry delay and lets the next transport event resume the phase.
 */
function reportBrowserUploadRetry(progress, state, attempt, total) {
    if (!progress.hasAttribute?.('data-mounted-browser-upload-progress')) return;
    state.currentBatchStatus = 'retrying';
    updateBrowserUploadPhase(progress, 'retrying', i18nForElement(progress,
        'admin.gallery_migration.retrying_package', 'Retrying ZIP package, attempt {attempt}/{total}.',
        {attempt, total}));
}

/**
 * Update compact browser-upload metrics in place using native progress elements.
 * @param {HTMLElement} progress Existing upload progress surface.
 * @param {Record<string, number|string|boolean>} state Current browser upload counters.
 * @returns {void} Updates stable metric rows without replacing their container.
 */
function renderBrowserProgressMetrics(progress, state) {
    const root = progress.querySelector('[data-upload-progress-metrics]');
    if (!(root instanceof HTMLElement)) return;
    const mounted = progress.hasAttribute?.('data-mounted-browser-upload-progress');
    const metrics = browserProgressMetrics(state, progress);
    root.hidden = false;
    let grid = root.querySelector('[data-upload-progress-grid]');
    if (!(grid instanceof HTMLElement)) {
        grid = document.createElement('span');
        grid.className = 'upload-progress-metrics--compact';
        grid.dataset.uploadProgressGrid = '';
        root.replaceChildren(grid);
    }
    metrics.forEach((metric) => {
        let row = grid.querySelector(`[data-upload-metric="${metric.id}"]`);
        if (!(row instanceof HTMLElement)) {
            row = document.createElement('span');
            row.dataset.uploadMetric = metric.id;
            row.className = 'upload-progress-metric';
            if (['exif', 'gps', 'package'].includes(metric.id)) {
                let footer = grid.querySelector('[data-upload-metadata-summary]');
                if (!(footer instanceof HTMLElement)) {
                    footer = document.createElement('span');
                    footer.className = 'upload-progress-metadata-summary';
                    footer.dataset.uploadMetadataSummary = '';
                    grid.append(footer);
                }
                footer.append(row);
            } else {
                grid.append(row);
            }
            const label = document.createElement('span');
            label.dataset.uploadMetricLabel = '';
            label.className = 'upload-progress-metric-label';
            const value = document.createElement('span');
            value.dataset.uploadMetricValue = '';
            value.className = 'upload-progress-metric-value';
            row.append(label, value);
            if (metric.id === 'zip-current') {
                const status = document.createElement('span');
                status.className = 'upload-progress-metric-status';
                status.dataset.uploadMetricStatus = '';
                if (!mounted) {
                    status.setAttribute('role', 'status');
                    status.setAttribute('aria-live', 'polite');
                    status.setAttribute('aria-atomic', 'true');
                }
                row.append(status);
            }
            if (['prepared', 'uploaded', 'originals', 'batches', 'zip-total', 'zip-current'].includes(metric.id)) {
                const bar = document.createElement('progress');
                bar.className = 'ui-progress__bar ui-progress__bar--compact';
                row.classList.add('ui-progress');
                bar.dataset.uploadMetricBar = '';
                bar.setAttribute('aria-label', metric.label);
                row.append(bar);
            }
        }
        const label = row.querySelector('[data-upload-metric-label]');
        const value = row.querySelector('[data-upload-metric-value]');
        if (label.textContent !== metric.label) label.textContent = metric.label;
        if (value.textContent !== metric.value) value.textContent = metric.value;
        const status = row.querySelector('[data-upload-metric-status]');
        if (status instanceof HTMLElement && status.textContent !== metric.status) status.textContent = metric.status;
        const bar = row.querySelector('[data-upload-metric-bar]');
        if (bar instanceof HTMLProgressElement) {
            const known = Number(metric.total) > 0;
            if (known) {
                const current = Math.max(0, Math.min(Number(metric.total), Number(metric.current)));
                if (bar.max !== Number(metric.total)) bar.max = Number(metric.total);
                if (!bar.hasAttribute('value') || bar.value !== current) bar.value = current;
                const complete = current >= Number(metric.total)
                    && (metric.id !== 'zip-current' || state.currentBatchStatus === 'acknowledged');
                const nextState = complete ? 'complete' : (current > 0 ? 'active' : 'pending');
                if (row.dataset.metricState !== nextState) row.dataset.metricState = nextState;
                row.dataset.uiState = complete ? 'complete' : (current > 0 ? 'transferring' : 'ready');
            } else {
                if (bar.hasAttribute('value')) bar.removeAttribute('value');
                if (row.dataset.metricState !== 'unknown') row.dataset.metricState = 'unknown';
                row.dataset.uiState = 'preparing';
            }
            if (metric.id === 'zip-current') {
                if (state.currentBatchStatus === 'awaiting_ack') row.dataset.uiState = 'confirming';
                if (state.currentBatchStatus === 'failed') row.dataset.uiState = 'failed';
            }
            const labelText = metric.label;
            if (bar.getAttribute('aria-label') !== labelText) bar.setAttribute('aria-label', labelText);
            if (bar.getAttribute('aria-valuetext') !== metric.value) bar.setAttribute('aria-valuetext', metric.value);
        }
    });
}

/**
 * Append server-reported upload events to the rolling progress log.
 *
 * @param {HTMLElement} progress Progress container.
 * @param {Array<{message?:string,elapsed_ms?:number}>} events Server-reported upload log entries.
 * @returns {void} Appends each non-empty event message to the progress log.
 */
function appendServerUploadEvents(progress, events) {
    if (!Array.isArray(events)) {
        return;
    }
    events.forEach((event) => {
        const message = String(event.message || '').trim();
        if (message === '') {
            return;
        }
        const elapsed = Number(event.elapsed_ms || 0);
        appendUploadProgressLog(progress, elapsed > 0 ? `Server: ${message} (${elapsed} ms)` : `Server: ${message}`);
    });
}

/**
 * Return selected photo/ZIP sources while excluding PDF and audio attachments.
 *
 * @param {HTMLFormElement} form Upload form.
 * @return {File[]} Selected photo sources in upload order.
 */
function selectedBrowserUploadFiles(form) {
    const input = form.querySelector('input[type="file"][name="images[]"]');
    if (!(input instanceof HTMLInputElement) || !input.files) {
        return [];
    }
    const files = Array.from(input.files).filter(file => file instanceof File
        && !isBrowserUploadPdfFile(file) && !isBrowserUploadAudioFile(file));
    // Only the #118 drawer exposes explicit move controls. Honour their native
    // FileList order without changing the historical folder-order upload pages.
    return form.querySelector('[data-gallery-upload-preview]')
        ? files : files.sort(compareUploadFilesByDefaultFolderOrder);
}

/**
 * Return music originals from the ordinary shared file chooser in queue order.
 * @param {HTMLFormElement} form Existing-gallery upload form.
 * @returns {File[]} Original audio occurrences, excluded from image decoding.
 */
function selectedBrowserUploadMusicFiles(form) {
    const input = form.querySelector('input[type="file"][name="images[]"]');
    return input instanceof HTMLInputElement && input.files
        ? Array.from(input.files).filter(file => file instanceof File
            && isBrowserUploadAudioFile(file)) : [];
}

/**
 * Complete ordered PDF and music stages after acknowledged ordinary image work.
 * @param {HTMLFormElement} form Existing-gallery upload form with attachment endpoints.
 * @param {HTMLElement} progress Existing progress surface.
 * @param {File[]} pdfFiles Original PDF occurrences.
 * @param {File[]} musicFiles Original music occurrences.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} operation Frozen retry owner.
 * @param {import('./admin-side-panel.js').AdminPanelResponse|null} baseResult
 *     Acknowledged photos, or null for attachment-only work.
 * @returns {Promise<import('./admin-side-panel.js').AdminPanelResponse>}
 *     Canonical aggregate preserving every acknowledged stage.
 */
async function uploadSelectedGalleryAttachments(
    form, progress, pdfFiles, musicFiles, operation, baseResult
) {
    operation.confirmedOriginals ||= new Map();
    if (Number(baseResult?.uploaded || 0) > 0) {
        selectedBrowserUploadFiles(form).forEach((file, index) => {
            operation.confirmedOriginals.set('image:' + index, file);
        });
    }
    let result = baseResult;
    const galleryId = Number(baseResult?.gallery_id || selectedBrowserGalleryId(form));
    if (pdfFiles.length) {
        result = await uploadSelectedGalleryPdfFiles(
            form, progress, pdfFiles, operation, galleryId, result
        );
    }
    if (musicFiles.length) result = await uploadGalleryMusicFiles(form, musicFiles,
        galleryId, operation, result, progress,
        state => updateLargeOriginalProgress(progress, musicFiles[Number(state.occurrenceIndex || 0)] || musicFiles[0], state));
    return result;
}

/**
 * Return PDF documents from the shared chooser and dedicated existing-gallery picker.
 * @param {HTMLFormElement} form Existing-gallery upload form.
 * @returns {File[]} PDF originals in shared-queue order followed by dedicated-picker order.
 */
function selectedBrowserUploadPdfFiles(form) {
    const imageInput = form.querySelector('input[type="file"][name="images[]"]');
    const pdfInput = form.querySelector('input[type="file"][name="pdf_files[]"][data-gallery-upload-pdf-input]');
    const fromImageQueue = imageInput instanceof HTMLInputElement && imageInput.files
        ? Array.from(imageInput.files).filter((file) => file instanceof File && isBrowserUploadPdfFile(file))
        : [];
    const fromDedicatedPicker = pdfInput instanceof HTMLInputElement && pdfInput.files
        ? Array.from(pdfInput.files).filter((file) => file instanceof File && isBrowserUploadPdfFile(file))
        : [];
    return [...fromImageQueue, ...fromDedicatedPicker];
}

/**
 * Recognize PDF originals without treating them as image-worker inputs.
 * @param {File} file Original selected source.
 * @returns {boolean} True for a PDF MIME or filename.
 */
function isBrowserUploadPdfFile(file) {
    return String(file?.type || '').toLowerCase() === 'application/pdf' || /\.pdf$/i.test(String(file?.name || ''));
}

/**
 * Attach selected PDFs and pass only an explicitly checked conversion choice to the shared workflow.
 * The ordinary image queue has already completed when a base result is supplied,
 * so append mode places all converted pages after the newly uploaded photos.
 * @param {HTMLFormElement} form Existing-gallery upload form and CSRF source.
 * @param {HTMLElement} progress Existing gallery upload progress surface.
 * @param {File[]} files Selected PDF originals in picker order.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} operation Existing upload operation owning retries.
 * @param {number} galleryId Destination gallery ID, including an acknowledged create result.
 * @param {import('./admin-side-panel.js').AdminPanelResponse|null} baseResult
 *     Acknowledged photo aggregate, or null for PDF-only submissions.
 * @returns {Promise<import('./admin-side-panel.js').AdminPanelResponse & {
 *     pdf_documents_uploaded:number,pdf_document_ids:string[],
 *     mutation_envelopes:import('./admin-side-panel.js').AdminPanelResponse[]}>}
 *     Canonical aggregate with PDF identities and acknowledged envelopes;
 *     clears the separate PDF picker only after success.
 */
async function uploadSelectedGalleryPdfFiles(form, progress, files, operation, galleryId, baseResult) {
    const helper = await import('./admin-pdf-documents.js?v=20261220-stage5-adoption-v1');
    if (typeof helper.uploadGalleryPdfFiles !== 'function') {
        throw new Error(i18n('pdf.upload.helper_unavailable', 'The PDF upload workflow is unavailable. No PDF was attached.'));
    }
    const target = form.querySelector('[name="pdf_target_mode"]');
    const dpi = form.querySelector('[name="pdf_dpi"]');
    const convertPages = form.querySelector('[name="pdf_convert_pages"][data-gallery-upload-pdf-convert]');
    const result = await helper.uploadGalleryPdfFiles(form, progress, files, {
        galleryId,
        targetMode: target instanceof HTMLSelectElement ? target.value : 'child',
        dpi: dpi instanceof HTMLSelectElement ? Number(dpi.value || 150) : 150,
        convertPages: convertPages instanceof HTMLInputElement && convertPages.checked === true,
        operation,
        baseResult,
        onProgress: (state) => {
            if (['preparing', 'uploading', 'finalizing'].includes(String(state.phase || ''))) {
                updateLargeOriginalProgress(progress, files[Number(state.occurrenceIndex || 0)] || files[0], state);
                return;
            }
            const pages = Math.max(0, Number(state.pages || 0));
            const page = Math.max(0, Number(state.page || 0));
            if (progress.hasAttribute?.('data-mounted-browser-upload-progress')
                && ['uploading', 'acknowledged'].includes(state.phase)) return;
            updateBrowserUploadPhase(progress, 'preparing', i18n('pdf.upload.progress', 'PDF conversion: {phase}, page {page} of {pages}.', {phase: String(state.phase || 'working'), page, pages}));
        },
    });
    const pdfInput = form.querySelector('input[type="file"][name="pdf_files[]"][data-gallery-upload-pdf-input]');
    if (Number(result.pdf_documents_uploaded || 0) > 0 && pdfInput instanceof HTMLInputElement) pdfInput.value = '';
    return result;
}

/** Render localized progress for one original-file transfer.
 * @param {HTMLElement} progress Existing shared upload progress surface.
 * @param {File} file Exact source file being transferred.
 * @param {{phase:string,uploadedBytes?:number,totalBytes?:number}} state Transfer phase and source-byte counters.
 * @returns {void} Updates the existing progress component.
 */
function updateLargeOriginalProgress(progress, file, state) {
    const phase = String(state.phase || 'preparing');
    const filename = String(file?.name || 'file');
    let displayPhase = 'preparing';
    let message;
    if (phase === 'uploading') {
        displayPhase = 'transferring';
        message = i18nForElement(progress, 'browser_upload.original_transferring', 'Uploading {filename}: {sent} of {total}.', {
            filename, sent: formatFileSize(Number(state.uploadedBytes || 0)), total: formatFileSize(Number(state.totalBytes || file?.size || 0)),
        });
    } else if (phase === 'finalizing') {
        displayPhase = 'confirming';
        message = i18nForElement(progress, 'browser_upload.original_finalizing', 'Finishing upload of {filename}…', {filename});
    } else {
        message = i18nForElement(progress, 'browser_upload.original_preparing', 'Preparing {filename}…', {filename});
    }
    updateBrowserUploadPhase(progress, displayPhase, message);
}

/** Return whether the current selection contains a user ZIP archive.
 * @param {HTMLFormElement} form Upload form whose selected photo/ZIP files are inspected.
 * @returns {boolean} Whether at least one selected source is a ZIP file.
 */
export function browserUploadZipSelected(form) {
    return selectedBrowserUploadFiles(form).some(isBrowserUploadZipFile);
}

/** Return whether one selected file is a ZIP archive intended for browser import.
 * @param {File} file Selected file to classify.
 * @returns {boolean} Whether the extension or MIME type identifies a ZIP archive.
 */
function isBrowserUploadZipFile(file) {
    const type = String(file?.type || '').toLowerCase();
    return file instanceof File && (/\.zip$/i.test(file.name) || ['application/zip', 'application/x-zip-compressed'].includes(type));
}

/**
 * Compare selected files by the default folder order used by the upload pipeline.
 *
 * Browser FileList ordering can vary by browser, operating system, and selection
 * method. The browser upload path runs files through workers, so the source
 * order must be assigned before threaded preparation starts. Folder-relative
 * paths are preferred when a browser provides them; otherwise filenames are
 * compared with natural numeric ordering.
 *
 * @param {{name:string,webkitRelativePath?:string}} left Selected File or metadata-only archive image name.
 * @param {{name:string,webkitRelativePath?:string}} right Selected File or metadata-only archive image name.
 * @return {number} Sort comparison result.
 */
function compareUploadFilesByDefaultFolderOrder(left, right) {
    const leftKey = uploadFileOrderKey(left);
    const rightKey = uploadFileOrderKey(right);
    const comparison = uploadFileNameCollator().compare(leftKey, rightKey);
    if (comparison !== 0) {
        return comparison;
    }
    return uploadFileNameCollator().compare(String(left.name || ''), String(right.name || ''));
}

/**
 * Return the stable path/name key used for default upload ordering.
 *
 * @param {{name:string,webkitRelativePath?:string}} file Selected File or archive image metadata.
 * @return {string} Folder-relative path when available, otherwise filename.
 */
function uploadFileOrderKey(file) {
    const relativePath = typeof file.webkitRelativePath === 'string' ? file.webkitRelativePath : '';
    const key = relativePath.trim() !== '' ? relativePath : String(file.name || '');
    return key.replace(/\\/g, '/');
}

/**
 * Return a cached natural filename collator.
 *
 * @return {Intl.Collator} Collator used for source file ordering.
 */
function uploadFileNameCollator() {
    if (!uploadFileNameCollator.instance) {
        uploadFileNameCollator.instance = new Intl.Collator(undefined, {
            numeric: true,
            sensitivity: 'base',
        });
    }
    return uploadFileNameCollator.instance;
}

/**
 * Verify whether the browser and selected files can use the browser path.
 *
 * @param {Record<string, unknown>} config Browser capability settings, including endpoint, supported MIME types and upload byte limit.
 * @param {File[]} files Selected files.
 * @return {{ok: boolean, reason: string} } Capability result.
 */
function browserUploadCapability(config, files) {
    if (!config.endpoint || !window.Blob || !window.File || !window.FormData || !window.crypto) {
        return {ok: false, reason: 'missing_core_browser_api'};
    }
    const needsPreparation = files.some(file => isBrowserUploadZipFile(file)
        || Number(file.size) <= Number(config.originalRequestBytes || 0));
    if (needsPreparation && (!window.Worker || !window.TextEncoder)) {
        return {ok: false, reason: 'missing_core_browser_api'};
    }
    if (needsPreparation && !window.indexedDB) {
        return {ok: false, reason: 'missing_indexeddb'};
    }
    if (needsPreparation && (!('OffscreenCanvas' in window) || !('createImageBitmap' in window))) {
        return {ok: false, reason: 'missing_canvas_worker_api'};
    }
    const supportedTypes = new Set(config.supportedMimeTypes || []);
    for (const file of files) {
        if (isBrowserUploadZipFile(file)) continue;
        const type = String(file.type || '').toLowerCase();
        const extension = file.name.split('.').pop()?.toLowerCase() || '';
        const extensionAllowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(extension);
        if (!supportedTypes.has(type) && !extensionAllowed) {
            return {ok: false, reason: 'unsupported_file_type'};
        }
        if (file.size > Number(config.imageOriginalMaxBytes || Number.MAX_SAFE_INTEGER)) {
            return {ok: false, reason: 'single_file_larger_than_upload_limit'};
        }
        if (file.size > Number(config.originalRequestBytes || 0)) continue;
        if (file.size > Number(config.uploadLimitBytes || 0)) {
            return {ok: false, reason: 'single_file_larger_than_upload_limit'};
        }
    }
    return {ok: true, reason: 'ok'};
}

/**
 * Generate a per-run upload session id for server idempotency.
 *
 * @return {string} Session id.
 */
function browserUploadSessionId() {
    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes).map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

/**
 * Describe the original and derivative files returned by the image worker.
 * @typedef {Object} PreparedWorkerImage
 * @property {number} sourceIndex Zero-based worker item identity.
 * @property {string} originalName Selected original filename.
 * @property {string} preparedName Safe output filename.
 * @property {string} originalPath Unique ZIP path of the original.
 * @property {number} originalWidth Decoded width in pixels.
 * @property {number} originalHeight Decoded height in pixels.
 * @property {number} originalDisplayWidth Display width in pixels after decoding orientation.
 * @property {number} originalDisplayHeight Display height in pixels after decoding orientation.
 * @property {number} originalExifOrientation Original EXIF orientation, defaulting to one.
 * @property {string} originalMime Selected MIME type or filename-derived fallback.
 * @property {string} originalDetectedFormat Byte-detected original format.
 * @property {number} originalSize Original byte length.
 * @property {File} originalFile Unmodified selected file reference.
 * @property {{exif_taken_at:string|null, exif_camera_make:string|null,
 *     exif_camera_model:string|null, exif_lens_model:string|null,
 *     exif_focal_length:string|null, exif_aperture:string|null,
 *     exif_exposure_time:string|null, exif_iso:number|null,
 *     gps_lat:number|null, gps_lng:number|null, gps_altitude:number|null,
 *     exif_orientation:number}|null} clientExif Compact JPEG metadata, or null
 *     for unsupported or unreadable metadata.
 * @property {Array<{size:number, format:string, width:number, height:number,
 *     path:string, blob:Blob}>} variants Encoded thumbnail variants with pixel
 *     dimensions and unique ZIP paths.
 */

/**
 * Persist a prepared worker result before resolving the pool.
 * @callback PreparedWorkerImageCallback
 * @param {PreparedWorkerImage} item Original file, decoded metadata and thumbnail variants.
 * @param {number} completed Number of source files decoded so far.
 * @param {number} total Number of selected source files.
 * @returns {Promise<void>} Resolve after the caller has stored the result.
 */

/**
 * Run files through a bounded worker pool.
 *
 * @param {File[]} files Selected files.
 * @param {{workerCount?:number,workerItemIdOffset?:number,thumbnailSizes:number[],thumbnailFormats:string[],jpegQuality:number,webpQuality:number,signal?:AbortSignal|null}} config Decoder settings and cancellation; the item offset keeps streamed PDF thumbnail paths unique.
 * @param {PreparedWorkerImageCallback} onItem Persist each original and derivative result with decoded-file counts.
 * @return {Promise<void>} Result value for the caller.
 */
function processFilesWithWorkerPool(files, config, onItem) {
    const total = files.length;
    const workerCount = Math.max(1, Math.min(Number(config.workerCount || 1), total));
    let nextIndex = 0;
    let completed = 0;
    let rejected = false;
    const workers = [];
    const pendingItemWrites = new Set();

    return new Promise((resolve, reject) => {
        /**
         * Stop workers.
         *
         * Used by browser-side gallery behavior.
         */
        const stopWorkers = () => {
            workers.forEach((worker) => worker.terminate());
            config.signal?.removeEventListener('abort', abort);
        };
        /**
         * Handle reject once.
         *
         * Used by browser-side gallery behavior.
         *
         * @param {Error&{httpStatus?:number,retryable?:boolean}} error Upload failure with optional HTTP status and retry override.
         */
        const rejectOnce = (error) => {
            if (rejected) {
                return;
            }
            rejected = true;
            stopWorkers();
            // Let admitted IndexedDB writes settle before abort cleanup deletes them.
            Promise.allSettled([...pendingItemWrites]).then(() => reject(error instanceof Error ? error : new Error(String(error))));
        };
        const abort = () => rejectOnce(new Error(i18n('admin.icloud.cancelled')));
        if (config.signal?.aborted) { abort(); return; }
        config.signal?.addEventListener('abort', abort, {once: true});
        /**
         * Resolve after every worker result has also reached temporary storage.
         *
         * Used by browser-side gallery behavior.
         */
        const resolveWhenFinished = () => {
            if (!rejected && completed >= total && pendingItemWrites.size === 0) {
                stopWorkers();
                resolve();
            }
        };
        /**
         * Persist one worker result without keeping the worker idle.
         *
         * Used by browser-side gallery behavior.
         *
         * @param {Record<string, *>} item Prepared worker item.
         * @param {number} completedCount Number of images decoded by workers.
         */
        const persistPreparedItem = (item, completedCount) => {
            const writePromise = Promise.resolve()
                .then(() => onItem(item, completedCount, total))
                .catch((error) => {
                    rejectOnce(error);
                })
                .finally(() => {
                    pendingItemWrites.delete(writePromise);
                    resolveWhenFinished();
                });
            pendingItemWrites.add(writePromise);
        };
        /**
         * Handle assign.
         *
         * @param {*} worker Worker value.
         */
        const assign = (worker) => {
            if (rejected) {
                return;
            }
            if (nextIndex >= total) {
                resolveWhenFinished();
                return;
            }
            const index = nextIndex;
            nextIndex++;
            worker.postMessage({
                id: Math.max(0, Number(config.workerItemIdOffset || 0)) + index,
                file: files[index],
                sizes: config.thumbnailSizes,
                formats: config.thumbnailFormats,
                jpegQuality: config.jpegQuality,
                webpQuality: config.webpQuality,
            });
        };

        for (let workerIndex = 0; workerIndex < workerCount; workerIndex++) {
            let worker;
            try {
                worker = new Worker(workerScriptUrl);
            } catch (error) {
                rejectOnce(error);
                return;
            }
            workers.push(worker);
            worker.addEventListener('message', (event) => {
                if (rejected) return;
                const data = event.data || {};
                if (!data.ok) {
                    rejectOnce(new Error(data.error || i18n('admin.browser_upload.worker_failed', 'Browser image preparation worker failed.')));
                    return;
                }
                completed++;
                persistPreparedItem(data.item, completed);
                assign(worker);
            });
            worker.addEventListener('error', (event) => {
                rejectOnce(new Error(event.message || i18n('admin.browser_upload.worker_failed', 'Browser image preparation worker failed.')));
            });
            assign(worker);
        }
    });
}

/**
 * Create an object that packages prepared items into ZIP batches.
 *
 * @param {Record<string, *>} config Browser configuration.
 * @param {string} uploadSessionId Upload session id.
 * @param {Record<string, Function>} hooks Optional progress hooks.
 * @return {Promise<Record<string, Function>>} Batcher object.
 */
async function createBrowserBatcher(config, uploadSessionId, hooks = {}) {
    const tempStore = await openPreparedBatchStore();
    const targetBytes = Number(config.batchTargetBytes || 1);
    // A prepared original and its thumbnails share one ZIP entry and cannot be
    // fragmented independently. Keep each complete request under the configured
    // safe payload budget; an item that cannot fit is transferred as an original.
    const uploadLimitBytes = Number(config.uploadLimitBytes || targetBytes);
    const maxBytes = Math.max(1, Math.min(Number(config.originalRequestBytes || uploadLimitBytes), uploadLimitBytes));
    const maxItemsPerBatch = Math.max(1, Math.min(Number(config.maxItemsPerBatch || 8), 64));
    let nextBatchIndex = Math.max(0, Math.floor(Number(config.startBatchIndex || 0)));
    const pendingItems = [];
    const batches = [];
    let preparedItemCount = 0;
    let pendingBytes = 0;

    /**
     * Return the IndexedDB key for one prepared image package.
     *
     * @param {number} sourceIndex Source file index.
     * @return {string} Temporary store key.
     */
    const preparedItemId = (sourceIndex) => `${uploadSessionId}-prepared-${String(sourceIndex).padStart(6, '0')}`;

    /**
     * Delete every temporary item and batch owned by this upload session.
     *
     * @param {boolean} includeBatches Whether ZIP batches should also be removed.
     * @return {Promise<void>} Cleanup promise.
     */
    const cleanupTemporaryFiles = async (includeBatches) => {
        const keys = pendingItems.map((item) => item.id);
        if (includeBatches) {
            keys.push(...batches.map((batch) => batch.id));
        }
        await Promise.allSettled(keys.map((key) => tempStore.delete(key)));
    };

    /**
     * Create and persist one ZIP batch from prepared item references.
     *
     * @param {Array<Record<string, *>>} current Prepared item references.
     */
    const finalizeBatch = async (current) => {
        if (!current.length) {
            return;
        }
        let batchPersisted = false;
        const currentItems = [];
        const currentEntries = [];
        const currentBytes = current.reduce((sum, reference) => sum + Number(reference.itemBytes || 0), 0);
        try {
            if (typeof hooks.onBatchPackaging === 'function') {
                hooks.onBatchPackaging(nextBatchIndex, current.length, currentBytes);
            }
            for (const reference of current) {
                const item = await tempStore.get(reference.id);
                if (!item || typeof item !== 'object') {
                    throw new Error(i18n('admin.browser_upload.prepared_item_missing', 'A prepared image package is missing from browser temporary storage.'));
                }
                currentItems.push(manifestItemForPreparedItem(item));
                currentEntries.push(...entriesForPreparedItem(item));
            }
            const manifest = {
                version: 2,
                upload_session_id: uploadSessionId,
                batch_index: nextBatchIndex,
                total_prepared_items: Math.max(preparedItemCount, Number(config.expectedItemCount || 0)),
                items: currentItems,
            };
            const zipBlob = await createStoreOnlyZipInWorker([
                {path: 'manifest.json', blob: new Blob([JSON.stringify(manifest)], {type: 'application/json'})},
                ...currentEntries,
            ]);
            if (zipBlob.size > maxBytes) {
                throw new Error(i18n('admin.browser_upload.batch_too_large', 'A prepared ZIP batch is larger than the server upload limit. Use the standard server-side fallback for these files.'));
            }
            const tempId = `${uploadSessionId}-batch-${nextBatchIndex}`;
            await tempStore.put(tempId, zipBlob);
            const batch = {
                id: tempId,
                index: nextBatchIndex,
                blob: zipBlob,
                itemCount: current.length,
                firstSourceIndex: Math.min(...current.map((reference) => Number(reference.sourceIndex))),
                lastSourceIndex: Math.max(...current.map((reference) => Number(reference.sourceIndex))),
                originalBytes: current.reduce((sum, reference) => sum + Number(reference.originalBytes || 0), 0),
                preparedBytes: currentBytes,
                cleanup: () => tempStore.delete(tempId),
            };
            batches.push(batch);
            batchPersisted = true;
            await Promise.allSettled(current.map((reference) => tempStore.delete(reference.id)));
            nextBatchIndex++;
            if (typeof hooks.onBatchReady === 'function') {
                await hooks.onBatchReady(batch);
            }
        } catch (error) {
            // A persisted ZIP owns the items after an upload callback fails; restore
            // references only when packaging failed before a durable batch existed.
            if (!batchPersisted) {
                pendingItems.unshift(...current);
                pendingBytes += currentBytes;
            }
            throw error;
        }
    };

    return {
        batches,
        addItem: async (item) => {
            const sourceIndex = Number.isInteger(Number(item.sourceIndex)) ? Number(item.sourceIndex) : preparedItemCount;
            const itemBytes = preparedItemByteSize(item);
            if (itemBytes > maxBytes) {
                throw new Error(i18n('admin.browser_upload.item_too_large', 'One prepared image package is larger than the server upload limit. Use the standard server-side fallback for that image.'));
            }
            const id = preparedItemId(sourceIndex);
            await tempStore.put(id, {...item, sourceIndex, itemBytes});
            const originalBytes = Number(item.originalSize || 0);
            const reference = {id, sourceIndex, itemBytes, originalBytes};
            preparedItemCount++;
            pendingItems.push(reference);
            pendingBytes += itemBytes;
            return {
                id,
                sourceIndex,
                itemBytes,
                originalBytes,
                flushRequired: pendingBytes >= targetBytes || pendingItems.length >= maxItemsPerBatch,
            };
        },
        shouldFlushBefore: (item) => {
            const itemBytes = preparedItemByteSize(item);
            return pendingItems.length > 0 && (pendingBytes + itemBytes > targetBytes || pendingItems.length >= maxItemsPerBatch);
        },
        flush: async () => {
            if (!pendingItems.length) return;
            const current = pendingItems.splice(0, pendingItems.length);
            pendingBytes = 0;
            await finalizeBatch(current);
        },
        finish: async () => {
            pendingItems.sort((left, right) => Number(left.sourceIndex || 0) - Number(right.sourceIndex || 0));
            const remainingItems = pendingItems.splice(0, pendingItems.length);
            pendingBytes = 0;
            let current = [];
            let currentBytes = 0;
            let nextReferenceIndex = 0;
            try {
                for (; nextReferenceIndex < remainingItems.length; nextReferenceIndex++) {
                    const reference = remainingItems[nextReferenceIndex];
                    const itemBytes = Number(reference.itemBytes || 0);
                    // Keep ordinary batches near the configured target. If one prepared
                    // image is itself larger than that target, finalize the previous batch
                    // first and let the oversized image stand alone. finalizeBatch() still
                    // enforces the real PHP upload ceiling through maxBytes.
                    if (current.length > 0 && (currentBytes + itemBytes > targetBytes || current.length >= maxItemsPerBatch)) {
                        await finalizeBatch(current);
                        current = [];
                        currentBytes = 0;
                    }
                    current.push(reference);
                    currentBytes += itemBytes;
                }
                await finalizeBatch(current);
            } catch (error) {
                pendingItems.push(...remainingItems.slice(nextReferenceIndex));
                pendingBytes += remainingItems.slice(nextReferenceIndex).reduce((sum, reference) => sum + Number(reference.itemBytes || 0), 0);
                throw error;
            }
            return batches;
        },
        cleanupPrepared: async () => {
            await cleanupTemporaryFiles(false);
        },
        abort: async () => {
            await cleanupTemporaryFiles(true);
        },
    };
}

/**
 * Return ZIP entries for one prepared item.
 *
 * @param {Record<string, *>} item Prepared worker result.
 * @return {Array<{path: string, blob: Blob} >} ZIP entries.
 */
function entriesForPreparedItem(item) {
    const entries = [{path: item.originalPath, blob: item.originalFile}];
    item.variants.forEach((variant) => {
        entries.push({path: variant.path, blob: variant.blob});
    });
    return entries;
}

/**
 * Estimate the real ZIP contribution of one prepared image package.
 *
 * @param {Record<string, *>} item Prepared worker result.
 * @return {number} Estimated store-only ZIP bytes.
 */
function preparedItemByteSize(item) {
    return entriesForPreparedItem(item).reduce((sum, entry) => sum + Number(entry.blob.size || 0) + 256 + entry.path.length, 0) + 1024;
}

/**
 * Return the manifest-safe shape for one prepared item.
 *
 * @param {Record<string, *>} item Prepared worker result.
 * @return {Record<string, *>} Manifest item.
 */
function manifestItemForPreparedItem(item) {
    return {
        source_index: Number(item.sourceIndex || 0),
        original_name: item.originalName,
        prepared_name: item.preparedName,
        original_path: item.originalPath,
        original_width: Number(item.originalWidth || 0),
        original_height: Number(item.originalHeight || 0),
        original_display_width: Number(item.originalDisplayWidth || item.originalWidth || 0),
        original_display_height: Number(item.originalDisplayHeight || item.originalHeight || 0),
        original_exif_orientation: Number(item.originalExifOrientation || item.clientExif?.exif_orientation || 1),
        original_mime: String(item.originalMime || ''),
        original_detected_format: String(item.originalDetectedFormat || ''),
        original_size: Number(item.originalSize || 0),
        client_exif: item.clientExif && typeof item.clientExif === 'object' ? item.clientExif : null,
        variants: item.variants.map((variant) => ({
            size: variant.size,
            format: variant.format,
            path: variant.path,
            width: variant.width,
            height: variant.height,
        })),
    };
}

/**
 * Return whether client-side EXIF metadata contains GPS coordinates.
 *
 * @param {Record<string, *>} metadata Client EXIF metadata.
 * @return {boolean} True when latitude and longitude are present.
 */
function clientExifHasGps(metadata) {
    return Number.isFinite(Number(metadata?.gps_lat)) && Number.isFinite(Number(metadata?.gps_lng));
}

/**
 * Open the IndexedDB store used as the temporary upload working area.
 *
 * @return {Promise<{put: Function, get: Function, delete: Function} >} Store wrapper.
 */
function openPreparedBatchStore() {
    return new Promise((resolve, reject) => {
        const request = window.indexedDB.open(tempDatabaseName, 1);
        request.addEventListener('upgradeneeded', () => {
            const database = request.result;
            if (!database.objectStoreNames.contains(tempStoreName)) {
                database.createObjectStore(tempStoreName);
            }
        });
        request.addEventListener('error', () => reject(request.error || new Error('IndexedDB open failed.')));
        request.addEventListener('success', () => {
            const database = request.result;
            resolve({
                put: (id, value) => indexedDbRequest(database, 'readwrite', (store) => store.put(value, id)),
                get: (id) => indexedDbRequest(database, 'readonly', (store) => store.get(id)),
                delete: (id) => indexedDbRequest(database, 'readwrite', (store) => store.delete(id)),
            });
        });
    });
}

/**
 * Describe an IndexedDB operation on one prepared-image/batch store.
 * @typedef {(store: IDBObjectStore) =>
 *     IDBRequest<Blob|PreparedWorkerImage|IDBValidKey|undefined>}
 *     IndexedDbOperation
 */
/**
 * Run one IndexedDB object store request and wait for its transaction to commit.
 *
 * @param {IDBDatabase} database Database connection.
 * @param {IDBTransactionMode} mode Transaction mode.
 * @param {IndexedDbOperation} operation Prepared-image read/write/delete request factory.
 * @return {Promise<Blob|PreparedWorkerImage|IDBValidKey|undefined>} Stored image/batch, write key or absent/delete result, only after transaction commit.
 */
function indexedDbRequest(database, mode, operation) {
    return new Promise((resolve, reject) => {
        const transaction = database.transaction(tempStoreName, mode);
        const store = transaction.objectStore(tempStoreName);
        const request = operation(store);
        transaction.addEventListener('complete', () => resolve(request.result));
        transaction.addEventListener('abort', () => reject(transaction.error || new Error(i18n('admin.icloud.storage_failed'))));
        transaction.addEventListener('error', () => reject(transaction.error || new Error(i18n('admin.icloud.storage_failed'))));
        request.addEventListener('error', () => reject(request.error || new Error('IndexedDB request failed.')));
    });
}

/**
 * Send the create-gallery form without files before browser batch upload.
 *
 * @param {HTMLFormElement} form Upload form.
 * @param {import('./admin-operation-keys.js').AdminOperationIntent} operation Original create intent; zero is its stable bootstrap request key.
 * @return {Promise<Record<string, *>>} Server response.
 */
async function createGalleryForBrowserUpload(form, operation) {
    const known = browserGalleryReceipts.get(form);
    if (known && known.signature === operation.signature) return known.result;
    const body = new FormData(form);
    body.delete('images[]');
    body.delete('pdf_files[]');
    body.set('ajax', '1');
    adminOperationBody(operation, 0, body);
    const response = await fetch(form.action || window.location.href, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
    });
    const result = await readJsonResponseSafely(response, i18n('admin.browser_upload.gallery_create_failed', 'Gallery creation failed.'));
    if (!response.ok || result.ok !== true || !result.mutation || !Array.isArray(result.contexts)) {
        throw new Error(result.error || i18n('admin.browser_upload.gallery_create_failed', 'Gallery creation failed.'));
    }
    browserGalleryReceipts.set(form, {signature: operation.signature, result});
    return result;
}

/** @type {WeakMap<HTMLFormElement, {signature:string,result:Record<string,unknown>}>} Gallery creation receipts for safe continuation after a definitive refusal. */
const browserGalleryReceipts = new WeakMap();

/**
 * Retire the known creation receipt after the ordinary upload flow completes.
 * @param {HTMLFormElement} form Original upload form.
 * @returns {void} Forget the form's previous acknowledged destination.
 */
export function retireBrowserGalleryReceipt(form) {
    browserGalleryReceipts.delete(form);
}

/**
 * Upload one prepared batch with bounded retries.
 *
 * @param {HTMLFormElement} form Upload form.
 * @param {Record<string, *>} config Browser configuration.
 * @param {number} galleryId Target gallery id.
 * @param {string} uploadSessionId Upload session id.
 * @param {{id: string, index: number, blob: Blob, itemCount: number}} batch Prepared ZIP batch.
 * @param {number} batchIndex Batch index.
 * @param {number} totalBatches Total batches.
 * @param {boolean} preparedThumbnailsRequired Whether every configured thumbnail must be browser-prepared.
 * @param {PdfUploadXhrProgressHandler} [progressHandler=()=>{}] Browser upload progress handler.
 * @param {{endpoint?: string, conversionToken?: string, sourceGalleryId?: number, signal?: AbortSignal|null, onRetry?: function(number, number):void}} [options={}] Optional conversion and cancellation metadata. The retry callback receives the next attempt and maximum attempts.
 * @returns {Promise<Record<string, unknown>>} Server JSON acknowledgment.
 */
async function uploadPreparedBatchWithRetry(form, config, galleryId, uploadSessionId, batch, batchIndex, totalBatches, preparedThumbnailsRequired, progressHandler = () => {}, options = {}) {
    let lastError = null;
    for (let attempt = 1; attempt <= 3; attempt++) {
        throwIfUploadStreamAborted(options.signal || null);
        try {
            return await uploadPreparedBatch(form, config, galleryId, uploadSessionId, batch, batchIndex, totalBatches, preparedThumbnailsRequired, progressHandler, options);
        } catch (error) {
            lastError = error;
            if (options.signal?.aborted) throw error;
            if (!isRetryablePreparedUploadError(error)) {
                throw error;
            }
            if (attempt < 3) {
                options.onRetry?.(attempt + 1, 3);
                await delay(750 * attempt, options.signal || null);
            }
        }
    }
    throw lastError || new Error(i18n('admin.browser_upload.batch_failed', 'Prepared batch upload failed.'));
}

/**
 * Upload one prepared batch once.
 *
 * @param {HTMLFormElement} form Upload form.
 * @param {Record<string, unknown>} config Browser configuration.
 * @param {number} galleryId Target gallery id.
 * @param {string} uploadSessionId Upload session id.
 * @param {{id: string, index: number, blob: Blob, itemCount: number}} batch Prepared ZIP batch.
 * @param {number} batchIndex Batch index.
 * @param {number} totalBatches Total batches.
 * @param {boolean} preparedThumbnailsRequired Whether every configured thumbnail must be browser-prepared.
 * @param {PdfUploadXhrProgressHandler} [progressHandler=()=>{}] Browser upload progress handler.
 * @param {{endpoint?: string, conversionToken?: string, sourceGalleryId?: number, signal?: AbortSignal|null}} [options={}] Optional conversion endpoint, token, source gallery and cancellation metadata.
 * @returns {Promise<Record<string, unknown>>} Server JSON acknowledgment.
 */
function uploadPreparedBatch(form, config, galleryId, uploadSessionId, batch, batchIndex, totalBatches, preparedThumbnailsRequired, progressHandler = () => {}, options = {}) {
    const body = new FormData();
    body.set('csrf_token', form.querySelector('input[name="csrf_token"]')?.value || '');
    body.set('ajax', '1');
    body.set('gallery_id', String(galleryId));
    body.set('upload_session_id', uploadSessionId);
    body.set('batch_index', String(batchIndex));
    body.set('total_batches', String(totalBatches));
    body.set('prepared_thumbnails_required', preparedThumbnailsRequired ? '1' : '0');
    if (options.conversionToken) body.set('pdf_conversion_token', String(options.conversionToken));
    if (Number(options.sourceGalleryId || 0) > 0) body.set('pdf_source_gallery_id', String(Number(options.sourceGalleryId)));
    const sourceUrl = form.querySelector('input[name="source_url"]')?.value || '';
    if (sourceUrl) {
        body.set('source_url', sourceUrl);
    }
    body.append('zip_batch', batch.blob, `browser-upload-${uploadSessionId}-${batch.index}.zip`);
    return new Promise(/** Send one prepared batch and preserve its existing retry classification. @param {function(Record<string, unknown>): void} resolve Accept the canonical server acknowledgment. @param {function(Error): void} reject Report transport, parser or server refusal. @return {void} Installs request-local handlers and starts this XHR only. */ (resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', String(options.endpoint || config.endpoint));
        xhr.withCredentials = true;
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.upload.addEventListener('progress', progressHandler);
        const abortRequest = () => xhr.abort();
        if (options.signal) {
            if (options.signal.aborted) {
                reject(new Error(i18n('admin.icloud.cancelled')));
                return;
            }
            options.signal.addEventListener('abort', abortRequest, {once: true});
            xhr.addEventListener('loadend', () => options.signal.removeEventListener('abort', abortRequest), {once: true});
        }
        xhr.addEventListener('load', /** Validate one prepared acknowledgment before allowing cleanup or key rotation. @return {Promise<void>} Resolves the request promise or rejects with the existing retry classification. */ async () => {
            try {
                const response = new Response(xhr.responseText || '', {
                    status: xhr.status,
                    headers: {'Content-Type': xhr.getResponseHeader('Content-Type') || ''},
                });
                const result = await readJsonResponseSafely(response, i18n('admin.browser_upload.batch_failed', 'Prepared batch upload failed.'));
                if (xhr.status < 200 || xhr.status >= 300 || result.ok !== true || !result.mutation || typeof result.mutation !== 'object' || !Array.isArray(result.contexts)) {
                    const message = browserUploadServerErrorMessage(result, i18n('admin.browser_upload.batch_failed', 'Prepared batch upload failed.'));
                    const failure = new Error(message);
                    failure.httpStatus = xhr.status;
                    failure.retryable = result.retryable !== false && browserUploadStatusIsRetryable(xhr.status);
                    failure.serverContext = result.error_context || null;
                    throw failure;
                }
                resolve(result);
            } catch (error) {
                reject(error);
            }
        });
        xhr.addEventListener('error', () => {
            const failure = new Error(i18n('admin.browser_upload.batch_failed', 'Prepared batch upload failed.'));
            failure.retryable = true;
            reject(failure);
        });
        xhr.addEventListener('abort', () => {
            const failure = new Error(i18n('admin.icloud.cancelled'));
            failure.retryable = false;
            reject(failure);
        }, {once: true});
        xhr.send(body);
    });
}

/**
 * Return whether a prepared upload failure should be retried.
 *
 * @param {Error&{httpStatus?:number,retryable?:boolean}} error Upload failure with optional HTTP status and retry override.
 * @return {boolean} True when retry is useful.
 */
function isRetryablePreparedUploadError(error) {
    if (error && typeof error === 'object' && error.retryable === false) {
        return false;
    }
    const status = Number(error?.httpStatus || 0);
    if (status > 0) {
        return browserUploadStatusIsRetryable(status);
    }
    return true;
}

/**
 * Return whether an HTTP status usually represents a transient upload failure.
 *
 * @param {number} status HTTP status.
 * @return {boolean} True when retry is useful.
 */
function browserUploadStatusIsRetryable(status) {
    return status === 0 || status === 408 || status === 429 || status >= 500;
}

/**
 * Build a readable server error message with compact validation context.
 *
 * @param {Record<string, *>} result Server JSON response.
 * @param {string} fallbackMessage Fallback message.
 * @return {string} Error message.
 */
function browserUploadServerErrorMessage(result, fallbackMessage) {
    const base = String(result?.error || fallbackMessage);
    const details = browserUploadContextSummary(result?.error_context || null);
    return details ? `${base} Details: ${details}` : base;
}

/**
 * Return a compact validation context summary for browser-visible failures.
 *
 * @param {{validation_stage?:string,original_name?:string,prepared_name?:string,original_path?:string,extension?:string,detected_format?:string,payload_bytes?:number|string,signature_hex?:string}|null} context Server validation context fields safe for a compact message.
 * @return {string} Summary text.
 */
function browserUploadContextSummary(context) {
    if (!context || typeof context !== 'object') {
        return '';
    }
    const keys = [
        'validation_stage',
        'original_name',
        'prepared_name',
        'original_path',
        'extension',
        'detected_format',
        'payload_bytes',
        'signature_hex',
    ];
    return keys
        .filter((key) => context[key] !== undefined && context[key] !== null && String(context[key]) !== '')
        .map((key) => `${key}=${String(context[key])}`)
        .join(', ');
}

/**
 * Read a JSON response while reporting common HTML or PHP warning failures.
 *
 * @param {Response} response Fetch response.
 * @param {string} fallbackMessage Fallback error message.
 * @return {Promise<Record<string, *>>} Parsed JSON.
 */
async function readJsonResponseSafely(response, fallbackMessage) {
    const contentType = (response.headers.get('Content-Type') || '').toLowerCase();
    const responseText = await response.text();
    try {
        return JSON.parse(responseText || '{}');
    } catch (error) {
        const snippet = responseText.trim().slice(0, 180).replace(/\s+/g, ' ');
        if (!contentType.includes('application/json') && snippet.includes('Maximum number of allowable file uploads exceeded')) {
            throw new Error(i18n('admin.browser_upload.php_upload_limit', 'The server refused the prepared ZIP because a PHP upload limit was reached.'));
        }
        if (snippet.startsWith('<')) {
            const statusText = response.status ? `HTTP ${response.status}` : 'HTTP error';
            throw new Error(`${fallbackMessage} ${i18n('admin.browser_upload.html_response', 'The server returned HTML instead of JSON. Check the admin logs or PHP error log.')} ${statusText}: ${snippet.slice(0, 120)}`);
        }
        throw new Error(snippet || fallbackMessage);
    }
}

/**
 * Return selected gallery id from select or hidden field.
 *
 * @param {HTMLFormElement} form Upload form.
 * @return {number} Gallery id or zero.
 */
function selectedBrowserGalleryId(form) {
    const select = form.querySelector('select[name="gallery_id"]:enabled');
    if (select instanceof HTMLSelectElement) {
        return Number(select.value || 0);
    }
    const hidden = form.querySelector('input[type="hidden"][name="gallery_id"]:enabled');
    if (hidden instanceof HTMLInputElement) {
        return Number(hidden.value || 0);
    }
    return 0;
}

/**
 * Create an empty aggregate response.
 *
 * @param {Record<string, *> | null} seed Initial create-gallery response.
 * @param {number} galleryId Gallery id.
 * @param {number} totalBatches Total batches.
 * @return {Record<string, *>} Aggregate response.
 */
function emptyBrowserAggregate(seed, galleryId, totalBatches) {
    return {
        ok: true,
        gallery_id: galleryId,
        gallery_ids: galleryId ? [galleryId] : [],
        gallery_title: String(seed?.gallery_title || ''),
        gallery_url: String(seed?.gallery_url || ''),
        edit_url: String(seed?.edit_url || ''),
        parent_gallery_id: Number(seed?.parent_gallery_id || 0),
        parent_gallery_url: String(seed?.parent_gallery_url || ''),
        refresh_gallery_id: Number(seed?.refresh_gallery_id || galleryId || 0),
        refresh_url: String(seed?.refresh_url || ''),
        created_gallery: Boolean(seed?.created_gallery),
        mutation: seed?.mutation && typeof seed.mutation === 'object' ? {...seed.mutation} : null,
        panel: seed?.panel && typeof seed.panel === 'object' ? {...seed.panel} : null,
        contexts: Array.isArray(seed?.contexts) ? seed.contexts.map((context) => ({...context})) : [],
        fallback: seed?.fallback && typeof seed.fallback === 'object' ? {...seed.fallback} : {},
        image_ids: Array.isArray(seed?.image_ids) ? seed.image_ids.map(Number).filter(Boolean) : [],
        upload_events: Array.isArray(seed?.upload_events) ? seed.upload_events.slice() : [],
        uploaded: 0,
        scanned: 0,
        thumbnails: 0,
        thumbnail_skipped: 0,
        thumbnail_failed: 0,
        thumbnail_errors: [],
        scan_failed: 0,
        scan_failed_filenames: [],
        renamed: 0,
        rename_warnings: [],
        rename_failures: [],
        total_batches: totalBatches,
        total_files: 0,
        redirect_url: String(seed?.redirect_url || ''),
    };
}

/**
 * Merge one batch response into the aggregate response.
 *
 * @param {Record<string, *>} aggregate Mutable aggregate response.
 * @param {Record<string, *>} result Batch response to merge.
 * @returns {void} Merges ids, URLs, events, and canonical mutation data into the aggregate.
 */
function mergeBrowserResult(aggregate, result) {
    aggregate.gallery_id = Number(result.gallery_id || aggregate.gallery_id || 0);
    aggregate.gallery_ids = Array.from(new Set([...(aggregate.gallery_ids || []), ...((result.gallery_ids || []).map(Number))].filter(Boolean)));
    aggregate.gallery_title = aggregate.gallery_title || String(result.gallery_title || '');
    aggregate.gallery_url = aggregate.gallery_url || String(result.gallery_url || '');
    aggregate.edit_url = String(result.edit_url || aggregate.edit_url || '');
    aggregate.parent_gallery_id = Number(result.parent_gallery_id || aggregate.parent_gallery_id || 0);
    aggregate.parent_gallery_url = aggregate.parent_gallery_url || String(result.parent_gallery_url || '');
    aggregate.refresh_gallery_id = Number(result.refresh_gallery_id || aggregate.refresh_gallery_id || 0);
    aggregate.refresh_url = String(result.refresh_url || aggregate.refresh_url || '');
    aggregate.created_gallery = Boolean(result.created_gallery) || Boolean(aggregate.created_gallery);
    aggregate.image_ids = Array.from(new Set([...(aggregate.image_ids || []), ...((result.image_ids || []).map(Number))].filter(Boolean)));
    aggregate.upload_events = [...(aggregate.upload_events || []), ...((result.upload_events || []).slice())];
    if (!aggregate.created_gallery) {
        aggregate.mutation = result.mutation && typeof result.mutation === 'object' ? {...result.mutation} : aggregate.mutation;
        aggregate.panel = result.panel && typeof result.panel === 'object' ? {...result.panel} : aggregate.panel;
        aggregate.contexts = Array.isArray(result.contexts) ? result.contexts.map((context) => ({...context})) : aggregate.contexts;
        aggregate.fallback = result.fallback && typeof result.fallback === 'object' ? {...result.fallback} : aggregate.fallback;
    }
    aggregate.uploaded += Number(result.uploaded || 0);
    aggregate.scanned += Number(result.scanned || 0);
    aggregate.thumbnails += Number(result.thumbnails || 0);
    aggregate.thumbnail_skipped += Number(result.thumbnail_skipped || 0);
    aggregate.thumbnail_failed += Number(result.thumbnail_failed || 0);
    aggregate.scan_failed += Number(result.scan_failed || 0);
    aggregate.renamed += Number(result.renamed || 0);
    aggregate.thumbnail_errors = Array.from(new Set([...(aggregate.thumbnail_errors || []), ...((result.thumbnail_errors || []).map(String))].filter(Boolean)));
    aggregate.scan_failed_filenames = Array.from(new Set([...(aggregate.scan_failed_filenames || []), ...((result.scan_failed_filenames || []).map(String))].filter(Boolean)));
    aggregate.rename_warnings = Array.from(new Set([...(aggregate.rename_warnings || []), ...((result.rename_warnings || []).map(String))].filter(Boolean)));
    aggregate.rename_failures = Array.from(new Set([...(aggregate.rename_failures || []), ...((result.rename_failures || []).map(String))].filter(Boolean)));
    aggregate.redirect_url = String(result.redirect_url || aggregate.redirect_url || '');
}

/**
 * Append upload result counters to a URL.
 *
 * @param {string} urlValue Base URL.
 * @param {number} uploaded Uploaded count.
 * @param {number} scanned Scanned count.
 * @param {number} thumbnails Thumbnail count.
 * @param {number} thumbnailFailed Failed thumbnail count.
 * @return {string} URL with counters.
 */
function appendUploadResultParams(urlValue, uploaded, scanned, thumbnails, thumbnailFailed = 0) {
    const url = new URL(urlValue || window.location.href, window.location.href);
    url.searchParams.set('uploaded', String(uploaded));
    url.searchParams.set('scanned', String(scanned));
    url.searchParams.set('thumbnails', String(thumbnails));
    if (thumbnailFailed > 0) {
        url.searchParams.set('thumbnail_failed', String(thumbnailFailed));
    }
    return url.toString();
}

/**
 * Delay execution for retry backoff.
 *
 * @param {number} milliseconds Delay length.
 * @param {AbortSignal|null} signal Optional cancellation signal that interrupts the backoff.
 * @return {Promise<void>} Delay promise.
 */
function delay(milliseconds, signal = null) {
    return new Promise((resolve, reject) => {
        let timer = null;
        const finish = () => {
            if (signal) signal.removeEventListener('abort', abort);
            resolve();
        };
        const abort = () => {
            if (timer !== null) window.clearTimeout(timer);
            if (signal) signal.removeEventListener('abort', abort);
            reject(new Error(i18n('admin.icloud.cancelled')));
        };
        if (signal?.aborted) {
            abort();
            return;
        }
        if (signal) signal.addEventListener('abort', abort, {once: true});
        timer = window.setTimeout(finish, milliseconds);
    });
}

/**
 * Package entries in a worker so ZIP creation does not run on the main thread.
 *
 * @param {Array<{path:string,blob:Blob}>} entries Named file entries to package.
 * @return {Promise<Blob>} ZIP archive produced by the worker, rejecting on worker or payload failure.
 */
function createStoreOnlyZipInWorker(entries) {
    return new Promise((resolve, reject) => {
        let worker;
        try {
            worker = new Worker(workerScriptUrl);
        } catch (error) {
            reject(error);
            return;
        }
        /**
         * Handle cleanup.
         *
         * @return {*} Result value for the caller.
         */
        const cleanup = () => worker.terminate();
        worker.addEventListener('message', (event) => {
            const data = event.data || {};
            cleanup();
            if (!data.ok || !(data.zipBlob instanceof Blob)) {
                reject(new Error(data.error || i18n('admin.browser_upload.zip_failed', 'Prepared ZIP packaging failed.')));
                return;
            }
            resolve(data.zipBlob);
        });
        worker.addEventListener('error', (event) => {
            cleanup();
            reject(new Error(event.message || i18n('admin.browser_upload.zip_failed', 'Prepared ZIP packaging failed.')));
        });
        worker.postMessage({action: 'zip', entries});
    });
}
