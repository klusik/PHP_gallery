/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/feature-qualification.mjs
 * Module Type: Feature Integration Evidence
 * Purpose: Separate hosted candidate execution from privileged integration and resumable publication.
 * Responsibilities: Authenticate changed test inputs, independent BASIC and complete reusable native FULL evidence.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {isDeepStrictEqual} from 'node:util';
import {validIntegrationBranch} from './integration-branches.mjs';
import {readCoverageArtifact,verifyDiagnosticArchive} from './artifact-transport.mjs';
import {evidenceMatrixOwners,fullMatrixLogicalOwners,fullMatrixOwners} from './ci-owner-contract.mjs';
import {maintenanceRows} from './maintenance-authority.mjs';
import {bindTrustedBasicReport} from './trusted-basic.mjs';
import {verifyRuntimePlanAdmissionRecord} from './runtime-plan-admission.mjs';

/** Map the three generated artifact entry names to the only permitted candidate-owned paths.
 * Type: Map<string,string>. Units: artifact entry names and repository-relative file paths.
 * Scope: read-only preparation, generated-only publication and hosted reuse.
 * Consumers: exact generated-delta verification, publishPreparedCandidate and sameHostedWorkflowAuthority.
 * Rationale: the publisher accepts generated data only and cannot install arbitrary source or workflow files.
 */
export const GENERATED=new Map([
    ['modules.php','app/runtime/modules.php'],
    ['production-files.json','app/production-files.json'],
    ['core-manifest.json','app/core-manifest.json'],
]);
/** Read the complete recursive Git tree needed to compare every path without the 300-file commit API limit.
 * @param {function(string):Record<string,unknown>} call Authenticated GitHub API adapter.
 * @param {string} repository Owner/repository.
 * @param {string} treeSha Exact tree object SHA.
 * @returns {Map<string,string>} Complete leaf-path-to-mode/type/object identity mapping; directory rows are validated but excluded from delta comparison.
 */
export function completeTree(call,repository,treeSha) {
    const response=call('repos/'+repository+'/git/trees/'+treeSha+'?recursive=1');
    if (response?.sha!==treeSha || response?.truncated!==false || !Array.isArray(response.tree)) {
        throw new Error('BLOCKED complete recursive Git tree is unavailable or truncated.');
    }
    const entries=new Map(),files=new Map();
    for (const entry of response.tree) {
        const validModeType=(entry?.mode==='040000' && entry?.type==='tree')
            || (['100644','100755','120000'].includes(entry?.mode) && entry?.type==='blob')
            || (entry?.mode==='160000' && entry?.type==='commit');
        if (typeof entry?.path!=='string' || entry.path.length===0 || !/^[a-f0-9]{40}$/.test(entry?.sha ?? '')
            || !validModeType || entries.has(entry.path)) throw new Error('BLOCKED malformed or duplicate Git tree path.');
        entries.set(entry.path,entry);
        // Tree-object SHAs change when a leaf below the directory changes; only leaf identity
        // describes the source delta relevant to allowlisted generated files and BASIC tools.
        if (entry.type!=='tree') files.set(entry.path,entry.mode+':'+entry.type+':'+entry.sha);
    }
    return files;
}

/** Establish that a new hosted dispatcher can use the prior workflow's scoped results.
 * @param {string} repository Exact owner/repository.
 * @param {string} originalSha Immutable workflow commit reported by the authenticated hosted producer.
 * @param {string} currentSha Immutable workflow commit for this run or seal.
 * @param {function(string):Record<string,unknown>} call Authenticated GitHub provider reader.
 * @returns {boolean} Whether the dispatchers are identical or differ only in regular generated preparation outputs.
 */
export function sameHostedWorkflowAuthority(repository,originalSha,currentSha,call) {
    if (![originalSha,currentSha].every(sha=>/^[a-f0-9]{40}$/.test(sha ?? ''))) return false;
    if (originalSha===currentSha) return true;
    const sourceTree=sha=>{
        const commit=call(`repos/${repository}/commits/${sha}`);
        if (commit?.sha!==sha || !/^[a-f0-9]{40}$/.test(commit.commit?.tree?.sha ?? '')) {
            throw new Error('BLOCKED hosted workflow commit tree is unavailable.');
        }
        return commit.commit.tree.sha;
    };
    const originalTree=sourceTree(originalSha),currentTree=sourceTree(currentSha);
    if (originalTree===currentTree) return true;
    const original=completeTree(call,repository,originalTree),current=completeTree(call,repository,currentTree);
    const generated=new Set(GENERATED.values());
    return [...new Set([...original.keys(),...current.keys()])].every(path=>{
        const before=original.get(path),after=current.get(path);
        return before===after || generated.has(path)
            && before?.startsWith('100644:blob:') && after?.startsWith('100644:blob:');
    });
}

/** Bound immutable workflow source bytes used to classify retained BASIC schemas.
 * Type: number. Units: bytes. Scope: one producing workflow SHA.
 * Consumers: workflowRequiresRuntimePlan. Rationale: this YAML remains below the bound and incomplete proof blocks.
 */
const WORKFLOW_SOURCE_MAX_BYTES=1024*1024;
/** Current workflow source marker for required runtime-plan evidence.
 * Type: string. Units: exact workflow step title. Scope: one immutable workflow revision.
 * Consumers: workflowRequiresRuntimePlan. Rationale: provider bytes distinguish modern evidence from historical two-file archives.
 */
