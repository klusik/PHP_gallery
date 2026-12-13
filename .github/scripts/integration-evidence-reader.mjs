/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/integration-evidence-reader.mjs
 * Module Type: Protected Integration Evidence Reader
 * Purpose: Locate and authenticate the retained exact-A integration proof from GitHub provider records.
 * Responsibilities:
 *   - Bind successful check, workflow attempt and artifact identity to the exact candidate
 *   - Verify the original evidence payload under the protected integration verifier
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {api} from './github-api-transport.mjs';
import {integrationCheckBinding} from './release-owner-authorization.mjs';
import {completeCollection,readCoverageArtifact} from './artifact-transport.mjs';
import {verifyIntegrationEvidence} from './integration-evidence.mjs';

/** Recursive server JSON data consumed by integration evidence validation.
 * @typedef {null|boolean|number|string|JsonValue[]|{[key:string]:JsonValue}} JsonValue
 */
/** Read-only server and raw-archive adapters used by hermetic fixtures.
 * @typedef {{api?:function(string):JsonValue,download?:function(string,number):Buffer}} ArtifactAdapters
 */
/** Authenticated artifact payload and independent provider metadata.
 * @typedef {{payload:JsonValue,provider:{artifact_id:number,artifact_digest:string,run_id:string}}} ArtifactEvidence
 */

/** Load and independently validate the newest retained exact-A integration proof.
 * @param {string} repository Exact owner/repository identity.
 * @param {string} candidate Exact integrated develop A SHA selected by the immutable release origin.
 * @param {ArtifactAdapters} adapters Optional isolated server and archive transports.
 * @returns {{identity:{candidate_sha:string,candidate_tree:string,workflow_sha:string,workflow_path:string,run_id:string,run_attempt:string,check_run_id:number,artifact_id:number,artifact_sha256:string},evidence:ArtifactEvidence}} Verified record identity and authenticated transport; missing or red latest proof throws.
 */
export function loadIntegrationQualification(repository,candidate,adapters={}) {
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository) || !/^[a-f0-9]{40}$/.test(candidate)) {
        throw new Error('BLOCKED malformed integration evidence lookup.');
    }
    const call=adapters.api ?? api;
    const checks=completeCollection(call,`repos/${repository}/commits/${candidate}/check-runs`,'check_runs','filter=all');
    const relevant=checks.filter(check=>check.name==='Develop integration qualification'
        && check.head_sha===candidate && check.app?.id===15368 && integrationCheckBinding(check.external_id)?.sha===candidate)
        .sort((left,right)=>{
            const a=integrationCheckBinding(left.external_id),b=integrationCheckBinding(right.external_id);
            return Number(b.runId)-Number(a.runId) || b.attempt-a.attempt || right.id-left.id;
        });
    const selected=relevant[0],binding=integrationCheckBinding(selected?.external_id);
    if (!binding || selected.status!=='completed' || selected.conclusion!=='success'
        || relevant.filter(check=>check.external_id===selected.external_id).length!==1) {
        throw new Error('BLOCKED newest retained integration qualification is missing, ambiguous or red.');
    }
    const run=call(`repos/${repository}/actions/runs/${binding.runId}`);
    if (run?.run_attempt!==binding.attempt || run.status!=='completed' || run.conclusion!=='success') {
        throw new Error('BLOCKED integration attempt is superseded, unfinished or red.');
    }
    const artifacts=completeCollection(call,`repos/${repository}/actions/runs/${binding.runId}/artifacts`,'artifacts');
    const retained=artifacts.filter(artifact=>artifact.name==='develop-integration-record');
    if (retained.length!==1) throw new Error('BLOCKED integration artifact is missing or ambiguous.');
    const artifact=retained[0];
    const transport=readCoverageArtifact(repository,artifact.id,binding.runId,artifact.digest,
        'develop-integration-record',['develop-integration.json'],adapters);
    const payload=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(transport.entries.get('develop-integration.json')));
    const identity={candidate_sha:candidate,candidate_tree:payload.candidate_tree,
        workflow_sha:payload.workflow_sha,workflow_path:payload.workflow_path,run_id:binding.runId,
        run_attempt:String(binding.attempt),check_run_id:selected.id,artifact_id:artifact.id,artifact_sha256:artifact.digest};
    const evidence={payload,provider:transport.provider};
    verifyIntegrationEvidence({lifecycle_schema:3,coverage_schema:1,selected_develop_sha:candidate,integration:identity},
        repository,{...adapters,api:call,integrationEvidence:evidence});
    return {identity,evidence};
}

/** Capture the already qualified protected develop source without reopening historical test evidence.
 * @param {string} repository Exact owner/repository.
 * @param {string} candidate Immutable develop commit selected when starting the release.
 * @param {ArtifactAdapters} [adapters={}] Read-only provider adapter; no archived FULL/BASIC artifacts are required.
 * @returns {{candidate_sha:string,candidate_tree:string,trust:'protected-develop'}} Frozen packaging source identity.
 */
export function loadDevelopSource(repository,candidate,adapters={}) {
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository) || !/^[a-f0-9]{40}$/.test(candidate ?? '')) {
        throw new Error('BLOCKED malformed release source identity.');
    }
    const call=adapters.api ?? api;
    const develop=call(`repos/${repository}/git/ref/heads/develop`)?.object?.sha;
    const ancestry=candidate===develop ? {status:'identical',merge_base_commit:{sha:candidate}}
        : call(`repos/${repository}/compare/${candidate}...${develop}`);
    const commit=call(`repos/${repository}/commits/${candidate}`);
    if (!['ahead','identical'].includes(ancestry?.status) || ancestry.merge_base_commit?.sha!==candidate
        || commit?.sha!==candidate || !/^[a-f0-9]{40}$/.test(commit.commit?.tree?.sha ?? '')) {
        throw new Error('BLOCKED selected release source is not retained on protected develop.');
    }
    return {candidate_sha:candidate,candidate_tree:commit.commit.tree.sha,trust:'protected-develop'};
}
