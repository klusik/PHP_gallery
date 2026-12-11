/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/log-capacity-lifecycle.mjs
 * Module Type: Protected Capacity Workflow Lifecycle
 * Purpose: Stop redundant capacity work after required develop FULL has failed.
 * Responsibilities:
 *   - Read the exact current integration attempt and diagnose terminal FULL failures
 *   - Cancel only newly dispatched, exclusively owned automatic capacity runs
 *   - Preserve manual, shared, started and evidence-producing capacity runs
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {fullMatrixOwners} from './ci-owner-contract.mjs';

/**
 * Injectable GitHub API adapter used by hosted workflow code and hermetic fixtures.
 * @typedef {(path:string,method?:string,payload?:unknown|null)=>unknown} LifecycleApi
 */
/** Injectable API adapters accepted by createCapacityLifecycle().
 * @typedef {{api?:LifecycleApi}} CapacityLifecycleOptions
 */
/** Terminal result reported for a failed required FULL owner.
 * @typedef {{job:string,conclusion:string,reason:string}|null} CapacityStopReason
 */
/** Compact cancellation decision retained in the capacity owner report.
 * @typedef {{action:string,reason:string}} CapacityStopDecision
 */
/** Ownership proof and request marker for one possible cancellation.
 * @typedef {{owned:boolean,shared:boolean,request:string}} CapacityStopOwnership
 */
/** Lifecycle methods used around protected capacity admission and waiting.
 * @typedef {{stopReason:()=>CapacityStopReason,handleStop:(run:Record<string,unknown>,ownership:CapacityStopOwnership)=>CapacityStopDecision}} CapacityLifecycle
 */

/**
 * Bound the provider job inventory for one current workflow attempt.
 * Value: 3.
 * Purpose: reject an unexpectedly large attempt rather than truncate evidence.
 * Type: integer.
 * Units: 100-job API pages.
 * Scope: exact integration or capacity attempt.
 * Consumers: readAttemptJobs().
 * Rationale: current integration and capacity matrices remain well below 300 jobs.
 */
const MAX_JOB_PAGES=3;
/**
 * Fixed workflow allowed for automatic capacity cancellation.
 * Type: string. Units: repository-relative workflow path. Scope: owned capacity run.
 * Consumers: handleStop().
 * Rationale: only gallery-workflows produces the authenticated capacity evidence.
 */
const CAPACITY_WORKFLOW_PATH='.github/workflows/gallery-workflows.yml';
/**
 * Exact provider actor for protected integration-owned dispatches.
 * Type: string. Units: GitHub actor login. Scope: automatic capacity admissions.
 * Consumers: handleStop(). Rationale: human workflow_dispatch inputs cannot
 * establish automatic ownership even when they copy a syntactically valid marker.
 */
const AUTOMATION_ACTOR='github-actions[bot]';
/**
 * Provider states that guarantee a capacity matrix job has not started.
 * Type: string set. Units: GitHub job statuses. Scope: capacity matrix jobs.
 * Consumers: handleStop().
 * Rationale: preserve any in-progress or completed workload that can produce evidence.
 */
const PRESTART_STATUSES=new Set(['queued','waiting','pending','requested']);
/**
 * Terminal conclusions that make a required FULL owner unsuccessful.
 * Type: string set. Units: GitHub job conclusions. Scope: current FULL matrix.
 * Consumers: stopReason().
 * Rationale: failed required qualification makes additional capacity work redundant.
 */
const FAILED_CONCLUSIONS=new Set(['failure','cancelled','timed_out','startup_failure','action_required',
    'skipped','stale','neutral']);

/**
 * Validate one provider job collection and return all rows for the attempt.
 * @param {LifecycleApi} call Authenticated GitHub API reader.
 * @param {string} repository Exact owner/repository identifier.
 * @param {string|number} runId GitHub workflow run identifier.
 * @param {string|number} attempt Exact current run attempt.
 * @returns {Array<Record<string,unknown>>} Complete bounded jobs for that attempt.
 */