const RUNTIME_PLAN_WORKFLOW_MARKER='Compare runtime plan under frozen develop policy';
/** Supported physical database evidence owners in the hosted FULL contract.
 * Type: readonly string[]. Units: engine image identifiers. Scope: one complete runtime-route proof.
 * Consumers: loadFullOwnerRuntimeProof. Rationale: every supported MariaDB/MySQL lane contributes independent source-bound HTTP evidence.
 */
const RUNTIME_ROUTE_DATABASES=Object.freeze(['mariadb:10.11','mariadb:11.4','mysql:8.4']);
/** Exact number of derived logical FULL result rows retained by the aggregate.
 * Type: number. Units: rows. Scope: one full-ci logical proof.
 * Consumers: loadFullOwnerRuntimeProof. Rationale: contract 5 preserves the complete 27-row logical matrix.
 */
const FULL_LOGICAL_OWNER_ROW_COUNT=27;

/** Retained native execution identity, independent of the later publication attempt.
 * @typedef {{run_id:string,run_attempt:string,workflow_sha:string}} FullExecution
 */
/** Independent BASIC evidence, optional runtime admission, and original provider archive.
 * @typedef {import('./trusted-basic.mjs').TrustedBasicEvidence & {runtime_plan_admission?:Record<string,unknown>,artifact_id:number,artifact_sha256:string}} FeatureBasic
 */
/** Feature evidence owned by a main dispatcher, with the complete candidate tree as the conservative input closure.
 * @typedef {{schema_version:1|2,input_tree:string,basic:FeatureBasic,execution:FullExecution,hosted?:ReturnType<typeof hostedQualificationReceipt>,branch_recovery?:{branch:'full'|'hosted',origin:string},runtime_proof?:{artifact_id:number,artifact_digest:string,run_id:string}}} FeatureQualification
 */

/** Verify an immutable trusted dispatcher is retained in current main history.
 * @param {string} repository Exact owner/repository.
 * @param {string} authority Immutable dispatcher source.
 * @param {function(string):Record<string,unknown>} call Independent provider reader.
 * @returns {void} Throws for unavailable, foreign or rewritten authority.
 */
export function requireMainAuthority(repository,authority,call) {
    if (!/^[a-f0-9]{40}$/.test(authority ?? '')) throw new Error('BLOCKED malformed feature authority.');
    const main=call(`repos/${repository}/git/ref/heads/main`)?.object?.sha;
    const lineage=main===authority ? {status:'identical',merge_base_commit:{sha:authority}}
        : call(`repos/${repository}/compare/${authority}...${main}`);
    if (!/^[a-f0-9]{40}$/.test(main ?? '') || !['ahead','identical'].includes(lineage?.status)
        || lineage.merge_base_commit?.sha!==authority) throw new Error('BLOCKED feature dispatcher is outside retained main history.');
}

/** Reproduce independent BASIC from its complete original archive instead of trusting candidate-authored checks.
 * @param {FeatureBasic} basic Retained independent evaluator record and provider identity.
 * @param {{authority:string,source:string,tree:string,base:string,run:string}} identity Frozen authority, candidate, input tree, comparison base and producing run.
 * @param {string} repository Exact owner/repository.
 * @param {import('./artifact-transport.mjs').ArtifactAdapters} adapters Complete provider and raw-archive readers.
 * @returns {boolean} Whether the exact producing workflow requires runtime-plan admission evidence.
 */
export function verifyFeatureBasic(basic,identity,repository,adapters) {
    return readFeatureBasic(basic,identity,repository,adapters,true);
}

/** Independently bind an authenticated BASIC archive and any retained receipt.
 * @param {FeatureBasic|{artifact_id:number,artifact_sha256:string}} basic Receipt or original provider artifact identity.
 * @param {{authority:string,source:string,tree:string,base:string,run:string}} identity Immutable inputs and producer.
 * @param {string} repository Exact owner/repository.
 * @param {import('./artifact-transport.mjs').ArtifactAdapters} adapters Complete provider and raw-archive readers.
 * @param {boolean} compareReceipt Whether a sealed receipt must equal the original archive.
 * @returns {boolean} Whether the producing workflow requires runtime-plan admission evidence.
 */
