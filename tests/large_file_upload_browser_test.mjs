/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/large_file_upload_browser_test.mjs
 * Module Type: Regression Test
 * Purpose: Exercise production large-original upload requests in Chromium.
 * Responsibilities: Verify bounded fragments, resizing and lost-result recovery at desktop and narrow widths.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {runHeadlessBrowserFixture} from './support/headless_browser_fixture.mjs';

/** Configure a small deterministic fragment budget.
 * Type: number. Units: bytes. Scope: one browser fixture fragment.
 * Consumers: browser capabilities and multipart assertions.
 * Rationale: exercise fragmentation and bounded retries with a tiny source.
 */
const fragmentBudget = 32;

/** Reserve room for the exact multipart metadata used by the browser.
 * Type: number. Units: bytes. Scope: one fixture HTTP request.
 * Consumers: multipart handler's request-size assertion.
 * Rationale: four KiB fits the boundary, filenames and all semantic fields.
 */
const multipartReserve = 4096;

/** Compare the existing progress surface at desktop and narrow widths.
 * Type: Array<{width:number,height:number}>. Units: CSS pixels.
 * Scope: required browser fragment fixture viewports.
 * Consumers: runHeadlessBrowserFixture.
 * Rationale: exercise progress at representative desktop and mobile widths.
 */
const viewports = [{width:1280,height:900}, {width:390,height:844}];

const original = Buffer.from('%PDF-1.4\nFragmentation test bytes 0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ\n%%EOF\n');
const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');
const browser = process.argv[2];
assert.ok(browser && browser !== 'disabled', 'Required Chromium executable is unavailable.');

/**
 * Render one form with the production module's server-owned upload capabilities.
 * @param {number} galleryId Synthetic writable gallery selected by this journey.
 * @returns {string} Loopback fixture loading the real browser upload module.
 */
function fixtureHtml(galleryId) {
    const config = JSON.stringify({
        endpoint: '/upload', original_session_url: '/session',
        original_request_bytes: fragmentBudget,
        fragment_bytes: fragmentBudget,
        original_session_epoch: Math.floor(Date.now() / 1000),
    });
    return '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        + '<main><form data-gallery-upload-form><input type="hidden" name="csrf_token" value="expired">'
        + '<input data-browser-upload-toggle data-browser-upload-config=\'' + config + '\'>'
        + '<progress max="100"></progress><p id="results">Starting</p></form></main>'
        + '<script type="module">'
        + 'import {uploadLargeOriginal} from "/modules/large-file-upload.js";'
        + 'const form = document.querySelector("form"), progress = form.querySelector("progress");'
        + 'const output = document.getElementById("results"), phases = [];'
        + 'const file = new File([' + JSON.stringify(original.toString()) + '], "fixture.pdf", {type:"application/pdf"});'
        + 'try {const result = await uploadLargeOriginal(form, file, {kind:"pdf", galleryId:' + galleryId
        + ', progress:form, onProgress:s => phases.push(s)}, {});'
        + 'if (result.document_id !== "committed" || !phases.some(value => value.phase === "finalizing")'
        + ' || !phases.some(value => value.uploadedBytes === file.size)'
        + ' || progress.getBoundingClientRect().right > window.innerWidth)'
        + ' throw new Error("Missing progress or canonical result");'
        + 'output.textContent = "BROWSER PASS";}'
        + 'catch (error) {output.textContent = "BROWSER FAIL " + error.message;}'
        + '</script>';
}

/** Verify and decode the fixture's small real multipart body.
 * @param {import('node:http').IncomingMessage} request Loopback upload request.
 * @returns {Promise<FormData>} Browser-generated multipart fields and fragment.
 */
async function multipart(request) {
    const contentLength = Number(request.headers['content-length'] || 0);
    assert.ok(contentLength > 0 && contentLength <= multipartReserve + fragmentBudget);
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    return new Request('http://127.0.0.1/upload', {
        method: 'POST', headers: request.headers, body: Buffer.concat(chunks),
    }).formData();
}

/** Return a response matching the authenticated application's transport envelope.
 * @param {import('node:http').ServerResponse} response Loopback response stream.
 * @param {number} status HTTP status.
 * @param {Record<string,unknown>} fields Transfer progress or failure details.
 * @returns {void} Writes the JSON result.
 */
function reply(response, status, fields) {
    response.writeHead(status, {'content-type':'application/json'});
    response.end(JSON.stringify({ok: status < 400, ...fields}));
}

