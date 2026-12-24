/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/artifact-transport.mjs
 * Module Type: Hosted Artifact Transport
 * Purpose: Authenticate and read complete bounded GitHub Actions artifact archives.
 * Responsibilities:
 *   - Verify provider metadata before and after archive retrieval
 *   - Verify complete archive bytes and bounded collection inventories
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {createHash} from 'node:crypto';
import {completionCount,recordOperation,measureOperation} from './release-completion-diagnostics.mjs';
import {api,observedSpawn} from './github-api-transport.mjs';
import {parseVerifiedZip} from './artifact-data.mjs';

/** Limit one authenticated artifact download to 60 seconds.
 * Type: number. Units: milliseconds. Scope: one GitHub CLI artifact read.
 * Consumers: downloadArchive. Rationale: preserve the existing bounded provider wait.
 */
const ARTIFACT_DOWNLOAD_TIMEOUT_MS=60000;
/** Keep the existing 32 MiB raw archive ceiling across metadata and parsing.
 * Type: number. Units: bytes. Scope: one authenticated provider artifact.
 * Consumers: downloadArchive and readCoverageArtifact.
 * Rationale: bound in-memory transport before processing provider-controlled bytes.
 */
const MAX_ARTIFACT_BYTES=32*1024*1024;
/** Keep provider collections to at most 100 records per page.
 * Type: number. Units: rows. Scope: one provider collection page.
 * Consumers: completeCollection. Rationale: use the provider's limit to minimize reads.
 */
const COLLECTION_PAGE_SIZE=100;
/** Preserve the five-page cap on complete provider collections.
 * Type: number. Units: pages. Scope: one provider collection.
 * Consumers: completeCollection. Rationale: bound discovery and reject truncation.
 */
const COLLECTION_MAX_PAGES=5;

/** Recursive server JSON data consumed by the artifact readers.
 * @typedef {null|boolean|number|string|JsonValue[]|{[key:string]:JsonValue}} JsonValue
 */
/** Read-only server and raw-archive adapters used by hermetic fixtures.
 * @typedef {{api?:function(string):JsonValue,download?:function(string,number):Buffer}} ArtifactAdapters
 */

/** Download complete artifact ZIP bytes through the authenticated GitHub CLI transport.
 * @param {string} repository Exact owner/repository identity.
 * @param {number} artifactId Positive provider artifact identity.
 * @returns {Buffer} Complete raw archive; nonzero, timeout or oversized responses throw.
 */
function downloadArchive(repository,artifactId) {
    const path=`repos/${repository}/actions/artifacts/${artifactId}/zip`;
    const started=performance.now();
    const result=observedSpawn('gh',['api',path],
        {encoding:null,timeout:ARTIFACT_DOWNLOAD_TIMEOUT_MS,maxBuffer:MAX_ARTIFACT_BYTES,shell:false});
    const complete=!result.error && result.status===0 && Buffer.isBuffer(result.stdout);
    recordOperation('transfer','download',performance.now()-started,complete?'success':'failure',complete?result.stdout.length:null);
    if (result.error || result.status!==0 || !Buffer.isBuffer(result.stdout)) {
        completionCount('download_attempts_unknown_bytes');
        throw new Error('BLOCKED complete hosted artifact transport failed.');
    }
    completionCount('downloads');
    completionCount('download_payload_bytes',result.stdout.length);
    return result.stdout;
}

/** Authenticate the bytes of a provider artifact whose entries are diagnostic only.
 * @param {string} repository Exact owner/repository.
 * @param {{id:number,size_in_bytes:number,digest:string}} metadata Independently verified provider metadata.
 * @param {ArtifactAdapters} adapters Optional provider download adapter.
 * @returns {void} Throws if archive size or SHA-256 differs.
 */
export function verifyDiagnosticArchive(repository,metadata,adapters) {
    if (metadata.size_in_bytes>MAX_ARTIFACT_BYTES) throw new Error('BLOCKED diagnostic archive exceeds size limit.');
    const bytes=(adapters.download ?? downloadArchive)(repository,metadata.id);
    if (!Buffer.isBuffer(bytes) || bytes.length!==metadata.size_in_bytes
        || 'sha256:'+createHash('sha256').update(bytes).digest('hex')!==metadata.digest) {
        throw new Error('BLOCKED diagnostic archive bytes differ from provider digest.');
    }
}