function readAttemptJobs(call,repository,runId,attempt) {
    const jobs=[];
    const ids=new Set();
    let expectedTotal=null;
    for (let page=1;page<=MAX_JOB_PAGES;page++) {
        const result=call(`repos/${repository}/actions/runs/${runId}/attempts/${attempt}/jobs?per_page=100&page=${page}`);
        if (!result || !Array.isArray(result.jobs) || !Number.isSafeInteger(result.total_count)
            || result.total_count<0 || result.jobs.length>100) {
            throw new Error('GitHub returned an invalid exact-attempt job inventory.');
        }
        if (expectedTotal!==null && result.total_count!==expectedTotal) {
            throw new Error('Exact-attempt job inventory changed between pages.');
        }
        expectedTotal=result.total_count;
        for (const job of result.jobs) {
            if (!Number.isSafeInteger(job?.id) || job.id<1 || ids.has(job.id)
                || job.run_id!==Number(runId) || job.run_attempt!==Number(attempt)) {
                throw new Error('Exact-attempt job inventory contains a duplicate or mismatched job identity.');
            }
            ids.add(job.id);
        }
        jobs.push(...result.jobs);
        if (jobs.length===expectedTotal) return jobs;
        if (result.jobs.length<100) throw new Error('Exact-attempt job inventory is incomplete.');
    }
    throw new Error('Exact-attempt job inventory exceeded its bounded page limit.');
}

/**
 * Validate the automatic request marker used in the capacity workflow title.
 * @param {string} request Exact integration run, attempt and workload fingerprint.
 * @returns {boolean} Whether request has the required canonical syntax.
 */
function validRequest(request) {
    return typeof request==='string' && /^(?:0|[1-9][0-9]*)\.(?:[1-9][0-9]*)\.[a-f0-9]{64}$/.test(request);
}

/**
 * Construct lifecycle operations for the current trusted integration attempt.
 * @param {Record<string,string|undefined>} env Workflow environment with repository and run identity.
 * @param {CapacityLifecycleOptions} [options={}] Optional injectable API adapter; omission disables hosted lifecycle calls.
 * @returns {CapacityLifecycle} Lifecycle operations used around capacity admission and waiting.
 */
