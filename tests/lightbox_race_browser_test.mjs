/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/lightbox_race_browser_test.mjs
 * Module Type: Browser Regression Test
 *
 * Purpose:
 *   Exercise real lightbox image races and same-task original promotion in Chromium.
 *
 * Responsibilities:
 *   - Gate actual local image responses and browser decode completion.
 *   - Deliver sparse metadata and decoded images out of order.
 *   - Verify close/reopen invalidation, resource cancellation, and zoom promotion.
 *   - Compare rendered colors before and after cropped/original slideshow handoffs.
 *   - Verify direct Ultra HDR presentation, progressive promotion, and mode races.
 *
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {mkdir, readFile, writeFile} from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const executable = process.argv[2];
const progressScreenshotDirectory = process.env.PHP_GALLERY_LIGHTBOX_SCREENSHOTS;
if (progressScreenshotDirectory) await mkdir(progressScreenshotDirectory, {recursive: true});
// Purpose: Bound each fixture synchronization step while real viewer transitions settle.
// Type: integer.
// Units: milliseconds.
// Scope: one expected keyboard phase or one HDR scenario in this browser fixture.
// Consumers: the keyboard and HDR fixture state waits.
// Rationale: the loopback fixture is deterministic, but fullscreenchange and image decode are asynchronous.
const interactionDeadlineMs = 12000;
// Purpose: Pace synchronization with the fixture without generating excessive DevTools traffic.
// Type: integer.
// Units: milliseconds.
// Scope: phase polling in the owned browser fixture.
// Consumers: the keyboard and HDR fixture state waits.
// Rationale: a short interval keeps input close to each fixture checkpoint while remaining bounded.
const interactionPollMs = 20;
// Purpose: Average a flat screenshot patch without sampling JPEG edges or text.
// Type: integer. Units: raster pixels. Scope: slideshow handoff screenshots.
// Consumers: screenshotPatches. Rationale: radius 2 gives a stable 5x5 patch.
const screenshotPatchRadius = 2;
// Purpose: Reject a visible brightness step when the decoded cover is removed.
// Type: number. Units: 8-bit sRGB channel levels. Scope: slideshow handoffs.
// Consumers: interactPixels. Rationale: 1 admits raster rounding, but rejects
// the observed 5-level background addition in the previous compositor path.
const handoffChannelTolerance = 1;
// Purpose: Match the opaque #050505 fullscreen shell in actual screenshots.
// Type: integer. Units: 8-bit sRGB channel levels. Scope: backdrop probes.
// Consumers: interactPixels. Rationale: 5 distinguishes the dark shell from
// the conspicuous magenta/green gallery painted underneath the fixture.
const fullscreenBackingChannel = 5;
if (!executable || executable.startsWith('--')) {
    console.log('SKIP lightbox race browser test: supply the path to an installed Chrome/Edge executable.');
    process.exit(0);
}

/**
 * JSON-compatible value returned by one evaluated fixture expression.
 * @typedef {null|boolean|number|string|Array<LightboxRaceJsonValue>|Record<string,LightboxRaceJsonValue>} LightboxRaceJsonValue
 */

/**
 * Browser protocol operations consumed by the trusted-key fixture driver.
 * @typedef {object} LightboxRaceBrowserControls
 * @property {function(string):Promise<LightboxRaceJsonValue|undefined>} evaluate Evaluates one synchronous page expression and returns its JSON value.
 * @property {function({fullPage?:boolean}=):Promise<string>} captureScreenshot Captures the owned document or visible viewport as a base64 PNG.
 * @property {function('keyDown'|'keyUp',string):Promise<void>} key Sends one trusted browser key transition.
 */

const imageResponses = [];
const failedImagePaths = new Set();
const heldHdrResponses = new Map();
const hdrRequests = new Map();
const releasedHdrPaths = new Map();
const hdrFixtureMediaRoot = path.join(root, 'tests', 'fixtures', 'lightbox-hdr');
const hdrFixtureMedia = Object.fromEntries(await Promise.all(
    ['hdr', 'sdr', 'preview'].map(async kind => [kind,
        await readFile(path.join(hdrFixtureMediaRoot, `lightbox-${kind}.jpg`))]),
));
// Type: integer. Units: JPEG segments. Scope: one streamed SDR fixture.
// Consumers: neighborMedia. Rationale: exercise multi-MiB transfers using valid
// JPEG comment segments without growing the checked-in raster fixture.
const neighborCommentSegments = 36;
const jpegComment = Buffer.alloc(65537);
jpegComment.writeUInt32BE(0xfffeffff);
const neighborMedia = Buffer.concat([
    hdrFixtureMedia.sdr.subarray(0, 2),
    ...Array(neighborCommentSegments).fill(jpegComment),
    hdrFixtureMedia.sdr.subarray(2),
]);
const neighborTransfers = new Map();
// Explicit profiling diagnostics only. Ordinary race coverage keeps its own cases.
const auditEnabled = process.argv.includes('--interrupt-audit')
    || (Boolean(process.env.PHP_GALLERY_CHROMIUM_PROFILE_LEASE)
        && process.env.GITHUB_REF_NAME === 'diagnostics/lightbox-interrupt-audit');
const auditLedger = [];
let auditNetworkPreview = null;
const auditActive = new Map();
// Audit HTTP link profiles: shared MiB/s and minimum request-to-first-byte ms.
const auditProfiles = {normal: {mibps: 8, delay: 40}, slow: {mibps: 3, delay: 100}};
// Fixed 25 ms application-body quanta keep partial bytes observable on abort.
const auditChunkMs = 25;
const auditNow = () => performance.timeOrigin + performance.now();
let auditTicker = null;
let auditVisualMedia = null;

/** Stream exact JPEG bytes under one shared, equal-share link for the audit case.
 * @param {import('node:http').ServerResponse} response Browser-owned response.
 * @param {URL} url Exact fixture URL.
 * @param {Buffer} body Original JPEG bytes.
 * @returns {void} Records response lifecycle and written body chunks.
 */