function readFeatureBasic(basic,identity,repository,adapters,compareReceipt) {
    if (!basic || !Number.isSafeInteger(basic.artifact_id) || basic.artifact_id<1) throw new Error('BLOCKED missing independent feature BASIC.');
    const runtimeRequired=workflowRequiresRuntimePlan(repository,identity.authority,adapters.api);
    if (compareReceipt && runtimeRequired!==Object.hasOwn(basic,'runtime_plan_admission')) {
        throw new Error('BLOCKED runtime-plan evidence schema does not match the immutable producing workflow.');
    }
    const transport=readCoverageArtifact(repository,basic.artifact_id,identity.run,basic.artifact_sha256,
        'develop-integration-inherited-basic',runtimeRequired?['trusted-basic.json','trusted-basic.json.report.json',
            'runtime-plan-admission.json','runtime-plan-admission.json.report.json']
            :['trusted-basic.json','trusted-basic.json.report.json'],adapters);
    if (runtimeRequired) {
        const admission=verifyRuntimePlanAdmissionRecord(
            JSON.parse(transport.entries.get('runtime-plan-admission.json').toString('utf8')),
            transport.entries.get('runtime-plan-admission.json.report.json'),
            {base_sha:identity.base,candidate_sha:identity.source});
        if (compareReceipt && !isDeepStrictEqual(basic.runtime_plan_admission,admission)) {
            throw new Error('BLOCKED runtime-plan admission differs from the original provider artifact.');
        }
    }
    const bytes=transport.entries.get('trusted-basic.json.report.json');
    const original=JSON.parse(transport.entries.get('trusted-basic.json').toString('utf8'));
    const originalBasic={...original};delete originalBasic.runtime_plan_admission;
    const reproduced=bindTrustedBasicReport(JSON.parse(bytes.toString('utf8')),
        {authority:identity.authority,source:identity.source,tree:identity.tree,base:identity.base},bytes);
    const retained={...basic};delete retained.artifact_id;delete retained.artifact_sha256;
    delete retained.runtime_plan_admission;
    if (!isDeepStrictEqual(originalBasic,reproduced) || (compareReceipt && !isDeepStrictEqual(retained,reproduced))) {
        throw new Error('BLOCKED independent feature BASIC differs from its original report.');
    }
    return runtimeRequired;
}

/** Determine artifact-schema requirements from the producing workflow's immutable Git tree and source blob.
 * @param {string} repository Exact owner/repository.
 * @param {string} workflowSha Immutable workflow commit bound to the feature run.
 * @param {function(string):Record<string,unknown>} call Authenticated provider API reader.
 * @returns {boolean} Whether this exact workflow revision installed mandatory runtime-plan evidence.
 */
function workflowRequiresRuntimePlan(repository,workflowSha,call) {
    if (!/^[a-f0-9]{40}$/.test(workflowSha ?? '')) throw new Error('BLOCKED malformed feature workflow SHA.');
    const commit=call(`repos/${repository}/commits/${workflowSha}`);
    const treeSha=commit?.commit?.tree?.sha;
    if (!/^[a-f0-9]{40}$/.test(treeSha ?? '')) throw new Error('BLOCKED feature workflow commit tree is unavailable.');
    const tree=call(`repos/${repository}/git/trees/${treeSha}?recursive=1`);
    if (tree?.sha!==treeSha || tree.truncated!==false || !Array.isArray(tree.tree)) {
        throw new Error('BLOCKED feature workflow tree is incomplete.');
    }
    const helper=tree.tree.find(row=>row.path==='.github/scripts/runtime-plan-admission.mjs');
    if (!helper) return false;
    if (helper.type!=='blob' || helper.mode!=='100644' || !/^[a-f0-9]{40}$/.test(helper.sha ?? '')) {
        throw new Error('BLOCKED current runtime-plan helper identity is malformed.');
    }
    const workflow=tree.tree.find(row=>row.path==='.github/workflows/develop-integration.yml');
    if (workflow?.type!=='blob' || workflow.mode!=='100644' || !/^[a-f0-9]{40}$/.test(workflow.sha ?? '')) {
        throw new Error('BLOCKED current runtime-plan workflow source is unavailable.');
    }
    const blob=call(`repos/${repository}/git/blobs/${workflow.sha}`);
    if (blob?.sha!==workflow.sha || blob.encoding!=='base64' || typeof blob.content!=='string'
        || !Number.isSafeInteger(blob.size) || blob.size<1 || blob.size>WORKFLOW_SOURCE_MAX_BYTES) {
        throw new Error('BLOCKED current runtime-plan workflow source is incomplete.');
    }
    const bytes=Buffer.from(blob.content.replace(/\s/g,''),'base64');
    if (bytes.length!==blob.size || !bytes.toString('utf8').includes(RUNTIME_PLAN_WORKFLOW_MARKER)) {
        throw new Error('BLOCKED runtime-plan helper is present without its required workflow admission step.');
    }
    return true;
}

/** Authenticate every required native FULL owner from its actual execution run and immutable dispatcher.
 * @param {string} repository Exact owner/repository.
 * @param {FullExecution} execution Original execution run, attempt and owner-selected immutable workflow source.
 * @param {Array<{id:number,name:string,status:string,conclusion:string}>} retained Exact required native owner rows.
 * @param {function(string):Record<string,unknown>} call Read-only provider adapter.
 * @returns {Record<string,unknown>[]} Complete actual job inventory; missing, failed, cancelled, duplicated or superseded execution throws.
 */
