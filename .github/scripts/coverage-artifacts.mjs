/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/coverage-artifacts.mjs
 * Module Type: Hosted Coverage Artifact Reader
 * Purpose: Supply authenticated integration and BASIC release evidence to release consumers.
 * Responsibilities:
 *   - Select the latest exact-A integration identity before accepting its result
 *   - Verify provider artifact metadata, complete ZIP bytes and central BASIC report binding
 *   - Keep all evidence reads free of candidate execution and ref writes
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {createHash} from 'node:crypto';
import {readCoverageArtifact} from './artifact-transport.mjs';
import {bindBasicReleaseDelta} from './release-delta.mjs';

/** Recursive server JSON data consumed by the artifact readers.
 * @typedef {null|boolean|number|string|JsonValue[]|{[key:string]:JsonValue}} JsonValue
 */
/** Read-only server and raw-archive adapters used by hermetic fixtures.
 * @typedef {{api?:function(string):JsonValue,download?:function(string,number):Buffer}} ArtifactAdapters
 */
/** Authenticated artifact payload and independent provider metadata.
 * @typedef {{payload:JsonValue,provider:{artifact_id:number,artifact_digest:string,run_id:string}}} ArtifactEvidence
 */

export {completeCollection,readCoverageArtifact} from './artifact-transport.mjs';

export {loadIntegrationQualification,loadDevelopSource} from './integration-evidence-reader.mjs';

/** Authenticate exact integration and BASIC delta transports for a schema-3 release consumer.
 * @param {import('./release-promotion.mjs').ReleaseRecord} record Exact retained release qualification record.
 * @param {ArtifactAdapters} adapters Optional isolated server and archive transports.
 * @returns {{integrationEvidence?:ArtifactEvidence,deltaEvidence?:ArtifactEvidence}} Empty adapters for legacy schemas; both authenticated payload/provider pairs for schema 3.
 */
export function loadReleaseCoverage(record,adapters={}) {
    if (record.lifecycle_schema!==3) return {};
    const integration=record.integration,delta=record.delta;
    if (!integration || !delta) throw new Error('BLOCKED schema-3 coverage identities are missing.');
    const first=readCoverageArtifact(record.repository,integration.artifact_id,integration.run_id,
        integration.artifact_sha256,'develop-integration-record',['develop-integration.json'],adapters);
    const second=readCoverageArtifact(record.repository,delta.artifact_id,record.run_id,
        delta.artifact_sha256,'release-delta-evidence',['release-delta.json','basic-report.json'],adapters);
    const decode=bytes=>JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(bytes));
    const payload=decode(second.entries.get('release-delta.json'));
    const report=second.entries.get('basic-report.json');
    if (payload.basic_report_sha256!=='sha256:'+createHash('sha256').update(report).digest('hex')) {
        throw new Error('BLOCKED BASIC report bytes differ from the retained delta proof.');
    }
    bindBasicReleaseDelta(payload,new TextDecoder('utf-8',{fatal:true}).decode(report));
    return {integrationEvidence:{payload:decode(first.entries.get('develop-integration.json')),provider:first.provider},
        deltaEvidence:{payload,provider:second.provider}};
}