function streamAuditOriginal(response, url, body) {
    const source = url.pathname + url.search;
    const profile = auditProfiles[url.searchParams.get('link')];
    const record = {source, start: auditNow(), bytes: 0, end: null, aborted: null, chunks: []};
    auditLedger.push(record);
    auditActive.set(response, {record, profile, body});
    response.once('close', () => {
        auditActive.delete(response);
        record.end = auditNow();
        record.aborted = !response.writableFinished;
    });
    if (auditTicker !== null) return;
    auditTicker = setInterval(() => {
        if (!auditActive.size) {
            clearInterval(auditTicker);
            auditTicker = null;
            return;
        }
        const now = auditNow();
        const ready = [...auditActive].filter(([, item]) => now - item.record.start >= item.profile.delay);
        for (const [stream, item] of ready) {
            if (stream.writableEnded || stream.writableNeedDrain) continue;
            const {record, body: jpeg} = item;
            if (!stream.headersSent) stream.writeHead(200, {
                'Content-Type': 'image/jpeg', 'Content-Length': jpeg.length,
                'Cache-Control': 'private, max-age=600',
            });
            const quota = Math.floor(item.profile.mibps * 1048576 * auditChunkMs / 1000 / ready.length);
            const end = Math.min(jpeg.length, record.bytes + quota);
            stream.write(jpeg.subarray(record.bytes, end));
            record.chunks.push([now, end - record.bytes]);
            record.bytes = end;
            if (end === jpeg.length) stream.end();
        }
    }, auditChunkMs);
}

// Type: integer pixels. Scope: full-size paired SDR/gain-map browser cases.
// Consumers: capturePhoneRaster() and fixture URL metadata. Rationale: match a
// common 12 MP mobile camera mode with the same base raster for both formats.
const phoneRaster = {width: 4032, height: 3024};
// Type: integer pixels. Scope: screenshot comparison at the constrained tier.
// Consumers: fixture metadata. Rationale: match the checked-in site screenshot.
const screenshotRaster = {width: 1280, height: 720};
const screenshotMedia = await readFile(path.join(root, 'website/assets/real-lightbox.jpg'));
let phoneMedia;

/** Render a photographic base and reduced gain map with Chromium's JPEG encoder.
 * @param {{width:number,height:number}} dimensions Mobile original dimensions in pixels.
 * @returns {Promise<{base:string,gain:string}>} Base64 JPEG rasters for the HTTP fixture.
 */
async function capturePhoneRaster(dimensions) {
    const photo = new Image();
    photo.src = '/tests/fixtures/description-overlay-photos/nasa-frozen-lake.jpg';
    await photo.decode();
    const canvas = document.createElement('canvas');
    canvas.width = dimensions.width;
    canvas.height = dimensions.height;
    const context = canvas.getContext('2d');
    context.drawImage(photo, 0, 0, canvas.width, canvas.height);
    // Type: number. Units: 8-bit intensity levels. Scope: fixture sensor texture.
    // Consumers: SDR JPEG raster. Rationale: preserve multi-MiB transfer size
    // after enlarging a source photograph with limited native detail.
    const textureRange = 24;
    const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
    let seed = 1;
    for (let offset = 0; offset < pixels.data.length; offset += 4) {
        seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
        const texture = (seed >>> 24) / 255 * textureRange - textureRange / 2;
        for (let channel = 0; channel < 3; channel += 1) pixels.data[offset + channel] += texture;
    }
    context.putImageData(pixels, 0, 0);
    const base = canvas.toDataURL('image/jpeg', 0.96).split(',')[1];
    // Type: integer. Units: base pixels per gain-map pixel on each axis.
    // Scope: paired fixture rasters. Consumers: auxiliary JPEG dimensions.
    // Rationale: model a quarter-resolution gain map at the same aspect ratio.
    const gainDownsample = 4;
    canvas.width = dimensions.width / gainDownsample;
    canvas.height = dimensions.height / gainDownsample;
    context.drawImage(photo, 0, 0, canvas.width, canvas.height);
    return {base, gain: canvas.toDataURL('image/jpeg', 0.9).split(',')[1]};
}

/** Reuse ISO/XMP metadata from the checked-in gain-map template with new JPEG rasters.
 * @param {{base:string,gain:string}} rasters Base64 primary and auxiliary JPEGs.
 * @returns {{sdr:Buffer,hdr:Buffer}} Matching SDR and Ultra HDR representations.
 */
function assemblePhoneMedia(rasters, minimumBytes = neighborMedia.length) {
    const template = hdrFixtureMedia.hdr;
    const sizeOfSegment = offset => template.readUInt16BE(offset + 2) + 2;
    const section = (signature, start = 0) => {
        const offset = template.indexOf(signature, start) - 4;
        assert.ok(offset >= 0);
        return template.subarray(offset, offset + sizeOfSegment(offset));
    };
    const xmp = 'http://ns.adobe.com/xap/1.0/\0';
    const iso = 'urn:iso:std:iso:ts:21496:-1\0';
    const mpf = Buffer.from(section('MPF\0'));
    // MPF follows TIFF: the header starts after marker, length and identifier,
    // and this template's big-endian IFD has two 16-byte MP entries.
    const tiffStart = 8;
    const entries = tiffStart + mpf.readUInt32BE(tiffStart + 42);
    const primarySize = mpf.readUInt32BE(entries + 4);
    assert.equal(template.readUInt16BE(primarySize), 0xffd8, 'Template auxiliary JPEG starts at the MPF boundary');
    const sdr = Buffer.from(rasters.base, 'base64');
    const gain = Buffer.from(rasters.gain, 'base64');
    const auxiliary = Buffer.concat([gain.subarray(0, 2), section(xmp, primarySize),
        section(iso, primarySize), gain.subarray(2)]);
    const primaryXmp = section(xmp);
    const payload = Buffer.from(primaryXmp.subarray(4).toString().replace(
        /Item:Length="\d+"/, `Item:Length="${auxiliary.length}"`,
    ));
    const xmpHeader = Buffer.from(primaryXmp.subarray(0, 4));
    xmpHeader.writeUInt16BE(payload.length + 2, 2);
    const primaryMetadata = Buffer.concat([xmpHeader, payload, section(iso)]);
    const primaryLength = sdr.length + primaryMetadata.length + mpf.length;
    const tiffOffset = 2 + primaryMetadata.length + tiffStart;
    mpf.writeUInt32BE(primaryLength, entries + 4);
    mpf.writeUInt32BE(auxiliary.length, entries + 16 + 4);
    mpf.writeUInt32BE(primaryLength - tiffOffset, entries + 16 + 8);
    const hdr = Buffer.concat([sdr.subarray(0, 2), primaryMetadata, mpf, sdr.subarray(2), auxiliary]);
    assert.ok(sdr.length >= minimumBytes, 'Full-size SDR and HDR must both transfer multiple MiB of JPEG data');
    return {sdr, hdr};
}