export function verifyFeatureOwners(repository,execution,retained,call) {
    if (!execution || !/^[1-9]\d*$/.test(execution.run_id ?? '') || !/^[1-9]\d*$/.test(execution.run_attempt ?? '')
        || !Array.isArray(retained) || retained.some(row=>!row || typeof row.name!=='string')) {
        throw new Error('BLOCKED invalid feature execution identity.');
    }
    const required=evidenceMatrixOwners(retained,repository,execution.workflow_sha,call);
    const run=call(`repos/${repository}/actions/runs/${execution.run_id}`);
    // Publication can fail after successful execution; the sealed owner jobs, not aggregate green, qualify execution.
    if (run?.id!==Number(execution.run_id) || run.run_attempt!==Number(execution.run_attempt)
        || run.path!=='.github/workflows/develop-integration.yml' || (run.head_branch!=='main' && !validIntegrationBranch(run.head_branch))
        || run.head_sha!==execution.workflow_sha || run.event!=='workflow_dispatch'
        || !['in_progress','completed'].includes(run.status) || ['cancelled','timed_out'].includes(run.conclusion)) {
        throw new Error('BLOCKED feature execution run is foreign, superseded or cancelled.');
    }
    if (run.head_branch==='main') requireMainAuthority(repository,execution.workflow_sha,call);
    else {
        const owner=repository.split('/')[0];
        if (run.actor?.login!==owner || run.triggering_actor?.login!==owner
            || !['admin','maintain'].includes(call(`repos/${repository}/collaborators/${owner}/permission`)?.permission)) {
            throw new Error('BLOCKED feature FULL was not explicitly selected by its maintainer.');
        }
    }
    const jobs=maintenanceRows(call,`repos/${repository}/actions/runs/${execution.run_id}/attempts/${execution.run_attempt}/jobs`,'jobs');
    const names=required.map(name=>'Develop integration / '+name);
    if (!Array.isArray(retained) || retained.length!==names.length || new Set(retained.map(row=>row.id)).size!==names.length) {
        throw new Error('BLOCKED incomplete feature FULL record.');
    }
    for (const name of names) {
        const rows=jobs.filter(job=>job.name===name),proof=retained.filter(job=>job.name===name);
        if (rows.length!==1 || proof.length!==1 || rows[0].id!==proof[0].id || rows[0].status!=='completed'
            || rows[0].conclusion!=='success' || proof[0].status!=='completed' || proof[0].conclusion!=='success'
            || rows[0].run_id!==Number(execution.run_id) || rows[0].run_attempt!==Number(execution.run_attempt)
            || rows[0].workflow_name!=='Integrate into develop') throw new Error('BLOCKED unsuccessful feature FULL owner: '+name);
    }
    return jobs;
}

/** Authenticate the sealed paired HTTP runtime proof from the exact original FULL workflow run.
 * @param {string} repository Exact owner/repository.
 * @param {FullExecution} execution Original workflow run, attempt and workflow SHA W.
 * @param {{candidate:string,base:string}} expected Exact prepared candidate A and immutable base P.
 * @param {import('./artifact-transport.mjs').ArtifactAdapters} adapters Authenticated provider and complete artifact readers.
 * @returns {{artifact_id:number,artifact_digest:string,run_id:string}} Provider-bound complete three-engine runtime proof identity.
 */
export function loadFullOwnerRuntimeProof(repository,execution,expected,adapters) {
    const artifacts=maintenanceRows(adapters.api,
        `repos/${repository}/actions/runs/${execution.run_id}/artifacts`,'artifacts')
        .filter(row=>row.name==='full-ci-logical-owner-proof');
    if (artifacts.length!==1) throw new Error('BLOCKED original FULL runtime owner proof is missing or ambiguous.');
    const artifact=artifacts[0];
    const transport=readCoverageArtifact(repository,artifact.id,execution.run_id,artifact.digest,
        'full-ci-logical-owner-proof',['full-ci-logical-owner-proof.json'],adapters);
    const proof=JSON.parse(new TextDecoder('utf-8',{fatal:true})
        .decode(transport.entries.get('full-ci-logical-owner-proof.json')));
    const exact=['schema','A','P','W','workflow_run','workflow_attempt','logical_owners','runtime_route_evidence'];
    const logicalExpected=fullMatrixLogicalOwners(5);
    if (!proof || JSON.stringify(Object.keys(proof).sort())!==JSON.stringify(exact.slice().sort())
        || proof.schema!=='full-ci-logical-owner-proof-v1' || proof.A!==expected.candidate
        || proof.P!==expected.base || proof.W!==execution.workflow_sha
        || proof.workflow_run!==execution.run_id || proof.workflow_attempt!==execution.run_attempt
        || !Array.isArray(proof.logical_owners) || proof.logical_owners.length!==FULL_LOGICAL_OWNER_ROW_COUNT
        || JSON.stringify(proof.logical_owners.map(row=>row?.owner))!==JSON.stringify(logicalExpected)
        || proof.logical_owners.some(row=>!row || row.result!=='success')
        || !Array.isArray(proof.runtime_route_evidence) || proof.runtime_route_evidence.length!==RUNTIME_ROUTE_DATABASES.length) {
        throw new Error('BLOCKED original FULL runtime owner proof has stale identity or incomplete logical coverage.');
    }
    const evidence=proof.runtime_route_evidence.slice().sort((left,right)=>left.database.localeCompare(right.database));
    if (JSON.stringify(evidence.map(row=>row?.database))!==JSON.stringify(RUNTIME_ROUTE_DATABASES.slice().sort())) {
        throw new Error('BLOCKED runtime owner proof omits, duplicates or adds a database engine.');
    }
    for (const row of evidence) {
        const [,engineVersion]=row.database.split(':');
        if (typeof row.php_version!=='string' || !row.php_version.startsWith('8.5.')
            || typeof row.database_version!=='string' || !row.database_version.startsWith(engineVersion+'.')
            || !Number.isSafeInteger(row.route_count) || row.route_count<1
            || row.samples_per_route!==4 || !/^sha256:[a-f0-9]{64}$/.test(row.report_sha256 ?? '')
            || row.routes!==undefined && (!row.routes || typeof row.routes!=='object' || Array.isArray(row.routes)
                || Object.keys(row.routes).length!==row.route_count)) {
            throw new Error('BLOCKED paired runtime evidence identity, samples or report digest are malformed.');
        }
    }
    return {artifact_id:artifact.id,artifact_digest:artifact.digest,run_id:execution.run_id};
}

