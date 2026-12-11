/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/integration-retained-capacity.mjs
 * Module Type: Protected Integration Evidence Binding
 * Purpose: Recover the original capacity decision and artifact for an identical sealed candidate.
 * Responsibilities: Keep the original run and attempt for read-only reauthentication under frozen develop.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

import {isDeepStrictEqual} from 'node:util';
import {loadFeatureExecution} from './feature-qualification.mjs';

/**
 * Original capacity gate evidence, distinct from the integration run that reuses it.
 * @typedef {{report:Record<string,unknown>,artifact_id:number,digest:string,run_id:string,run_attempt:string}} RetainedCapacityBinding
 */

/** Read the digest, origin and exact candidate from an authenticated execution seal.
 * @param {Record<string,unknown>} record Previously verified integration execution record.
 * @param {{candidate:string,base:string,branch:string}} request Exact current source and develop lease.
 * @returns {RetainedCapacityBinding} Original artifact binding for the frozen develop verifier.
 */
function capacityBinding(record,request) {
    const report=record.log_capacity;
    const artifact=record.log_capacity_impact_artifact;
    const run_id=artifact?.run_id ?? record.run_id;
    const run_attempt=artifact?.run_attempt ?? record.run_attempt;
    if (record.source_branch!==request.branch || report?.candidate_sha!==request.candidate
        || report?.base_sha!==request.base || !Number.isSafeInteger(artifact?.artifact_id) || artifact.artifact_id<1
        || !/^sha256:[a-f0-9]{64}$/.test(artifact.digest ?? '')
        || !/^[1-9]\d*$/.test(run_id ?? '') || !/^[1-9]\d*$/.test(run_attempt ?? '')) {
        throw new Error('BLOCKED sealed capacity decision or original artifact binding is missing or does not match the candidate.');
    }
    return {report,artifact_id:artifact.artifact_id,digest:artifact.digest,run_id,run_attempt};
}

/** Resolve the original capacity record without dispatching qualification or changing refs.
 * @param {string} repository Exact owner/repository.
 * @param {string} sealedRun Authorized publish-only recovery input naming the retained execution.
 * @param {{candidate:string,tree:string,base:string,branch:string}} request Exact target and its immutable tree.
 * @param {import('./coverage-artifacts.mjs').ArtifactAdapters} adapters Authenticated provider and artifact transports.
 * @param {typeof loadFeatureExecution} [readExecution=loadFeatureExecution] Exact seal reader, injectable for focused fixtures.
 * @returns {RetainedCapacityBinding} Original source for the protected read-only capacity verification.
 */
export function loadRetainedCapacityBinding(repository,sealedRun,request,adapters,readExecution=loadFeatureExecution) {
    const {record}=readExecution(repository,sealedRun,request,adapters);
    const retained=capacityBinding(record,request);
    if (retained.run_id===sealedRun) {
        if (retained.run_attempt!==record.run_attempt) {
            throw new Error('BLOCKED sealed capacity artifact attempt differs from its original execution.');
        }
        return retained;
    }
    const original=readExecution(repository,retained.run_id,request,adapters).record;
    if (original.run_id!==retained.run_id || original.run_attempt!==retained.run_attempt
        || !isDeepStrictEqual(capacityBinding(original,request),retained)) {
        throw new Error('BLOCKED recovered capacity binding differs from the original authenticated seal.');
    }
    return retained;
}