const svg = '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600"><rect width="800" height="600" fill="steelblue"/></svg>';

/** Send bounded JSON used by the fixture to inspect and release its own pending image requests.
 * @param {import('node:http').ServerResponse} response HTTP response owned by this loopback server.
 * @param {unknown} value JSON-compatible fixture response.
 * @return {void} Finishes the fixture response.
 */
function sendJson(response, value) {
    response.writeHead(200, {'Content-Type': 'application/json', 'Cache-Control': 'no-store'});
    response.end(JSON.stringify(value));
}

/** Handle an image request by holding its actual browser response until the fixture releases it.
 * @param {import('node:http').IncomingMessage} request Browser image request.
 * @param {import('node:http').ServerResponse} response Browser image response to hold.
 * @param {string} requestPath Path and query used to identify this request.
 * @return {void} Records and holds the response.
 */
function holdImageResponse(request, response, requestPath) {
    const previousFailure = failedImagePaths.has(requestPath);
    const previousValidResponse = !previousFailure && imageResponses.some(item => item.path === requestPath && item.valid);
    const completed = previousFailure || previousValidResponse;
    const record = {path: requestPath, response, released: completed, aborted: false, valid: previousValidResponse};
    imageResponses.push(record);
    request.on('aborted', () => { record.aborted = true; });
    response.on('close', () => {
        if (!record.released) record.aborted = true;
    });
    response.writeHead(200, {'Content-Type': 'image/svg+xml', 'Cache-Control': 'no-store'});
    if (previousFailure) {
        response.end('invalid image response');
    } else if (previousValidResponse) {
        response.end(svg);
    }
}

/** Release the first matching live image response with a valid intrinsic-size SVG.
 * @param {import('node:http').ServerResponse} response Control request response.
 * @param {string} requestPath Path and query of the held media response.
 * @return {void} Completes the held image response or reports a missing request.
 */
function releaseImageResponse(response, requestPath) {
    const record = imageResponses.find(item => item.path === requestPath && !item.released && !item.aborted);
    if (!record) {
        sendJson(response, {ok: false, message: 'No pending image response for the requested source.'});
        return;
    }
    record.released = true;
    record.valid = true;
    record.response.end(svg);
    sendJson(response, {ok: true});
}

/** Fail held and subsequent responses for an exact image URL with invalid image bytes.
 * @param {import('node:http').ServerResponse} response Control request response.
 * @param {string} requestPath Path and query of the held media response.
 * @return {void} Completes all matching image responses with undecodable bytes.
 */
function failImageResponses(response, requestPath) {
    failedImagePaths.add(requestPath);
    const records = imageResponses.filter(item => item.path === requestPath && !item.released && !item.aborted);
    records.forEach(record => {
        record.released = true;
        record.valid = false;
        record.response.end('invalid image response');
    });
    sendJson(response, {ok: records.length > 0, count: records.length});
}

/** Deliver the selected real JPEG bytes with the same cache policy for every representation.
 * @param {import('node:http').ServerResponse} response Browser media response.
 * @param {Buffer} body Original or derivative fixture bytes.
 * @param {boolean} cacheable Whether the response can enter the browser HTTP cache.
 * @returns {void} Completes the released or ungated image response.
 */
function sendHdrMedia(response, body, cacheable = true) {
    response.writeHead(200, {
        'Content-Type': 'image/jpeg',
        'Content-Length': body.length,
        'Cache-Control': cacheable ? 'private, max-age=600' : 'private, no-store',
    });
    response.end(body);
}

/** Respond with the fixture's controlled original or derivative failure.
 * @param {import('node:http').ServerResponse} response Browser media response.
 * @returns {void} Completes a non-cacheable failure without sending JPEG bytes.
 */
function failHdrMedia(response) {
    response.writeHead(503, {'Content-Type': 'image/jpeg', 'Cache-Control': 'no-store'});
    response.end('controlled media-source failure');
}