/**
 * Display name of the hosted qualification job after shared admission.
 * Type: string. Units: native job name. Scope: develop integration.
 * Consumers: current execution verification and retained hosted receipt verification.
 * Rationale: bind provider evidence to the job that ran the hosted suites.
 */
export const HOSTED_QUALIFICATION_JOB='Hosted authoring and local integration';

/** Native integration jobs permitted to be skipped in an authorized workflow mode.
 * Type: readonly string[]. Units: GitHub job labels. Scope: integration attempts.
 * Consumers: execution, publication and release evidence readers.
 * Rationale: compare the exact skipped names without changing historical owner counts.
 */
export const INTEGRATION_OPTIONAL_JOBS=Object.freeze([
    HOSTED_QUALIFICATION_JOB, // Skipped in historical no-write recovery.
    'Retry integrated source cleanup',
    'Adverse-path integration diagnostics',
    // Historical workflow evidence can contain this retired optional job.
    'Plan applicable log capacity',
]);

/** Validate the native job list at the feature execution seal or publisher.
 * @param {Array<{name:string,run_id:number,run_attempt:number,workflow_name:string,status:string,conclusion:string|null}>} jobs Native provider jobs for the current stage.
 * @param {Set<string>} expected Expected required and control job names.
 * @param {number} runId Current authenticated integration run ID.
 * @param {number} attempt Current authenticated integration run attempt.
 * @returns {void} Admits known skipped placeholders and rejects any unexpected execution.
 */
export function verifyFeatureJobInventory(jobs,expected,runId,attempt) {
    const unexpected=jobs.filter(job=>!expected.has(job.name));
    const skippedPlaceholders=new Set([
        'Issue 445 exact prepared WinApp evidence',
        ...INTEGRATION_OPTIONAL_JOBS,
        'Develop integration / Validate isolated capacity dispatch',
        'Develop integration / Log capacity ${{ matrix.owner }} / ${{ matrix.engine.slug }}',
    ]);
    for (const job of unexpected) {
        if (!skippedPlaceholders.delete(job.name) || job.run_id!==runId || job.run_attempt!==attempt
            || job.workflow_name!=='Integrate into develop'
            || job.status!=='completed' || job.conclusion!=='skipped') {
            throw new Error('BLOCKED unexpected native feature qualification job: '+job.name);
        }
    }
}

/**
 * Hosted qualification steps required as independent provider observations.
 * Type: readonly string[]. Units: step names. Scope: the hosted job in its original attempt.
 * Consumers: hostedQualificationReceipt and validateFeatureIntegration.
 * Rationale: success of the outer job alone cannot establish that the hosted owners ran.
 */
export const HOSTED_QUALIFICATION_STEPS=Object.freeze([
    'Verify the exact qualification checkout',
    'Run canonical authoring',
    'Provision isolated runtime and database',
    'Run canonical local-integration on Actions',
    'Verify the qualification checkout remained immutable',
    'Retain hosted authoring and integration reports',
    'Remove disposable database service',
]);

/** Versioned hosted scope retained with its independent provider artifact identity.
 * @typedef {{schema_version:1,candidate_sha:string,base_sha:string,tree_sha:string,main_sha:string,
 *     comparison_base:string,artifact_id:number,artifact_digest:string}} HostedInputs
 */

/** Authenticate hosted qualification from native steps and the retained provider artifact.
 * @param {string} repository Exact owner/repository.
 * @param {FullExecution} execution Hosted producer run, attempt and workflow identity.
 * @param {Record<string,unknown>[]} jobs Provider job inventory for that exact attempt.
 * @param {function(string):Record<string,unknown>} call Read-only provider transport.
 * @param {import('./artifact-transport.mjs').ArtifactAdapters} [adapters={}] Independent archive transport.
 * @returns {{run_id:string,run_attempt:string,workflow_sha:string,job_id:number,artifact_id:number,artifact_digest:string,inputs?:HostedInputs}} Hosted proof bound to the execution seal's A/P/tree and BASIC.
 */
