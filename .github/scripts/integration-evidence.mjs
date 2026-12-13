/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/integration-evidence.mjs
 * Module Type: Protected Integration Evidence Verifier
 * Purpose: Authenticate exact integration checks, original run, owner evidence and immutable source lineage.
 * Responsibilities:
 *   - Validate retained integration payloads and protected authority updates
 *   - Verify provider-owned checks, jobs, artifacts, source and prepared candidate identities
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {isDeepStrictEqual} from 'node:util';
import {evidenceMatrixOwners,fullMatrixOwners,requireCurrentWorkflowOwners,requireIntegrationBasicProfile} from './ci-owner-contract.mjs';
import {readCoverageArtifact,completeCollection} from './artifact-transport.mjs';
import {INTEGRATION_OPTIONAL_JOBS,loadFeatureExecution,verifyFeatureBasic} from './feature-qualification.mjs';
import {integrationCheckBinding} from './release-owner-authorization.mjs';
import {command} from './github-api-transport.mjs';
import {fetchJobs} from './workflow-coverage.mjs';

/** Recursive server JSON data consumed by integration evidence validation.
 * @typedef {null|boolean|number|string|JsonValue[]|{[key: string]: JsonValue}} JsonValue
 */
/** Aggregate release record binding the integrated develop identity.
 * @typedef {{lifecycle_schema?:number,coverage_schema?:number,selected_develop_sha:string,winapp_changed?:boolean,integration?:IntegrationIdentity}} ReleaseRecord
 */
/** Server-owned workflow job row.
 * @typedef {{id?:number,name:string,status:string,conclusion:string|null,workflow_name?:string,run_id?:number,run_attempt?:number}} ReleaseJob
 */
/** Immutable integration run identity used by the evidence verifier.
 * @typedef {{candidate_sha:string,candidate_tree:string,workflow_sha:string,workflow_path:string,run_id:string,run_attempt:string,check_run_id:number,artifact_id:number,artifact_sha256:string}} IntegrationIdentity
 */

/** Authenticate exact-A integration through retained main history or one directly anchored protected-develop authority update.
 * @param {ReleaseRecord} record Aggregate release record containing integration identity and provider digest.
 * @param {string} repository Exact owner/repository identity.
 * @param {{api?:function(string,string=,(JsonValue|null)=):JsonValue,execute?:function(string,string[],(string|null)=):string,integrationJobs?:ReleaseJob[],anchorIntegrationJobs?:ReleaseJob[],anchorArtifacts?:{download?:function(string,number):Buffer},inheritedBasicArtifacts?:{download?:function(string,number):Buffer},integrationEvidence?:{payload:JsonValue,provider:{artifact_id:number,artifact_digest:string,run_id:string}}}} adapters Authenticated artifact and server readers; anchorIntegrationJobs, anchorArtifacts and inheritedBasicArtifacts isolate original main-owned jobs and complete independent ZIP bytes in hermetic fixtures only.
 * @returns {{candidate_sha:string,candidate_tree:string,workflow_sha:string,run_id:string,run_attempt:string}} Verified exact-A identity; incomplete transport, ancestry, checks, owner authorization or inherited BASIC proof throws. Historical authority validation never requires moving develop/source refs.
 */