const server = createServer(async (request, response) => {
    const url = new URL(request.url || '/', 'http://127.0.0.1');
    const hdrMediaMatch = /^\/__lightbox_hdr_media\/(hdr|sdr|sdr-preview|preview)\.jpg$/.exec(url.pathname);
    if (hdrMediaMatch) {
        const kind = hdrMediaMatch[1];
        const version = url.searchParams.get('v');
        const neighbor = version?.startsWith('neighbor-') && url.searchParams.has('hold');
        const phoneKind = url.searchParams.get('phone');
        const body = url.searchParams.has('invalid') ? Buffer.from('not a JPEG')
            : neighbor && phoneKind && kind !== 'preview'
            ? (phoneKind === 'screenshot' ? screenshotMedia : phoneMedia[phoneKind])
            : neighbor && kind === 'sdr' ? neighborMedia : hdrFixtureMedia[kind === 'sdr-preview' ? 'sdr' : kind];
        const source = url.pathname + url.search;
        if (auditEnabled && version === 'audit-network' && kind === 'preview' && url.searchParams.has('largePreview')) {
            sendHdrMedia(response, auditNetworkPreview);
            return;
        }
        if (auditEnabled && version === 'audit-network' && kind === 'hdr' && auditProfiles[url.searchParams.get('link')]) {
            streamAuditOriginal(response, url, phoneMedia.hdr);
            return;
        }
        if (auditEnabled && version === 'audit-visual' && auditVisualMedia) {
            const variant = Number(url.searchParams.get('photo')) % auditVisualMedia.length;
            const visualBody = auditVisualMedia[variant][kind];
            if (url.searchParams.has('hold') && !releasedHdrPaths.has(source)) {
                heldHdrResponses.set(response, {source, body: visualBody, cacheable: true});
                response.once('close', () => heldHdrResponses.delete(response));
            } else sendHdrMedia(response, visualBody);
            hdrRequests.set(source, (hdrRequests.get(source) || 0) + 1);
            return;
        }
        hdrRequests.set(source, (hdrRequests.get(source) || 0) + 1);
        if (releasedHdrPaths.get(source) === 'fail'
            || (kind === 'hdr' && version === 'failure')
            || (kind === 'preview' && version === 'failure' && url.searchParams.has('target'))) {
            failHdrMedia(response);
            return;
        }
        const cacheable = !['native-no-store', 'neighbor-no-store'].includes(version);
        if (neighbor) {
            const records = neighborTransfers.get(source) || [];
            const record = {bytes: 0, aborted: false, destination: request.headers['sec-fetch-dest']};
            records.push(record);
            neighborTransfers.set(source, records);
            response.once('close', () => { record.aborted = !response.writableFinished; });
            response.once('finish', () => { record.bytes = body.length; });
        }
        if (url.searchParams.has('hold') && !releasedHdrPaths.has(source)) {
            heldHdrResponses.set(response, {source, body, cacheable});
            response.once('close', () => heldHdrResponses.delete(response));
            return;
        }
        sendHdrMedia(response, body, cacheable);
        return;
    }
    if (auditEnabled && url.pathname === '/__fixture/audit-progress') {
        const source = url.searchParams.get('path');
        const record = auditLedger.findLast(item => item.source === source);
        sendJson(response, {bytes: record?.bytes || 0, end: record?.end || null, aborted: record?.aborted || false});
        return;
    }
    if (url.pathname === '/__fixture/hdr-transfers') {
        sendJson(response, {transfers: neighborTransfers.get(url.searchParams.get('path')) || []});
        return;
    }
    if (url.pathname === '/__fixture/hdr-count') {
        sendJson(response, {count: hdrRequests.get(url.searchParams.get('path')) || 0});
        return;
    }
    if (url.pathname === '/__fixture/hdr-pending') {
        const source = url.searchParams.get('path');
        const pending = [...heldHdrResponses.values()].filter(item => item.source === source);
        sendJson(response, {pending: pending.length});
        return;
    }
    if (url.pathname === '/__fixture/hdr-chunk') {
        const source = url.searchParams.get('path');
        const fraction = Number(url.searchParams.get('fraction'));
        const pending = [...heldHdrResponses].find(([, item]) => item.source === source);
        if (!pending || fraction < 0 || fraction >= 1) {
            sendJson(response, {ok: false});
            return;
        }
        const [mediaResponse, item] = pending;
        if (!mediaResponse.headersSent) {
            mediaResponse.writeHead(200, {
                'Content-Type': 'image/jpeg',
                'Content-Length': item.body.length,
                'Cache-Control': item.cacheable ? 'private, max-age=600' : 'private, no-store',
            });
            mediaResponse.flushHeaders();
        }
        const offset = Math.ceil(item.body.length * fraction);
        mediaResponse.write(item.body.subarray(item.offset || 0, offset));
        item.offset = offset;
        const record = neighborTransfers.get(source)?.at(-1);
        if (record) record.bytes = offset;
        sendJson(response, {ok: true, offset, total: item.body.length});
        return;
    }
    if (url.pathname === '/__fixture/release-hdr') {
        const source = url.searchParams.get('path');
        const pending = [...heldHdrResponses].filter(([, item]) => item.source === source);
        const outcome = url.searchParams.has('fail') ? 'fail' : 'success';
        releasedHdrPaths.set(source, outcome);
        pending.forEach(([mediaResponse, item]) => {
            heldHdrResponses.delete(mediaResponse);
            if (!mediaResponse.destroyed && !mediaResponse.writableEnded) {
                if (outcome === 'fail') failHdrMedia(mediaResponse);
                else if (mediaResponse.headersSent) mediaResponse.end(item.body.subarray(item.offset));
                else sendHdrMedia(mediaResponse, item.body, item.cacheable);
            }
        });
        sendJson(response, {released: pending.length});
        return;
    }
    if (url.pathname.startsWith('/media/')) {
        holdImageResponse(request, response, url.pathname + url.search);
        return;
    }
    if (url.pathname === '/__fixture/stats') {
        sendJson(response, {images: imageResponses.map(({path: requestPath, released, aborted, valid}) => ({path: requestPath, released, aborted, valid}))});
        return;
    }
    if (url.pathname === '/__fixture/release-image') {
        releaseImageResponse(response, url.searchParams.get('path') || '');
        return;
    }
    if (url.pathname === '/__fixture/fail-image') {
        failImageResponses(response, url.searchParams.get('path') || '');
        return;
    }

    const relative = url.pathname === '/' ? 'tests/fixtures/lightbox_race.html' : url.pathname.slice(1);
    const target = path.resolve(root, relative);
    if (
        !target.startsWith(root + path.sep)
        || (relative !== 'tests/fixtures/lightbox_race.html'
            && relative !== 'tests/fixtures/lightbox_content_fit.html'
            && relative !== 'tests/fixtures/lightbox_hdr_transition.html'
            && relative !== 'tests/fixtures/description-overlay-photos/nasa-frozen-lake.jpg'
            && !relative.startsWith('public/assets/'))
    ) {
        response.writeHead(404).end();
        return;
    }
    try {
        const body = await readFile(target);
        const contentType = relative.endsWith('.jpg') ? 'image/jpeg' : relative.endsWith('.html') ? 'text/html; charset=utf-8'
            : relative.endsWith('.css') ? 'text/css; charset=utf-8' : 'text/javascript; charset=utf-8';
        response.writeHead(200, {'Content-Type': contentType, 'Cache-Control': 'no-store'});
        response.end(body);
    } catch {
        response.writeHead(404).end();
    }
});

await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const fixtureUrl = `http://127.0.0.1:${server.address().port}/`;

/**
 * Read flat photograph patches from an actual browser-composited PNG.
 * @param {LightboxRaceBrowserControls} controls Owned fixture protocol operations.
 * @param {string} png Base64 screenshot bytes captured at the current checkpoint.
 * @returns {Promise<number[][]>} Ordered patches, each with mean red/green/blue levels.
 */
async function screenshotPatches(controls, png) {
    const patches = await controls.evaluate(`(async () => {
        const raster = new Image();
        raster.src = ${JSON.stringify(`data:image/png;base64,${png}`)};
        await raster.decode();
        const canvas = document.createElement('canvas');
        canvas.width = raster.naturalWidth;
        canvas.height = raster.naturalHeight;
        const context = canvas.getContext('2d');
        context.drawImage(raster, 0, 0);
        const ratio = raster.naturalWidth / innerWidth;
        if (ratio !== raster.naturalHeight / innerHeight) {
            throw new Error('Viewport screenshot must retain equal CSS-to-raster scale: '
                + JSON.stringify({raster: [raster.naturalWidth, raster.naturalHeight],
                    viewport: [innerWidth, innerHeight]}));
        }
        const radius = ${screenshotPatchRadius};
        const side = radius * 2 + 1;
        const points = JSON.parse(document.querySelector('[data-pixel-advance]')
            .dataset.pixelSamples);
        return points.map(point => {
            const x = Math.round(point.x * ratio) - radius;
            const y = Math.round(point.y * ratio) - radius;
            if (x < 0 || y < 0 || x + side > canvas.width
                || y + side > canvas.height) throw new Error('Patch outside screenshot');
            const pixels = context.getImageData(x, y, side, side).data;
            const channels = [0, 0, 0];
            for (let offset = 0; offset < pixels.length; offset += 4) {
                channels.forEach((value, channel) => {
                    channels[channel] = value + pixels[offset + channel];
                });
            }
            return channels.map(value => value / (side * side));
        });
    })()`);
    assert.ok(Array.isArray(patches) && patches.length > 0,
        'Screenshot must yield real photograph color patches');
    return patches;
}