export function hostedQualificationReceipt(repository,execution,jobs,call,adapters={}) {
    // Historical runs executed every hosted step in the inherited BASIC job.
    const hosted=jobs.filter(job=>job.name===HOSTED_QUALIFICATION_JOB);
    const matches=hosted.length ? hosted : jobs.filter(job=>job.name==='Inherited BASIC authority');
    const job=matches[0];
    if (matches.length!==1 || !Number.isSafeInteger(job.id)
        || job.run_id!==Number(execution.run_id) || job.run_attempt!==Number(execution.run_attempt)
        || job.workflow_name!=='Integrate into develop' || job.status!=='completed' || job.conclusion!=='success'
        || !Array.isArray(job.steps) || HOSTED_QUALIFICATION_STEPS.some(name=>{
            const steps=job.steps.filter(step=>step.name===name);
            return steps.length!==1 || steps[0].status!=='completed' || steps[0].conclusion!=='success';
        })) throw new Error('BLOCKED missing successful native hosted qualification stages.');
    const retained=maintenanceRows(call,`repos/${repository}/actions/runs/${execution.run_id}/artifacts`,'artifacts');
    const artifacts=retained.filter(artifact=>artifact.name==='develop-integration-hosted-qualification');
    const artifact=artifacts[0];
    if (artifacts.length!==1 || !Number.isSafeInteger(artifact.id) || !/^sha256:[a-f0-9]{64}$/.test(artifact.digest ?? '')) {
        throw new Error('BLOCKED missing or ambiguous hosted qualification artifact.');
    }
    const metadata=call(`repos/${repository}/actions/artifacts/${artifact.id}`);
    if (metadata?.id!==artifact.id || metadata.name!==artifact.name || metadata.digest!==artifact.digest
        || metadata.expired!==false || !Number.isSafeInteger(metadata.size_in_bytes) || metadata.size_in_bytes<=0
        || metadata.workflow_run?.id!==Number(execution.run_id)
        || metadata.workflow_run?.head_sha!==execution.workflow_sha) {
        throw new Error('BLOCKED hosted qualification artifact provenance differs or expired.');
    }
    const receipt={...execution,job_id:job.id,artifact_id:artifact.id,artifact_digest:artifact.digest};
    const scopeSteps=job.steps.filter(step=>step.name==='Retain hosted qualification inputs');
    const scopes=retained.filter(row=>row.name==='develop-integration-hosted-inputs');
    if (scopeSteps.length===0 && scopes.length===0) return receipt;
    if (scopeSteps.length!==1 || scopeSteps[0].status!=='completed' || scopeSteps[0].conclusion!=='success'
        || scopes.length!==1 || scopes[0].workflow_run?.head_sha!==execution.workflow_sha) {
        throw new Error('BLOCKED hosted qualification input scope is missing or ambiguous.');
    }
    const scope=scopes[0];
    const {entries}=readCoverageArtifact(repository,scope.id,execution.run_id,scope.digest,
        scope.name,['hosted-inputs.json'],{...adapters,api:call});
    const inputs=JSON.parse(entries.get('hosted-inputs.json').toString('utf8'));
    if (inputs?.schema_version!==1 || Object.keys(inputs).length!==6
        || ![inputs.candidate_sha,inputs.base_sha,inputs.tree_sha,inputs.main_sha,inputs.comparison_base]
            .every(sha=>/^[a-f0-9]{40}$/.test(sha ?? ''))) {
        throw new Error('BLOCKED invalid hosted qualification input scope.');
    }
    verifyDiagnosticArchive(repository,metadata,adapters);
    return {...receipt,inputs:{...inputs,artifact_id:scope.id,artifact_digest:scope.digest}};
}

/** Bind scoped hosted evidence to immutable candidate inputs.
 * @param {HostedInputs|undefined} inputs Validated hosted input scope from the producer.
 * @param {{candidate:string,tree:string,base:string}} expected Selected immutable Git inputs.
 * @returns {boolean} Whether the scoped hosted receipt covers the exact candidate.
 */
export function matchesHostedInputs(inputs,expected) {
    return inputs?.schema_version===1 && inputs.candidate_sha===expected.candidate
        && inputs.base_sha===expected.base && inputs.tree_sha===expected.tree;
}

/** One independently reusable branch from a failed, unsealed qualification.
 * @typedef {{branch:'full'|'hosted',origin:string,execution:FullExecution,
 *     owners?:Array<{id:number,name:string,status:string,conclusion:string}>,
 *     runtimeProof?:ReturnType<typeof loadFullOwnerRuntimeProof>,
 *     hosted?:ReturnType<typeof hostedQualificationReceipt>}} IndependentQualification
 */

/** Derive complete branch evidence from a single explicitly selected attempt.
 * @param {string} repository Exact owner/repository.
 * @param {string} origin Explicit prior run/attempt pair.
 * @param {{candidate:string,tree:string,base:string,branch:string,workflow:string}} expected Frozen candidate and authority.
 * @param {import('./artifact-transport.mjs').ArtifactAdapters} adapters Independent provider and archive readers.
 * @returns {IndependentQualification} One proven successful branch. Missing or incompatible evidence throws.
 */