export function verifyIntegrationEvidence(record,repository,adapters={}) {
    const evidence=adapters.integrationEvidence;
    const identity=record.integration;
    const payload=evidence?.payload;
    const provider=evidence?.provider;
    const sha=value=>typeof value==='string' && /^[a-f0-9]{40}$/.test(value);
    const digest=value=>typeof value==='string' && /^sha256:[a-f0-9]{64}$/.test(value);
    if (record.lifecycle_schema!==3 || record.coverage_schema!==1 || !identity || !payload || !provider
        || !sha(identity.candidate_sha) || identity.candidate_sha!==record.selected_develop_sha
        || !sha(identity.candidate_tree) || !sha(identity.workflow_sha)
        || identity.workflow_path!=='.github/workflows/develop-integration.yml'
        || !/^[1-9]\d*$/.test(identity.run_id ?? '') || !/^[1-9]\d*$/.test(identity.run_attempt ?? '')
        || !Number.isSafeInteger(identity.check_run_id) || identity.check_run_id<1
        || !Number.isSafeInteger(identity.artifact_id) || identity.artifact_id<1 || !digest(identity.artifact_sha256)
        || provider.artifact_id!==identity.artifact_id || provider.artifact_digest!==identity.artifact_sha256
        || provider.run_id!==identity.run_id) {
        throw new Error('BLOCKED exact develop integration artifact or provider identity is missing or inconsistent.');
    }
    const sourceSha=payload.source_sha,sourceBranch=payload.source_branch,developBase=payload.expected_develop_sha;
    const validFeatureBranch=typeof sourceBranch==='string' && /^feature\//.test(sourceBranch)
        && !/[\x00-\x20\x7f~^:?*\[\\]/.test(sourceBranch) && !sourceBranch.includes('@{')
        && !sourceBranch.includes('..') && !sourceBranch.endsWith('/') && !sourceBranch.endsWith('.')
        && sourceBranch.split('/').every(part=>part.length>0 && !part.startsWith('.') && !part.endsWith('.lock'));
    if (![1,2].includes(payload.schema_version) || payload.repository!==repository || !validFeatureBranch || !sha(sourceSha)
        || !sha(developBase) || payload.source_base!==developBase
        || payload.candidate_sha!==identity.candidate_sha || payload.candidate_tree!==identity.candidate_tree
        || payload.workflow_sha!==identity.workflow_sha || payload.workflow_path!==identity.workflow_path
        || String(payload.run_id)!==identity.run_id || String(payload.run_attempt)!==identity.run_attempt
        || !Array.isArray(payload.native_owners)) {
        throw new Error('BLOCKED integration payload does not match its immutable release record.');
    }
    const call=adapters.api;
    if (typeof call!=='function') throw new Error('BLOCKED integration server evidence reader is unavailable.');
    const requiredLabels=evidenceMatrixOwners(payload.native_owners,repository,identity.workflow_sha,call);
    const authorityMode=Object.hasOwn(payload,'authority_update');
    const featureMode=payload.schema_version===2;
    if (featureMode && (authorityMode || payload.feature_qualification?.schema_version!==1
        || payload.feature_qualification.input_tree!==identity.candidate_tree || sourceSha!==identity.candidate_sha)) {
        throw new Error('BLOCKED malformed versioned feature integration evidence.');
    }
    if (authorityMode) {
        const authority=payload.authority_update,anchor=authority?.anchor,basic=authority?.inherited_basic;
        const exactFields=(value,fields)=>value!==null && typeof value==='object' && !Array.isArray(value)
            && JSON.stringify(Object.keys(value).sort())===JSON.stringify(fields.slice().sort());
        if (!exactFields(authority,['anchor','inherited_basic']) || !exactFields(anchor,['identity','evidence'])
            || !exactFields(anchor.identity,['candidate_sha','candidate_tree','workflow_sha','workflow_path','run_id',
                'run_attempt','check_run_id','artifact_id','artifact_sha256'])
            || !exactFields(anchor.evidence,['payload','provider'])
            || !exactFields(anchor.evidence.provider,['artifact_id','artifact_digest','run_id'])
            || !anchor.evidence.payload || typeof anchor.evidence.payload!=='object'
            || Object.hasOwn(anchor.evidence.payload,'authority_update')
            || !(exactFields(basic,['schema_version','authority_sha','source_sha','source_tree','comparison_base',
                'profile','suites','successful','report_sha256','root_binding','artifact_id','artifact_sha256'])
                || exactFields(basic,['schema_version','authority_sha','source_sha','source_tree','comparison_base',
                    'profile','suites','successful','report_sha256','root_binding','runtime_plan_admission',
                    'artifact_id','artifact_sha256']))
            || anchor.identity.candidate_sha!==identity.workflow_sha || identity.workflow_sha!==developBase
            || basic.schema_version!==1 || basic.authority_sha!==identity.workflow_sha || basic.source_sha!==sourceSha
            || !sha(basic.source_tree) || basic.comparison_base!==developBase || basic.profile!=='basic'
            || JSON.stringify(basic.suites)!==JSON.stringify(['php-lint','js-lint','source-documentation-changed'])
            || basic.successful!==true || !digest(basic.report_sha256)
            || !Number.isSafeInteger(basic.artifact_id) || basic.artifact_id<1 || !digest(basic.artifact_sha256)
            || basic.root_binding!=='trusted-evaluator-candidate-root-v1'
            || JSON.stringify(payload.basic_profile)!==JSON.stringify(['php-lint-changed','js-lint-changed','source-documentation-changed'])
            || ['recovery_mode','observed_develop_sha','ref_write','mode','override','integration_recovery','harness_installation']
                .some(key=>Object.hasOwn(payload,key))) {
            throw new Error('BLOCKED authority update lacks a direct main-owned anchor or exact inherited whole BASIC proof.');
        }
        const transport=readCoverageArtifact(repository,anchor.identity.artifact_id,anchor.identity.run_id,
            anchor.identity.artifact_sha256,'develop-integration-record',['develop-integration.json'],
            {...adapters.anchorArtifacts,api:call});
        const original=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(transport.entries.get('develop-integration.json')));
        if (!isDeepStrictEqual(original,anchor.evidence.payload) || !isDeepStrictEqual(transport.provider,anchor.evidence.provider)) {
            throw new Error('BLOCKED embedded authority anchor differs from its authenticated original archive bytes.');
        }
        verifyIntegrationEvidence({lifecycle_schema:3,coverage_schema:1,selected_develop_sha:identity.workflow_sha,
            integration:anchor.identity},repository,{api:call,execute:adapters.execute,
            integrationEvidence:anchor.evidence,integrationJobs:adapters.anchorIntegrationJobs});
        // Immutable earlier installations retain their authenticated unsharded
        // PHP 8.1/8.5 workflow. This read path cannot authorize a live publisher.
        const ownerVersion=JSON.stringify(requiredLabels)===JSON.stringify(fullMatrixOwners(2))?2:3;
        requireCurrentWorkflowOwners(repository,identity.workflow_sha,call,ownerVersion);
        verifyFeatureBasic(basic,{authority:identity.workflow_sha,source:sourceSha,tree:basic.source_tree,
            base:developBase,run:identity.run_id},repository,{...adapters.inheritedBasicArtifacts,api:call});
    }
    if (authorityMode && ![2,3].some(version=>JSON.stringify(requiredLabels)===JSON.stringify(fullMatrixOwners(version)))) {
        throw new Error('BLOCKED authority update requires the current PHP 8.1/8.5 native FULL owners.');
    }
    const requiredOwners=requiredLabels.map(name=>'Develop integration / '+name);
    const owners=payload.native_owners;
    if (owners.length!==requiredOwners.length || owners.some(owner=>!owner || !Number.isSafeInteger(owner.id) || owner.id<1
        || owner.status!=='completed' || owner.conclusion!=='success')
        || new Set(owners.map(owner=>owner.id)).size!==owners.length
        || requiredOwners.some(name=>owners.filter(owner=>owner.name===name).length!==1)) {
        throw new Error('BLOCKED exact-A integration payload lacks one or more full native qualification owners.');
    }
    const run=call(`repos/${repository}/actions/runs/${identity.run_id}/attempts/${identity.run_attempt}`);
    if (run?.id!==Number(identity.run_id) || run.run_attempt!==Number(identity.run_attempt)
        || run.path!==identity.workflow_path || run.event!=='workflow_dispatch'
        || (featureMode ? !/^(?:main|feature\/.+)$/.test(run.head_branch ?? '') : run.head_branch!==(authorityMode?'develop':'main'))
        || run.head_sha!==identity.workflow_sha || run.name!=='Integrate into develop'
        || run.status!=='completed' || run.conclusion!=='success') {
        throw new Error('BLOCKED integration workflow attempt is not the successful trusted source run.');
    }
    if (authorityMode) {
        const owner=repository.split('/')[0];
        if (run.actor?.login?.toLowerCase()!==owner.toLowerCase()
            || run.triggering_actor?.login?.toLowerCase()!==owner.toLowerCase()
            || !['admin','maintain'].includes(call(`repos/${repository}/collaborators/${encodeURIComponent(owner)}/permission`)?.permission)) {
            throw new Error('BLOCKED protected-develop authority update requires the repository owner with maintainer permission.');
        }
    }
    const checkInventory=completeCollection(call,`repos/${repository}/commits/${identity.candidate_sha}/check-runs`,
        'check_runs','filter=all');
    for (const name of ['Develop integration qualification','Complete required CI matrix']) {
        const matches=checkInventory.filter(check=>check.name===name
            && check.external_id===`integration:${identity.run_id}:${identity.run_attempt}:${identity.candidate_sha}`);
        const newer=checkInventory.some(check=>{
            const binding=integrationCheckBinding(check.external_id);
            return check.name===name && check.app?.id===15368 && check.head_sha===identity.candidate_sha
                && binding?.sha===identity.candidate_sha && check.id>matches[0]?.id;
        });
        if (matches.length!==1 || newer || matches[0].app?.id!==15368 || matches[0].head_sha!==identity.candidate_sha
            || matches[0].status!=='completed' || matches[0].conclusion!=='success'
            || (name==='Develop integration qualification' && matches[0].id!==identity.check_run_id)) {
            throw new Error('BLOCKED exact-A integration qualification check is missing, stale or red: '+name);
        }
    }
    const workflowCommit=call(`repos/${repository}/commits/${identity.workflow_sha}`);
    if (workflowCommit?.sha!==identity.workflow_sha) {
        throw new Error('BLOCKED integration workflow source is unavailable.');
    }
    if (!authorityMode && !featureMode) {
        const mainRef=call(`repos/${repository}/git/ref/heads/main`),mainSha=mainRef?.object?.sha;
        if (mainRef?.ref!=='refs/heads/main' || mainRef.object?.type!=='commit' || !sha(mainSha)) {
            throw new Error('BLOCKED integration current main ref is unavailable.');
        }
        const lineage=mainSha===identity.workflow_sha ? {status:'identical',merge_base_commit:{sha:identity.workflow_sha}}
            : call(`repos/${repository}/compare/${identity.workflow_sha}...${mainSha}`);
        if (!['ahead','identical'].includes(lineage?.status) || lineage?.merge_base_commit?.sha!==identity.workflow_sha) {
            throw new Error('BLOCKED integration workflow source is not in retained main history.');
        }
    }
    const candidate=call(`repos/${repository}/commits/${identity.candidate_sha}`);
    if (candidate?.sha!==identity.candidate_sha || candidate.commit?.tree?.sha!==identity.candidate_tree) {
        throw new Error('BLOCKED integrated develop candidate or tree is unavailable or changed.');
    }
    const source=call(`repos/${repository}/commits/${sourceSha}`);
    if (source?.sha!==sourceSha || source.parents?.length!==1 || source.parents[0]?.sha!==developBase) {
        throw new Error('BLOCKED integration source S is not the recorded single-child develop candidate from P.');
    }
    if (authorityMode && source.commit?.tree?.sha!==payload.authority_update.inherited_basic.source_tree) {
        throw new Error('BLOCKED inherited BASIC source tree differs from immutable source S.');
    }
    if (!featureMode) requireIntegrationBasicProfile(payload.basic_profile,repository,authorityMode?sourceSha:identity.workflow_sha,call);
    if (identity.candidate_sha!==sourceSha) {
        if (candidate.parents?.length!==1 || candidate.parents[0]?.sha!==sourceSha) {
            throw new Error('BLOCKED integrated A is not the recorded generated-only child of source S.');
        }
        const prepared=call(`repos/${repository}/compare/${sourceSha}...${identity.candidate_sha}`);
        const generatedPaths=new Set(['app/runtime/modules.php','app/production-files.json','app/core-manifest.json']);
        if (prepared?.base_commit?.sha!==sourceSha || prepared?.merge_base_commit?.sha!==sourceSha
            || prepared.ahead_by!==1 || prepared.behind_by!==0 || prepared.status!=='ahead'
            || !Array.isArray(prepared.files) || prepared.files.length<1 || prepared.files.length>generatedPaths.size
            || prepared.files.some(file=>!generatedPaths.has(file.filename) || file.status!=='modified')) {
            throw new Error('BLOCKED prepared integration candidate A contains a non-generated source change.');
        }
    }
    if (featureMode) {
        const feature=payload.feature_qualification;
        const original=loadFeatureExecution(repository,feature.execution?.run_id,
            {candidate:identity.candidate_sha,tree:identity.candidate_tree,base:developBase},
            {...adapters.inheritedBasicArtifacts,api:call,download:adapters.executionArtifacts?.download ?? adapters.inheritedBasicArtifacts?.download});
        if (!isDeepStrictEqual(feature.execution,original.record.feature_qualification.execution)
            || !isDeepStrictEqual(owners,original.record.native_owners)) throw new Error('BLOCKED reused feature execution differs from its sealed source.');
        verifyFeatureBasic(feature.basic,{authority:identity.workflow_sha,source:sourceSha,tree:identity.candidate_tree,
            base:developBase,run:identity.run_id},repository,{...adapters.inheritedBasicArtifacts,api:call});
        const stages=['Select squashed source','Prepare integration artifacts','Publish prepared integration candidate',
            'Inherited BASIC authority','Retain integration execution','Publish develop integration'];
        const jobs=Array.isArray(adapters.integrationJobs)?adapters.integrationJobs
            : fetchJobs(repository,identity.run_id,Number(identity.run_attempt),identity.candidate_sha,adapters.execute ?? command,call,'integration');
        for (const name of stages) {
            const matches=jobs.filter(job=>job.name===name);
            if (matches.length!==1 || matches[0].status!=='completed' || matches[0].conclusion!=='success'
                || matches[0].run_id!==Number(identity.run_id) || matches[0].run_attempt!==Number(identity.run_attempt)
                || matches[0].workflow_name!=='Integrate into develop') throw new Error('BLOCKED incomplete feature publication stage: '+name);
        }
        return {candidate_sha:identity.candidate_sha,candidate_tree:identity.candidate_tree,
            workflow_sha:identity.workflow_sha,run_id:identity.run_id,run_attempt:identity.run_attempt};
    }
    const jobs=Array.isArray(adapters.integrationJobs) ? adapters.integrationJobs
        : fetchJobs(repository,identity.run_id,Number(identity.run_attempt),identity.candidate_sha,adapters.execute ?? command,call,'integration');
    const nativeJobs=jobs.filter(job=>requiredOwners.includes(job.name));
    const ownerById=new Map(owners.map(owner=>[owner.id,owner]));
    const nonOwnerJobs=jobs.filter(job=>!requiredOwners.includes(job.name));
    const releaseAudit='Develop integration / Authoritative release audit';
    const auxiliaryNames=['Select squashed source','Prepare integration artifacts','Publish prepared integration candidate','Publish develop integration'];
    const inheritedJobName='Inherited BASIC authority';
    if (authorityMode) auxiliaryNames.push(inheritedJobName);
    else {
        const skippedInherited=nonOwnerJobs.filter(job=>job.name===inheritedJobName);
        if (skippedInherited.length>1 || skippedInherited.some(job=>job.workflow_name!=='Integrate into develop'
            || job.run_id!==Number(identity.run_id) || job.run_attempt!==Number(identity.run_attempt)
            || job.status!=='completed' || job.conclusion!=='skipped')) {
            throw new Error('BLOCKED an ordinary integration must uniquely skip the optional inherited BASIC authority job.');
        }
    }
    const auxiliaryJobs=nonOwnerJobs.filter(job=>auxiliaryNames.includes(job.name));
    if (nativeJobs.length!==requiredOwners.length || ownerById.size!==requiredOwners.length || owners.some(owner=>{
        const matches=jobs.filter(job=>job.id===owner.id);
        return matches.length!==1 || !requiredOwners.includes(matches[0].name)
            || matches[0].workflow_name!=='Integrate into develop' || matches[0].run_id!==Number(identity.run_id)
            || matches[0].run_attempt!==Number(identity.run_attempt) || matches[0].status!==owner.status
            || matches[0].conclusion!==owner.conclusion;
    }) || auxiliaryJobs.length!==auxiliaryNames.length
        || auxiliaryNames.some(name=>auxiliaryJobs.filter(job=>job.name===name).length!==1)
        || auxiliaryJobs.some(job=>job.workflow_name!=='Integrate into develop'
            || job.run_id!==Number(identity.run_id) || job.run_attempt!==Number(identity.run_attempt)
            || job.status!=='completed' || job.conclusion!=='success')
        || INTEGRATION_OPTIONAL_JOBS.some(name=>nonOwnerJobs.filter(job=>job.name===name).length>1)
        || nonOwnerJobs.some(job=>job.name===releaseAudit || INTEGRATION_OPTIONAL_JOBS.includes(job.name)
            ? job.workflow_name!=='Integrate into develop' || job.run_id!==Number(identity.run_id)
                || job.run_attempt!==Number(identity.run_attempt) || job.status!=='completed' || job.conclusion!=='skipped'
            : !auxiliaryNames.includes(job.name) && !(job.name===inheritedJobName && !authorityMode))) {
        throw new Error('BLOCKED integration payload native owners differ from the server job/check inventory.');
    }
    return {candidate_sha:identity.candidate_sha,candidate_tree:identity.candidate_tree,
        workflow_sha:identity.workflow_sha,run_id:identity.run_id,run_attempt:identity.run_attempt};
}