/**
 * Drive native S entry and compare backing/colors across automatic crop handoffs.
 * @param {LightboxRaceBrowserControls} controls Owned screenshot and fixture controls.
 * @returns {Promise<void>} Resolves after both directions retain their rendered colors.
 */
async function interactPixels(controls) {
    const captures = new Map();
    const deadline = Date.now() + interactionDeadlineMs;
    while (Date.now() < deadline) {
        const phase = await controls.evaluate(
            `document.querySelector('[data-pixel-advance]')?.dataset.pixelPhase || ''`);
        if (typeof phase === 'string' && phase && !captures.has(phase)) {
            if (phase === 'manual-s') {
                captures.set(phase, []);
                await controls.key('keyDown', 's');
                await controls.key('keyUp', 's');
                await controls.evaluate(
                    `document.querySelector('[data-pixel-advance]').click()`);
                continue;
            }
            const png = await controls.captureScreenshot({fullPage: false});
            const patches = await screenshotPatches(controls, png);
            captures.set(phase, patches);
            // The final patch is outside both landscape image fits and the HUD.
            // Its exact 5/5/5 backing must survive mid-fade as well as handoff.
            const backing = patches[patches.length - 1];
            if (backing.some(channel => Math.abs(channel - fullscreenBackingChannel)
                > handoffChannelTolerance)) {
                const diagnostics = await controls.evaluate(`({
                    viewport: [innerWidth, innerHeight],
                    fullscreen: document.fullscreenElement?.className || '',
                    shell: document.querySelector('[data-lightbox]').getBoundingClientRect().toJSON(),
                    outgoing: document.querySelector('[data-lightbox-zoom-surface]').getBoundingClientRect().toJSON(),
                    incoming: document.querySelector('.lightbox-transition-image')?.getBoundingClientRect().toJSON() || null,
                    clip: document.querySelector('.lightbox-transition-image')?.style.clipPath || '',
                    samples: document.querySelector('[data-pixel-advance]').dataset.pixelSamples,
                    capture: 'viewport'
                })`);
                const evidenceRoot = path.join(root, 'cache', 'test-audit');
                await mkdir(evidenceRoot, {recursive: true});
                const evidencePath = path.join(evidenceRoot,
                    `lightbox-backing-${process.pid}.png`);
                await writeFile(evidencePath, Buffer.from(png, 'base64'));
                assert.fail(`${phase}: gallery must never show through fullscreen backing; `
                    + `RGB=${JSON.stringify(backing)}; ${JSON.stringify(diagnostics)}; `
                    + `screenshot=${evidencePath}`);
            }
            if (phase.startsWith('stable-')) {
                const covered = captures.get(phase.replace('stable-', 'covered-'));
                assert.ok(covered, 'The opaque cover must be captured before its live image');
                assert.equal(patches.length, covered.length,
                    'Both screenshots must sample the same photograph patches');
                for (const [patch, channels] of patches.entries()) {
                    for (const [channel, value] of channels.entries()) {
                        assert.ok(Math.abs(value - covered[patch][channel])
                            <= handoffChannelTolerance,
                        `${phase} patch ${patch} channel ${channel}: cover `
                            + `${covered[patch][channel]}, live ${value}`);
                    }
                }
                console.log(`Slideshow pixel evidence ${phase}: ${JSON.stringify(patches)}`);
            }
            await controls.evaluate(
                `document.querySelector('[data-pixel-advance]').click()`);
            if (phase === 'stable-1') return;
        }
        await new Promise(resolve => setTimeout(resolve, interactionPollMs));
    }
    const diagnostics = await controls.evaluate(`(() => {
        const viewer = document.querySelector('[data-lightbox]');
        const advance = document.querySelector('[data-pixel-advance]');
        const incoming = viewer?.querySelector('.lightbox-transition-image');
        const activeImage = viewer?.querySelector('[data-lightbox-img]');
        const opacity = element => element
            ? getComputedStyle(element).opacity : null;
        return {
            page: location.pathname + location.search,
            phase: advance?.dataset.pixelPhase || '',
            result: document.querySelector('#results')?.textContent || '',
            captured: ${JSON.stringify([...captures.keys()])},
            fullscreenMode: document.fullscreenElement === viewer ? 'native'
                : viewer?.classList.contains('is-css-fullscreen')
                    || viewer?.classList.contains('is-fullscreen') ? 'css' : 'windowed',
            fullscreenElement: document.fullscreenElement?.className || '',
            viewerHidden: viewer?.hidden ?? null,
            viewerClasses: viewer?.className || '',
            slideshowPressed: viewer?.querySelector(
                '[data-lightbox-action="slideshow"]')?.getAttribute('aria-pressed') || '',
            activeImageId: activeImage?.dataset.lightboxImageId || '',
            incomingImageId: incoming?.dataset.lightboxImageId || '',
            incomingOpacity: opacity(incoming),
            outgoingOpacity: opacity(viewer?.querySelector(
                '[data-lightbox-zoom-surface]')),
            incomingAnimations: incoming?.getAnimations().map(animation => ({
                property: animation.transitionProperty || '',
                state: animation.playState,
            })) || [],
            pixelSamples: advance?.dataset.pixelSamples || '',
            nativeFullscreenAttempt:
                window.lightboxFullscreenAttemptDiagnostics || null,
        };
    })()`);
    throw new Error(`Slideshow pixel checkpoints incomplete: ${JSON.stringify(diagnostics)}`);
}

/** Run the existing keyboard, viewport and slideshow race scenarios.
 * @returns {Promise<void>} Resolves after all non-HDR fixture journeys finish.
 */