export function loadIndependentQualification(repository,origin,expected,adapters) {
    const identity=/^([1-9]\d*)\/([1-9]\d*)$/.exec(origin ?? '');
    if (!identity || identity[2]!=='1' || !validIntegrationBranch(expected.branch) || expected.candidate!==expected.workflow) {
        throw new Error('BLOCKED independent recovery needs an exact prepared feature workflow and run/attempt.');
    }
    const [,run_id,run_attempt]=identity;
    const call=adapters.api;
    const run=call(`repos/${repository}/actions/runs/${run_id}`);
    const owner=repository.split('/')[0];
    if (run?.id!==Number(run_id) || run.run_attempt!==Number(run_attempt)
        || run.path!=='.github/workflows/develop-integration.yml' || run.event!=='workflow_dispatch'
        || run.head_sha!==expected.workflow || run.head_branch!==expected.branch
        || run.status!=='completed' || run.conclusion!=='failure'
        || run.actor?.login!==owner || run.triggering_actor?.login!==owner
        || !['admin','maintain'].includes(call(`repos/${repository}/collaborators/${owner}/permission`)?.permission)) {
        throw new Error('BLOCKED independent producer is foreign, superseded or unauthorized.');
    }
    const jobs=maintenanceRows(call,`repos/${repository}/actions/runs/${run_id}/attempts/${run_attempt}/jobs`,'jobs');
    const names=new Set();
    for (const job of jobs) {
        if (names.has(job.name) || job.run_id!==Number(run_id) || job.run_attempt!==Number(run_attempt)
            || job.workflow_name!=='Integrate into develop' || job.status!=='completed') {
            throw new Error('BLOCKED independent producer job inventory mixes attempts or is incomplete.');
        }
        names.add(job.name);
    }
    const outcomes=new Map(jobs.map(job=>[job.name,job.conclusion]));
    const gate='Develop integration / Complete required CI matrix';
    if (['Select squashed source','Prepare integration artifacts','Publish prepared integration candidate',
        'Inherited BASIC authority'].some(name=>outcomes.get(name)!=='success')
        || outcomes.get('Retain integration execution')!=='skipped'
        || outcomes.get('Publish develop integration')!=='skipped') {
        throw new Error('BLOCKED prior attempt is not an admitted unsealed qualification.');
    }
    const hostedFailed=outcomes.get(HOSTED_QUALIFICATION_JOB)==='failure';
    const fullSucceeded=outcomes.get(gate)==='success';
    const required=new Set(fullMatrixOwners().map(name=>'Develop integration / '+name));
    const fullFailed=jobs.some(job=>required.has(job.name) && job.conclusion==='failure');
    const hostedSucceeded=outcomes.get(HOSTED_QUALIFICATION_JOB)==='success';
    if (!(hostedFailed && fullSucceeded || hostedSucceeded && fullFailed && !fullSucceeded)) {
        throw new Error('BLOCKED prior attempt does not contain one successful branch and one failed sibling.');
    }
    const execution={run_id,run_attempt,workflow_sha:expected.workflow};
    const artifacts=maintenanceRows(call,`repos/${repository}/actions/runs/${run_id}/artifacts`,'artifacts');
    const basicArtifacts=artifacts.filter(row=>row.name==='develop-integration-inherited-basic');
    if (basicArtifacts.length!==1 || basicArtifacts[0].workflow_run?.head_sha!==expected.workflow) {
        throw new Error('BLOCKED original independent BASIC artifact is missing or ambiguous.');
    }
    const basic=basicArtifacts[0];
    readFeatureBasic({artifact_id:basic.id,artifact_sha256:basic.digest},
        {authority:expected.workflow,source:expected.candidate,tree:expected.tree,base:expected.base,run:run_id},
        repository,adapters,false);
    if (hostedSucceeded) {
        const hosted=hostedQualificationReceipt(repository,execution,jobs,call,adapters);
        if (!matchesHostedInputs(hosted.inputs,expected)) {
            throw new Error('BLOCKED the hosted branch lacks exact comparison-scope evidence.');
        }
        return {branch:'hosted',origin,execution,hosted};
    }
    const owners=jobs.filter(job=>required.has(job.name)).map(({id,name,status,conclusion})=>({id,name,status,conclusion}));
    verifyFeatureOwners(repository,execution,owners,call);
    const runtimeProof=loadFullOwnerRuntimeProof(repository,execution,expected,adapters);
    return {branch:'full',origin,execution,owners,runtimeProof};
}

/** Authenticate the exact execution archive produced by one run.
 * @param {string} repository Exact owner/repository.
 * @param {string} runId Original or current sealer run.
 * @param {import('./artifact-transport.mjs').ArtifactAdapters} adapters Independent provider and archive readers.
 * @returns {{record:Record<string,unknown>,provider:{artifact_id:number,artifact_digest:string,run_id:string}}} Parsed seal and provider identity.
 */
export function readFeatureExecutionArchive(repository,runId,adapters) {
    if (!/^[1-9]\d*$/.test(runId ?? '')) throw new Error('BLOCKED invalid qualification run.');
    const artifacts=maintenanceRows(adapters.api,`repos/${repository}/actions/runs/${runId}/artifacts`,'artifacts')
        .filter(row=>row.name==='develop-integration-execution');
    if (artifacts.length!==1) throw new Error('BLOCKED sealed feature execution artifact is missing or duplicated.');
    const artifact=artifacts[0];
    const {entries,provider}=readCoverageArtifact(repository,artifact.id,runId,artifact.digest,
        artifact.name,['develop-execution.json'],adapters);
    return {record:JSON.parse(entries.get('develop-execution.json').toString('utf8')),provider};
}

/** Load a sealed exact-candidate execution before scheduling another expensive FULL.
 * @param {string} repository Exact owner/repository.
 * @param {string} runId Explicit original qualification run.
 * @param {{candidate:string,tree:string,base:string}} expected Immutable candidate, complete input tree and observed develop base.
 * @param {import('./artifact-transport.mjs').ArtifactAdapters} adapters Independent provider/archive readers.
 * @returns {{record:Record<string,unknown>,provider:{artifact_id:number,artifact_digest:string,run_id:string}}} Original complete record and provider identity; publication failure alone does not invalidate successful sealed execution.
 */