/** Authenticate one exact artifact and parse only its expected JSON files.
 * @param {string} repository Exact owner/repository identity.
 * @param {number} artifactId Positive provider artifact identity.
 * @param {string} runId Exact owning workflow run identity.
 * @param {string} expectedDigest Immutable provider archive SHA-256.
 * @param {string} name Exact artifact name.
 * @param {string[]} files Complete permitted entry names.
 * @param {ArtifactAdapters} [adapters={}] Optional isolated provider and raw-byte readers.
 * @returns {{entries:Map<string,Buffer>,provider:{artifact_id:number,artifact_digest:string,run_id:string}}} Verified in-memory bytes and independent provider identity.
 */
export function readCoverageArtifact(repository,artifactId,runId,expectedDigest,name,files,adapters={}) {
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository) || !Number.isSafeInteger(artifactId) || artifactId<1
        || !/^[1-9]\d*$/.test(runId) || !/^sha256:[a-f0-9]{64}$/.test(expectedDigest)) {
        throw new Error('BLOCKED malformed coverage artifact request.');
    }
    const call=adapters.api ?? api;
    const metadata=call(`repos/${repository}/actions/artifacts/${artifactId}`);
    if (metadata?.id!==artifactId || metadata.name!==name || metadata.expired!==false
        || metadata.digest!==expectedDigest || metadata.workflow_run?.id!==Number(runId)
        // A ZIP must contain a 22-byte end-of-central-directory record.
        || !Number.isSafeInteger(metadata.size_in_bytes) || metadata.size_in_bytes<22
        || metadata.size_in_bytes>MAX_ARTIFACT_BYTES) throw new Error('BLOCKED artifact provider metadata differs or expired.');
    const bytes=(adapters.download ?? downloadArchive)(repository,artifactId);
    if (bytes.length!==metadata.size_in_bytes) throw new Error('BLOCKED artifact provider byte count differs.');
    const entries=measureOperation('local','verify-extract-archive',()=>
        parseVerifiedZip(bytes,metadata.digest,{allowedNames:files,maxBytes:MAX_ARTIFACT_BYTES}));
    const after=call(`repos/${repository}/actions/artifacts/${artifactId}`);
    if (JSON.stringify(after)!==JSON.stringify(metadata)) throw new Error('BLOCKED artifact metadata changed while reading.');
    return {entries,provider:{artifact_id:artifactId,artifact_digest:metadata.digest,run_id:runId}};
}

/** Read complete bounded provider pages for one exact collection.
 * @param {function(string):JsonValue} call Read-only server adapter.
 * @param {string} path Provider collection endpoint without query parameters.
 * @param {string} key Array property in the provider response.
 * @param {string} [query=''] Additional literal query string such as filter=all.
 * @returns {JsonValue[]} Complete uniquely identified rows; truncated or changing inventories throw.
 */
export function completeCollection(call,path,key,query='') {
    const rows=[],ids=new Set();
    let total=null;
    for (let page=1;page<=COLLECTION_MAX_PAGES;page++) {
        const data=call(path+`?per_page=${COLLECTION_PAGE_SIZE}&page=${page}`+(query?'&'+query:''));
        if (!Number.isSafeInteger(data?.total_count) || data.total_count<0
            || data.total_count>COLLECTION_MAX_PAGES*COLLECTION_PAGE_SIZE
            || total!==null && data.total_count!==total || !Array.isArray(data[key])
            || data[key].length!==Math.min(COLLECTION_PAGE_SIZE,data.total_count-rows.length)) {
            throw new Error('BLOCKED coverage provider collection is incomplete or changed.');
        }
        total=data.total_count;
        for (const row of data[key]) {
            if (!Number.isSafeInteger(row?.id) || row.id<1 || ids.has(row.id)) {
                throw new Error('BLOCKED duplicate or malformed coverage provider row.');
            }
            ids.add(row.id);rows.push(row);
        }
        if (rows.length===total) return rows;
    }
    throw new Error('BLOCKED coverage provider collection exceeds its bound.');
}