export function createCapacityLifecycle(env,options={}) {
    const call=options.api;
    const repository=env.GITHUB_REPOSITORY ?? '';
    const runId=env.GITHUB_RUN_ID ?? '';
    const attempt=env.GITHUB_RUN_ATTEMPT ?? '';
    const noRun=!runId;

    /**
     * Find a terminal failure among the required native FULL owners in this exact attempt.
     * @returns {{job:string,conclusion:string,reason:string}|null} First required failure, or null while FULL is healthy/incomplete.
     */
    function stopReason() {
        if (noRun) return null;
        if (!/^[0-9]+$/.test(runId) || !/^[1-9][0-9]*$/.test(attempt) || !repository || typeof call!=='function') {
            throw new Error('Cannot inspect the exact develop integration attempt.');
        }
        const jobs=readAttemptJobs(call,repository,runId,attempt);
        const required=new Set(fullMatrixOwners().map(name=>'Develop integration / '+name));
        for (const job of jobs) {
            if (job.run_id!==Number(runId) || job.run_attempt!==Number(attempt) || !required.has(job.name)) continue;
            if (job.status==='completed' && FAILED_CONCLUSIONS.has(job.conclusion)) {
                return {job:String(job.name),conclusion:String(job.conclusion),
                    reason:`Required FULL job ${job.name} ended with ${job.conclusion}.`};
            }
        }
        return null;
    }

    /**
     * Safely cancel an owned automatic run before capacity work starts.
     * Provider jobs may be absent while the run is queued, or contain only the
     * in-progress dispatch validator. Any started/finished matrix job is retained.
     * @param {Record<string,unknown>} run Newly discovered candidate provider run.
     * @param {CapacityStopOwnership} ownership Ownership and exact marker from the dispatcher.
     * @returns {CapacityStopDecision} Compact decision for logs and fixtures.
     */
    function handleStop(run,ownership) {
        const {owned,shared,request}=ownership;
        if (!owned || shared) return {action:'preserved',reason:'Capacity run is shared or not exclusively owned by this invocation.'};
        if (!validRequest(request)) return {action:'preserved',reason:'Automatic capacity marker is invalid.'};
        if (!run || !/^[0-9]+$/.test(String(run.id ?? '')) || !/^[1-9][0-9]*$/.test(String(run.run_attempt ?? ''))) {
            return {action:'preserved',reason:'Capacity run identity is incomplete.'};
        }
        if (typeof call!=='function' || !repository) return {action:'preserved',reason:'Capacity lifecycle API is unavailable.'};
        const runId=String(run.id);
        try {
            const exact=call(`repos/${repository}/actions/runs/${runId}`);
            const expectedTitle=` | automatic ${request}`;
            if (exact?.id!==Number(runId) || exact.run_attempt!==Number(run.run_attempt)
                || exact.path!==CAPACITY_WORKFLOW_PATH || exact.event!=='workflow_dispatch'
                || typeof exact.display_title!=='string' || !exact.display_title.endsWith(expectedTitle)
                || exact.status!=='queued' && exact.status!=='in_progress'
                || run.id!==exact.id || run.run_attempt!==exact.run_attempt) {
                return {action:'preserved',reason:'Provider run identity, marker, workflow or status changed.'};
            }
            if (typeof run.actor?.login!=='string' || run.actor.login!==AUTOMATION_ACTOR
                || exact.actor?.login!==AUTOMATION_ACTOR || exact.actor.login!==run.actor.login) {
                return {action:'preserved',reason:'Capacity run actor changed after discovery.'};
            }
            const fullName=repository;
            if (exact.repository?.full_name!==fullName || exact.head_repository?.full_name!==fullName
                || exact.repository?.full_name!==run.repository?.full_name
                || exact.head_repository?.full_name!==run.head_repository?.full_name
                || exact.head_sha!==run.head_sha || exact.head_branch!==run.head_branch
                || typeof exact.head_sha!=='string' || typeof exact.head_branch!=='string') {
                return {action:'preserved',reason:'Capacity run repository or source identity changed.'};
            }
            const jobs=readAttemptJobs(call,repository,runId,String(exact.run_attempt));
            const capacityJobs=jobs.filter(job=>typeof job.name==='string' && job.name.startsWith('Log capacity '));
            const validatorJobs=jobs.filter(job=>job.name==='Validate isolated capacity dispatch');
            const unknownJobs=jobs.filter(job=>job!==undefined && job.name!=='Validate isolated capacity dispatch'
                && !(typeof job.name==='string' && job.name.startsWith('Log capacity ')));
            if (unknownJobs.length || validatorJobs.length>1
                || capacityJobs.some(job=>!PRESTART_STATUSES.has(job.status))) {
                return {action:'preserved',reason:'Capacity work has started or produced evidence.'};
            }
            if (exact.status==='queued') {
                if (validatorJobs.some(job=>!PRESTART_STATUSES.has(job.status))) {
                    return {action:'preserved',reason:'Capacity input validation has completed.'};
                }
            } else if (exact.status==='in_progress') {
                const validatorActive=validatorJobs.length===1 && validatorJobs[0].status==='in_progress';
                if (!capacityJobs.length && !validatorActive) {
                    return {action:'preserved',reason:'No active pre-capacity validation boundary was identified.'};
                }
            } else {
                return {action:'preserved',reason:'Capacity run is no longer queued or validating.'};
            }
            call(`repos/${repository}/actions/runs/${runId}/cancel`,'POST',null);
        } catch (error) {
            return {action:'preserved',reason:`Lifecycle API refused or raced: ${String(error?.message ?? error)}`};
        }
        return {action:'cancel_requested',reason:'Redundant automatic capacity run had not started capacity work.'};
    }

    return {stopReason,handleStop};
}