export function loadFeatureExecution(repository,runId,expected,adapters) {
    const call=adapters.api;
    const {record,provider}=readFeatureExecutionArchive(repository,runId,adapters);
    const feature=record.feature_qualification;
    if (record.schema_version!==2 || record.repository!==repository || record.candidate_sha!==expected.candidate
        || record.source_sha!==expected.candidate || record.candidate_tree!==expected.tree
        || record.expected_develop_sha!==expected.base || record.source_base!==expected.base
        || String(record.run_id)!==runId || ![1,2].includes(feature?.schema_version)
        || feature.input_tree!==expected.tree) throw new Error('BLOCKED prior execution inputs changed.');
    const jobs=verifyFeatureOwners(repository,feature.execution,record.native_owners,call);
    const mixed=feature.schema_version===2;
    if (mixed!==Object.hasOwn(feature,'branch_recovery')) throw new Error('BLOCKED invalid branch recovery schema.');
    const run=call(`repos/${repository}/actions/runs/${runId}`);
    if (run.status!=='completed' || run.run_attempt!==Number(record.run_attempt) || run.head_sha!==record.workflow_sha) {
        throw new Error('BLOCKED prior qualification attempt is unfinished or superseded.');
    }
    const sealJobs=record.feature_qualification.execution.run_id===runId ? jobs
        : maintenanceRows(call,`repos/${repository}/actions/runs/${runId}/attempts/${record.run_attempt}/jobs`,'jobs');
    const seal=sealJobs.filter(job=>job.name==='Retain integration execution');
    if (seal.length!==1 || seal[0].status!=='completed' || seal[0].conclusion!=='success'
        || seal[0].run_id!==Number(runId) || seal[0].run_attempt!==Number(record.run_attempt)) {
        throw new Error('BLOCKED prior execution was not independently sealed.');
    }
    if (mixed) {
        const recovery=feature.branch_recovery;
        const partial=loadIndependentQualification(repository,recovery?.origin,
            {...expected,branch:record.source_branch,
                workflow:recovery?.branch==='full'?feature.execution.workflow_sha:feature.hosted?.workflow_sha},adapters);
        if (recovery.branch!==partial.branch || !feature.hosted
            || (partial.branch==='full' && (!isDeepStrictEqual(feature.execution,partial.execution)
                || !isDeepStrictEqual(record.native_owners,partial.owners)
                || !isDeepStrictEqual(feature.runtime_proof,partial.runtimeProof)))
            || (partial.branch==='hosted' && !isDeepStrictEqual(feature.hosted,partial.hosted))) {
            throw new Error('BLOCKED sealed independent branch differs from its authenticated producer.');
        }
    }
    if (Object.hasOwn(feature,'hosted') && feature.branch_recovery?.branch!=='hosted') {
        const hosted=feature.hosted;
        const producer=mixed?{run_id:hosted.run_id,run_attempt:hosted.run_attempt,workflow_sha:hosted.workflow_sha}:feature.execution;
        if (mixed && (!matchesHostedInputs(hosted.inputs,expected)
            || !sameHostedWorkflowAuthority(repository,hosted.workflow_sha,record.workflow_sha,call))) {
            throw new Error('BLOCKED sealed fresh hosted scope differs from the qualification authority.');
        }
        const origin=call(`repos/${repository}/actions/runs/${producer.run_id}`);
        const hostedJobs=producer.run_id===feature.execution.run_id ? jobs
            : maintenanceRows(call,`repos/${repository}/actions/runs/${producer.run_id}/attempts/${producer.run_attempt}/jobs`,'jobs');
        const failures=hostedJobs.filter(job=>!['success','skipped'].includes(job.conclusion));
        if (origin.id!==Number(producer.run_id) || origin.path!=='.github/workflows/develop-integration.yml'
            || origin.event!=='workflow_dispatch' || origin.status!=='completed'
            || origin.run_attempt!==Number(producer.run_attempt)
            || origin.head_sha!==producer.workflow_sha || !['success','failure'].includes(origin.conclusion)
            || (origin.conclusion==='failure' && (failures.length!==1
                || failures[0].name!=='Publish develop integration' || failures[0].conclusion!=='failure'))
            || (origin.conclusion==='success' && failures.length!==0)) {
            throw new Error('BLOCKED original hosted run did not finish qualification before any failure.');
        }
        const observed=hostedQualificationReceipt(repository,producer,hostedJobs,call,adapters);
        if (!isDeepStrictEqual(hosted,observed)) {
            throw new Error('BLOCKED sealed hosted qualification differs from provider provenance.');
        }
    }
    const runtimeRequired=verifyFeatureBasic(record.feature_qualification.basic,{authority:record.workflow_sha,
        source:expected.candidate,tree:expected.tree,base:expected.base,run:runId},repository,adapters);
    if (runtimeRequired) {
        const runtimeProof=loadFullOwnerRuntimeProof(repository,record.feature_qualification.execution,
            {candidate:expected.candidate,base:expected.base},adapters);
        if (!isDeepStrictEqual(record.feature_qualification.runtime_proof,runtimeProof)) {
            throw new Error('BLOCKED prior execution runtime-route proof differs from its authenticated provider artifact.');
        }
    } else if (Object.hasOwn(record.feature_qualification,'runtime_proof')) {
        throw new Error('BLOCKED historical execution has unexpected runtime-route proof schema.');
    }
    return {record,provider};
}