async function verifyViewerRaces() {
    let fullscreenScreenshotPath = '';
    let fullscreenEvidence = null;
    /** Send trusted keyboard input when the production fixture reaches each active-viewer checkpoint.
     * @param {LightboxRaceBrowserControls} controls Protocol utilities used to inspect the fixture and dispatch trusted keys.
     * @returns {Promise<void>} Resolves after the fixture reaches its terminal success marker.
     */
    async function interact(controls) {
        const {evaluate, captureScreenshot, key} = controls;
        const actions = new Map([
            ['normal-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['normal-enter', async () => { await key('keyDown', 'Enter'); await key('keyUp', 'Enter'); }],
            ['normal-reopen-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['normal-escape', async () => { await key('keyDown', 'Escape'); await key('keyUp', 'Escape'); }],
            ['normal-next', async () => evaluate('document.querySelector(\'[data-lightbox-action="next"]\').click()')],
            ['normal-next-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['normal-next-escape', async () => { await key('keyDown', 'Escape'); await key('keyUp', 'Escape'); }],
            ['fullscreen-f', async () => { await key('keyDown', 'f'); await key('keyUp', 'f'); }],
            ['fullscreen-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['fullscreen-enter', async () => { await key('keyDown', 'Enter'); await key('keyUp', 'Enter'); }],
            ['fullscreen-reopen-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['fullscreen-stale-reopen-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['fullscreen-reject-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['fullscreen-stale-reject-reopen-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['fullscreen-escape', async () => { await key('keyDown', 'Escape'); await key('keyUp', 'Escape'); }],
            ['fullscreen-outside-t', async () => { await key('keyDown', 'Shift'); await key('keyDown', 't'); await key('keyUp', 't'); await key('keyUp', 'Shift'); }],
            ['fullscreen-exit', async () => { await key('keyDown', 'Escape'); await key('keyUp', 'Escape'); }],
            ['viewer-close', async () => { await key('keyDown', 'Escape'); await key('keyUp', 'Escape'); }],
        ]);
        const completed = new Set();
        const deadline = Date.now() + interactionDeadlineMs;
        while (Date.now() < deadline) {
            const phase = await evaluate('window.quickTagInputPhase || ""');
            if (phase === 'quick-tag-done') return;
            const action = actions.get(phase);
            if (action && !completed.has(phase)) {
                completed.add(phase);
                await action();
                if (phase === 'fullscreen-t') {
                    fullscreenEvidence = await evaluate(`({
                        mode: document.fullscreenElement === document.querySelector('[data-lightbox]') ? 'native' : 'application',
                        fullscreenElement: document.fullscreenElement?.className || '',
                        viewerClasses: document.querySelector('[data-lightbox]')?.className || '',
                        popupParent: document.querySelector('[data-quick-photo-tag-popover]')?.parentElement?.className || '',
                        popup: (() => { const rect = document.querySelector('[data-quick-photo-tag-popover]').getBoundingClientRect(); return {left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom}; })(),
                        viewport: {width: innerWidth, height: innerHeight},
                    })`);
                    const screenshot = await captureScreenshot();
                    fullscreenScreenshotPath = path.join(os.tmpdir(), 'php-gallery-lightbox-quick-tag-fullscreen.png');
                    await writeFile(fullscreenScreenshotPath, Buffer.from(screenshot, 'base64'));
                }
            }
            await new Promise(resolve => setTimeout(resolve, interactionPollMs));
        }
        const diagnostics = await evaluate(`({phase: window.quickTagInputPhase, readyState: document.readyState,
            result: document.querySelector('#results')?.textContent || '',
            errors: window.quickTagFixtureErrors || [],
            fullscreenMode: window.quickTagFullscreenMode || 'not-entered',
            keyboardLock: window.quickTagKeyboardLockDiagnostics || null,
            viewerHidden: document.querySelector('[data-lightbox]')?.hidden ?? null,
            activeTitle: document.querySelector('[data-lightbox-title]')?.textContent || ''})`);
        throw new Error(`Fixture did not complete trusted keyboard phases: ${[...completed].join(', ')}; diagnostics=${JSON.stringify(diagnostics)}`);
    }

    /** Run the isolated synthetic-media page in the owned Chromium profile. */
    const {result, exitCode} = await runHeadlessBrowserFixture(executable, fixtureUrl, 'lightbox-race-profile-', {
        timeoutMs: 45000,
        viewport: {width: 1280, height: 900},
        interact,
    });
    console.log(result || 'Browser left the lightbox race fixture without a result.');
    console.log(`Fullscreen evidence: ${JSON.stringify(fullscreenEvidence)}; screenshot: ${fullscreenScreenshotPath || 'not captured'}`);
    assert.equal(exitCode, 0, 'Browser process must finish successfully');
    assert.ok(result?.includes('BROWSER PASS'), 'Lightbox race fixture must complete all assertions');
    // Cover the production cascade with widescreen and narrow portrait stages.
    // Type: Array<{width:number,height:number}>. Units: CSS pixels.
    // Scope: content-fit fixture only. Consumers: runHeadlessBrowserFixture.
    // Rationale: 1440x900 and 390x844 straddle the public mobile layout boundary.
    const contentFitViewports = [
        {width: 1440, height: 900},
        {width: 390, height: 844},
    ];
    for (const viewport of contentFitViewports) {
        const contentFit = await runHeadlessBrowserFixture(executable,
            `${fixtureUrl}tests/fixtures/lightbox_content_fit.html`,
            'lightbox-content-fit-profile-', {viewport});
        console.log(contentFit.result);
        assert.equal(contentFit.exitCode, 0, 'Content-fit browser must exit successfully');
        assert.ok(contentFit.result?.includes('BROWSER PASS'),
            'Content-fit fixture must pass at each supported layout');
        const pixels = await runHeadlessBrowserFixture(executable,
            `${fixtureUrl}tests/fixtures/lightbox_content_fit.html?pixels`,
            'lightbox-handoff-pixels-profile-', {viewport, interact: interactPixels});
        console.log(pixels.result);
        assert.equal(pixels.exitCode, 0, 'Pixel-comparison browser must exit successfully');
        assert.ok(pixels.result?.includes('BROWSER PASS'),
            'Cropped/original handoffs must retain their actual rendered colors');
    }
    // Both physical and Smart metadata must retain the native/touch journeys.
    for (const smart of ['', '&smart']) {
        const nativePixels = await runHeadlessBrowserFixture(executable,
            `${fixtureUrl}tests/fixtures/lightbox_content_fit.html?pixels&native${smart}`,
            'lightbox-native-background-profile-', {
                viewport: contentFitViewports[0], interact: interactPixels,
            });
        console.log(nativePixels.result);
        assert.equal(nativePixels.exitCode, 0, 'Native slideshow browser must exit successfully');
        assert.ok(nativePixels.result?.includes('BROWSER PASS'),
            'Plain photo opening followed by trusted S must retain native fullscreen backing');
        const touchPixels = await runHeadlessBrowserFixture(executable,
            `${fixtureUrl}tests/fixtures/lightbox_content_fit.html?pixels&touch${smart}`,
            'lightbox-touch-background-profile-', {
                viewport: contentFitViewports[1], touchEmulation: true,
                interact: interactPixels,
            });
        console.log(touchPixels.result);
        assert.equal(touchPixels.exitCode, 0, 'Touch slideshow browser must exit successfully');
        assert.ok(touchPixels.result?.includes('BROWSER PASS'),
            'Touch swipe styling must preserve both slideshow opacity transitions');
    }

}

try {
    if (auditEnabled) {
        const output = path.join(root, 'cache/test-audit/lightbox-interrupt-audit');
        await mkdir(output, {recursive: true});
        const baseUrl = `${fixtureUrl}tests/fixtures/lightbox_hdr_transition.html?benchmark_token=lightbox-hdr-fixture`;
        const cases = [
            {case: 'near-complete-reverse', mode: 'audit-network', cadence: '250', link: 'slow',
                steps: '2,3,2', controlled: 'near-complete', largePreview: '1'},
            {case: 'preload-overlap', mode: 'audit-network', cadence: '250', link: 'slow',
                steps: '3', controlled: 'overlap', largePreview: '1'},
            {case: 'foreground-solo', mode: 'audit-network', cadence: '250', link: 'slow',
                steps: '3', controlled: 'solo', largePreview: '1'},
            {case: 'ready-c', mode: 'audit-visual', steps: '2,3', readyC: '1'},
            {case: 'nearby-tail-overlap', mode: 'audit-network', cadence: '250', link: 'slow',
                steps: '2,3', controlled: 'near-tail', largePreview: '1'},
            {"case": "250-cold", "mode": "audit-network", "cadence": "250", "link": "normal", "steps": "2,3,4,5,6,7,8,9"},
            {"case": "250-warm", "mode": "audit-network", "cadence": "250", "link": "normal", "steps": "2,3,4,5,6,7,8,9", "media": "250-cold"},
            {"case": "50-cold", "mode": "audit-network", "cadence": "50", "link": "slow", "steps": "2,3,4,5,4,3,4,5,6,7,8,9,10,11,12,13"},
            {"case": "50-warm", "mode": "audit-network", "cadence": "50", "link": "slow", "steps": "2,3,4,5,4,3,4,5,6,7,8,9,10,11,12,13", "media": "50-cold"},
            {"case": "250-reverse", "mode": "audit-network", "cadence": "250", "link": "slow", "steps": "2,3,4,5,4,3,4,5,6,7"},
            {"case": "1000-cold", "mode": "audit-network", "cadence": "1000", "link": "normal", "steps": "2,3,4,5"},
            {"case": "3000-cold", "mode": "audit-network", "cadence": "3000", "link": "normal", "steps": "2,3,4"},
            {"case": "3000-warm", "mode": "audit-network", "cadence": "3000", "link": "normal", "steps": "2,3,4", "media": "3000-cold"},
        ];
        try {
            const audit = await runHeadlessBrowserFixture(executable,
                `${baseUrl}&mode=audit-setup&case=setup`, 'lightbox-hdr-transition-profile-', {
                    viewport: {width: 1440, height: 900},
                    interact: async ({evaluate, key, readPage, captureScreenshot}) => {
                        const rasters = await evaluate(`(${capturePhoneRaster})(${JSON.stringify(phoneRaster)})`);
                        phoneMedia = assemblePhoneMedia(rasters);
                        auditNetworkPreview = Buffer.from(rasters.gain, 'base64');
                        await evaluate('window.lightboxAuditStarted = true');
                        let variants;
                        while (!variants) {
                            variants = await evaluate('window.lightboxAuditRastersResult ?? null');
                            if (!variants) await new Promise(resolve => setTimeout(resolve, interactionPollMs));
                        }
                        auditVisualMedia = variants.map(variant => ({...assemblePhoneMedia(variant, 0),
                            preview: Buffer.from(variant.preview, 'base64')}));
                        await writeFile(path.join(output, 'media.json'), JSON.stringify({
                            networkBytes: phoneMedia.hdr.length, networkDimensions: phoneRaster,
                            profiles: auditProfiles, chunkMs: auditChunkMs, cases,
                            networkPreviewBytes: auditNetworkPreview.length, networkPreviewDimensions: {width: 1008, height: 756},
                            visualBytes: auditVisualMedia.map(item => Object.fromEntries(
                                Object.entries(item).map(([kind, body]) => [kind, body.length]))),
                        }));
                        for (const scenario of cases) {
                            const url = `${baseUrl}&${new URLSearchParams(scenario)}`;
                            await evaluate(`setTimeout(() => location.replace(${JSON.stringify(url)}), 0)`);
                            const deadline = performance.now() + interactionDeadlineMs + 3000;
                            let fullscreenRequested = false;
                            let passed = false;
                            while (performance.now() < deadline) {
                                const state = await readPage(`(() => {
                                    const marker = document.querySelector('#results');
                                    return {id: marker?.dataset.hdrCase, input: marker?.dataset.hdrInput,
                                        shot: marker?.dataset.auditShot, result: marker?.textContent};
                                })()`);
                                if (state?.id === scenario.case) {
                                    if (state.input === 'fullscreen' && !fullscreenRequested) {
                                        fullscreenRequested = true;
                                        await key('keyDown', 'f');
                                        await key('keyUp', 'f');
                                    }
                                    if (state.shot) {
                                        const png = await captureScreenshot({fullPage: false});
                                        await writeFile(path.join(output, `${scenario.case}-${state.shot}.png`), Buffer.from(png, 'base64'));
                                        await evaluate("delete document.querySelector('#results').dataset.auditShot");
                                    }
                                    if (state.result.startsWith('BROWSER FAIL')) throw new Error(state.result);
                                    if (state.result.startsWith('BROWSER PASS')) {
                                        if (scenario.mode.startsWith('audit-')) {
                                            await writeFile(path.join(output, `${scenario.case}.json`),
                                                JSON.stringify(await evaluate('window.lightboxAuditEvidence')));
                                        }
                                        console.log(scenario.case, state.result);
                                        passed = true;
                                        break;
                                    }
                                }
                                await new Promise(resolve => setTimeout(resolve, interactionPollMs));
                            }
                            assert.ok(passed, `Timed out collecting ${scenario.case}`);
                            if (['near-complete', 'overlap', 'near-tail'].includes(scenario.controlled)) {
                                const neighboring = auditLedger.filter(record =>
                                    new URL(record.source, fixtureUrl).searchParams.get('case') === scenario.case
                                    && new URL(record.source, fixtureUrl).searchParams.get('photo') === '2');
                                assert.equal(neighboring.length, 1, 'The same neighboring bytes must not restart.');
                                assert.equal(neighboring[0].aborted, scenario.controlled === 'overlap',
                                    'Only the costly competing response should be aborted.');
                            }
                        }
                    },
                });
            assert.equal(audit.exitCode, 0);
        } finally {
            await writeFile(path.join(output, 'transfers.json'), JSON.stringify(auditLedger));
            clearInterval(auditTicker);
            server.closeAllConnections();
            server.close();
        }
    } else {
    if (!process.argv.includes('--neighbors')) await verifyViewerRaces();

    // Real gain-map and paired SDR bytes exercise the production CSS/module path.
    // The browser's SDR screenshot and dynamic-range query are diagnostics only;
    // neither is evidence of physical HDR output.
    const hdrScenarios = [
        {mode: 'cold'}, {mode: 'warm'}, {mode: 'zero'}, {mode: 'reduced-motion'},
        {mode: 'warm', dynamicRange: 'high', target: 'hdr'},
        {mode: 'warm', dynamicRange: 'high', target: 'sdr'},
        {mode: 'windowed-hdr', dynamicRange: 'high'}, {mode: 'slideshow'},
        {mode: 'fullscreen-ready-hdr', dynamicRange: 'high'},
        {mode: 'fullscreen-ready-hdr', dynamicRange: 'high', duringFade: '1'}, {mode: 'adaptive'},
        {mode: 'failure'}, {mode: 'progressive'}, {mode: 'preview-failure'}, {mode: 'native-progress'}, {mode: 'native-no-store', target: 'sdr'},
    ];
    const neighborScenarios = [
        {mode: 'neighbor-cacheable'}, {mode: 'neighbor-no-store'},
        {mode: 'neighbor-phone-sdr', phone: 'sdr'}, {mode: 'neighbor-phone-hdr', phone: 'hdr'},
        {mode: 'neighbor-constrained-screen', phone: 'screenshot', memory: '2'},
        {mode: 'neighbor-constrained-hdr', phone: 'hdr', memory: '2'},
    ];
    const scenarios = (process.argv.includes('--neighbors') ? neighborScenarios : [...hdrScenarios, ...neighborScenarios])
        .map((scenario, index) => {
            const parameters = new URLSearchParams(scenario);
            const caseId = String(index);
            if (scenario.phone) {
                const dimensions = scenario.phone === 'screenshot' ? screenshotRaster : phoneRaster;
                for (const [dimension, value] of Object.entries(dimensions)) parameters.set(dimension, String(value));
            }
            if (progressScreenshotDirectory && scenario.mode !== 'native-no-store') parameters.set('progress-screenshots', '1');
            parameters.set('case', caseId);
            parameters.set('benchmark_token', 'lightbox-hdr-fixture');
            return {caseId, parameters,
                url: `${fixtureUrl}tests/fixtures/lightbox_hdr_transition.html?${parameters}`};
        });
    const hdrTransition = await runHeadlessBrowserFixture(executable, scenarios[0].url,
        'lightbox-hdr-transition-profile-', {
            viewport: {width: 1440, height: 900},
            interact: async ({evaluate, key, readPage, captureScreenshot}) => {
                for (const [index, scenario] of scenarios.entries()) {
                    if (scenario.parameters.has('phone') && scenario.parameters.get('phone') !== 'screenshot' && !phoneMedia) {
                        const rasters = await evaluate(`(${capturePhoneRaster})(${JSON.stringify(phoneRaster)})`);
                        phoneMedia = assemblePhoneMedia(rasters);
                    }
                    if (index > 0) {
                        // Load a fresh owned document after the previous viewer
                        // closes. Schedule navigation after the DevTools result.
                        await evaluate(`setTimeout(() => location.replace(${JSON.stringify(scenario.url)}), 0)`);
                    }
                    const deadline = performance.now() + interactionDeadlineMs;
                    let result = '';
                    let fullscreenRequested = false;
                    while (performance.now() < deadline) {
                        const observed = await readPage(`(() => {
                            const marker = document.getElementById('results');
                            return {caseId: marker?.dataset.hdrCase, result: marker?.textContent,
                                input: marker?.dataset.hdrInput, checkpoint: marker?.dataset.progressScreenshot};
                        })()`);
                        if (observed?.caseId === scenario.caseId && observed.input === 'fullscreen' && !fullscreenRequested) {
                            fullscreenRequested = true;
                            await key('keyDown', 'f');
                            await key('keyUp', 'f');
                        }
                        if (progressScreenshotDirectory && observed?.caseId === scenario.caseId
                            && /^(?:current-(0|9|99|100)|windowed)$/.test(observed.checkpoint || '')) {
                            const screenshot = await captureScreenshot({fullPage: false});
                            await writeFile(path.join(progressScreenshotDirectory, `${observed.checkpoint}.png`),
                                Buffer.from(screenshot, 'base64'));
                            await evaluate("delete document.querySelector('#results').dataset.progressScreenshot");
                        }
                        if (observed?.caseId === scenario.caseId && /^BROWSER (PASS|FAIL)/.test(observed.result)) {
                            result = observed.result;
                            break;
                        }
                        await new Promise(resolve => setTimeout(resolve, interactionPollMs));
                    }
                    console.log(result);
                    assert.ok(result.startsWith('BROWSER PASS'),
                        `HDR transition fixture (${scenario.parameters}) must obey the authorized representation lifecycle`);
                }
            },
        });
    assert.equal(hdrTransition.exitCode, 0, 'HDR transition browser must exit successfully');
    assert.ok(hdrTransition.result?.startsWith('BROWSER PASS'),
        'HDR transition browser must retain the final document result');

    }
} finally {
    server.close();
}
