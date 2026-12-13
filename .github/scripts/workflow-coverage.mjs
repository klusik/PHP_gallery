/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/workflow-coverage.mjs
 * Module Type: Hosted Workflow Evidence Reader
 * Purpose: Read complete Actions job inventories and authenticate bound programmatic checks.
 * Responsibilities:
 *   - Preserve exact run, attempt and candidate identity during workflow coverage reads
 *   - Exclude only authenticated successful qualification check rows
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {api,command} from './github-api-transport.mjs';
import {integrationCheckBinding,qualificationCheckBinding} from './release-owner-authorization.mjs';

/** Recursive provider JSON values narrowed by owner checks.
 * @typedef {null|boolean|number|string|JsonValue[]|{[key:string]:JsonValue}} JsonValue
 */
/** GitHub's server-owned job identity and outcome.
 * @typedef {{id?:number,name:string,status:string,conclusion:string|null,html_url?:string,workflow_name?:string,run_id?:number,run_attempt?:number,actual_name?:string}} ReleaseJob
 */

/** Read complete attempt coverage without counting its bound programmatic qualification checks as workflow jobs.
 * @param {string} repository Owner/repository identity.
 * @param {string} runId Server workflow run identifier.
 * @param {number} attempt Current immutable attempt number.
 * @param {string} candidate Exact Q SHA carried by the retained qualification record.
 * @param {function(string,string[],(string|null)=):string} execute Literal paginated transport; optional stdin defaults to null.
 * @param {function(string):JsonValue} call Server check-detail reader used to identify programmatic aggregate rows.
 * @param {'candidate'|'release'|'integration'} kind Qualification workflow owner; defaults to release.
 * @returns {ReleaseJob[]} Complete workflow coverage, excluding only successful exact programmatic checks for the requested kind; foreign/unbound rows remain visible and malformed evidence throws. A provider HTTP 5xx permits one complete one-job-page read of the same attempt; permission, missing-resource and data failures never use that fallback.
 */
export function fetchJobs(repository, runId, attempt, candidate, execute=command, call=api, kind='release') {
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository) || !/^[1-9]\d*$/.test(runId)
        || !Number.isSafeInteger(attempt) || attempt<1 || !/^[a-f0-9]{40}$/.test(candidate)) {
        throw new Error('BLOCKED invalid exact job inventory identity.');
    }
    const path=`repos/${repository}/actions/runs/${runId}/attempts/${attempt}/jobs`;
    let response;
    try {
        response=execute('gh',['api',path+'?per_page=100','--paginate','--slurp']);
    } catch (error) {
        if (!(error instanceof Error) || !error.message.startsWith('BLOCKED_API_PROVIDER: ')) throw error;
        // Retained job collections can return HTTP 502 for a large provider page.
        // Type: number. Units: job records per page. Scope: one exact attempt read.
        // Consumers: release/integration evidence verification.
        // Rationale: one job per page avoids the observed large-page provider failure
        // while pagination and the unchanged total-count gate still require all jobs.
        // Read once after HTTP 5xx only; never retry writes or weaken evidence checks.
        response=execute('gh',['api',path+'?per_page=1','--paginate','--slurp']);
    }
    const pages=JSON.parse(response);
    if (!Array.isArray(pages) || !pages.length || pages.some(page=>!page || !Array.isArray(page.jobs))) {
        throw new Error('BLOCKED malformed job inventory pages.');
    }
    const jobs=pages.flatMap(page=>page.jobs);
    if (jobs.some(job=>!job || typeof job.name!=='string' || typeof job.status!=='string')) {
        throw new Error('BLOCKED malformed job inventory fields.');
    }
    if (pages.some(page=>page.total_count!==jobs.length)) throw new Error('BLOCKED incomplete job inventory.');
    return workflowCoverageJobs(jobs,repository,runId,attempt,candidate,kind,call);
}

/** Separate workflow coverage from successful programmatic checks bound to the exact candidate attempt.
 * @param {ReleaseJob[]} jobs Complete server-owned Actions inventory, whose completeness is checked by its reader.
 * @param {string} repository Exact owner/repository.
 * @param {string} runId Immutable qualification run ID.
 * @param {number} attempt Exact server attempt.
 * @param {string} candidate Exact qualified candidate SHA.
 * @param {'candidate'|'release'|'integration'} kind Qualification owner used by current or retained historical evidence.
 * @param {function(string):JsonValue} call Read-only check detail adapter.
 * @returns {ReleaseJob[]} Required workflow rows and all foreign/unbound rows; only independently validated exact successful qualification checks are excluded, and mismatched identities throw.
 */
export function workflowCoverageJobs(jobs,repository,runId,attempt,candidate,kind,call=api) {
    if (!['candidate','release','integration'].includes(kind)) throw new Error('BLOCKED unknown qualification coverage owner.');
    return jobs.filter(job=>{
        const qualificationName=kind==='release'?'Release qualification'
            : kind==='integration'?'Develop integration qualification':'Candidate qualification';
        if (![qualificationName,'Complete required CI matrix'].includes(job.name)
            || !Number.isSafeInteger(job.id) || job.id<1) return true;
        // GitHub includes POST /check-runs rows in the Actions jobs endpoint.
        // Authenticate their exact external binding; display names alone cannot omit coverage.
        const check=call('repos/'+repository+'/check-runs/'+job.id);
        if (check.id!==job.id || check.name!==job.name) throw new Error('BLOCKED job/check identity differs.');
        const binding=kind==='integration'?integrationCheckBinding(check.external_id):qualificationCheckBinding(check.external_id);
        return !(check.external_id===kind+':'+runId+':'+attempt+':'+candidate
            && check.app?.id===15368 && check.head_sha===candidate
            && binding?.runId===runId && binding.attempt===attempt && binding.sha===candidate
            && check.status==='completed' && check.conclusion==='success');
    });
}