const transfers = new Map();
let serverFailure = null;
const server = createServer(async (request, response) => {
    try {
        const url = new URL(request.url, 'http://127.0.0.1');
        if (url.pathname === '/') {
            response.writeHead(200, {'content-type':'text/html'}).end(fixtureHtml(Number(url.searchParams.get('gallery'))));
            return;
        }
        if (url.pathname === '/session') {
            response.writeHead(200, {'content-type':'text/html'}).end(
                '<form data-gallery-upload-form><input type="hidden" name="csrf_token" value="refreshed"></form>',
            );
            return;
        }
        if (/^\/modules\/[a-z0-9_-]+\.js$/.test(url.pathname)) {
            const file = new URL('../public/assets/gallery-modules/' + url.pathname.split('/').pop(), import.meta.url);
            response.writeHead(200, {'content-type':'text/javascript'}).end(await readFile(file));
            return;
        }
        if (url.pathname !== '/upload') {
            response.writeHead(404).end();
            return;
        }
        const data = await multipart(request);
        if (data.get('csrf_token') !== 'refreshed') {
            reply(response, 403, {error_code:'upload_csrf'});
            return;
        }
        const action = data.get('large_file_action');
        const galleryId = Number(data.get('gallery_id'));
        if (action === 'begin') {
            assert.equal(data.get('sha256'), sha256(original));
            assert.match(data.get('upload_id'), /^[a-f0-9]{64}$/);
            if (!transfers.has(galleryId)) {
                transfers.set(galleryId, {id:data.get('upload_id'), accepted:Buffer.alloc(0),
                    resized:false, finalizeCount:0, completedStatusCount:0, commits:0});
            }
            reply(response, 200, {state:'receiving', next_offset:0});
            return;
        }
        const transfer = transfers.get(galleryId);
        assert.equal(data.get('upload_id'), transfer.id);
        if (action === 'status') {
            if (transfer.commits === 0) {
                reply(response, 200, {state:'receiving', next_offset:transfer.accepted.length});
            } else {
                transfer.completedStatusCount++;
                reply(response, 200, {state:'completed', next_offset:original.length,
                    result:{ok:true, document_id:'committed', mutation:{type:'gallery.pdf.upload'}}});
            }
            return;
        }
        if (action === 'fragment') {
            const fragment = Buffer.from(await data.get('fragment').arrayBuffer());
            const offset = Number(data.get('offset'));
            assert.equal(offset, transfer.accepted.length);
            assert.equal(data.get('fragment_sha256'), sha256(fragment));
            assert.ok(fragment.length <= fragmentBudget);
            if (!transfer.resized) {
                transfer.resized = true;
                reply(response, 413, {error_code:'upload_chunk_too_large', retryable:true});
                return;
            }
            assert.ok(fragment.length <= fragmentBudget / 2);
            transfer.accepted = Buffer.concat([transfer.accepted, fragment]);
            reply(response, 200, {state:'receiving', next_offset:transfer.accepted.length});
            return;
        }
        assert.equal(action, 'finalize');
        assert.deepEqual(transfer.accepted, original);
        transfer.finalizeCount++;
        if (transfer.commits === 0) {
            transfer.commits++;
            response.destroy();
            return;
        }
        reply(response, 200, {state:'completed', next_offset:original.length,
            result:{ok:true, document_id:'committed', mutation:{type:'gallery.pdf.upload'}}});
    } catch (error) {
        serverFailure = error;
        if (!response.headersSent) reply(response, 500, {error_code:'fixture_failed'});
        else response.end();
    }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
try {
    for (const [index, viewport] of viewports.entries()) {
        const galleryId = index + 1;
        const url = 'http://127.0.0.1:' + server.address().port + '/?gallery=' + galleryId;
        const result = await runHeadlessBrowserFixture(browser, url, 'large-upload-', {viewport});
        if (serverFailure) throw serverFailure;
        assert.match(result.result, /^BROWSER PASS/);
        const transfer = transfers.get(galleryId);
        assert.ok(transfer.resized);
        assert.ok(transfer.finalizeCount + transfer.completedStatusCount >= 2);
        assert.equal(transfer.commits, 1);
    }
    console.log('Large-file browser regression passed at desktop and narrow widths.');
} finally {
    await new Promise(resolve => server.close(resolve));
}
