/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/feature_qualification_test.mjs
 * Module Type: Feature Qualification Regression
 * Purpose: Exercise owner-selected feature FULL, sealed publication recovery and develop-owned release sources.
 * Responsibilities: Preserve real native owner requirements while avoiding main-only and historical archive prerequisites.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {loadFeatureExecution,loadIndependentQualification,verifyFeatureBasic,verifyFeatureOwners,
    verifyFeatureJobInventory,HOSTED_QUALIFICATION_JOB,HOSTED_QUALIFICATION_STEPS} from '../.github/scripts/feature-qualification.mjs';
import {bindTrustedBasicReport} from '../.github/scripts/trusted-basic.mjs';
import {bindRuntimePlanAdmission} from '../.github/scripts/runtime-plan-admission.mjs';
import {loadDevelopSource} from '../.github/scripts/coverage-artifacts.mjs';
import {releaseStableMain,verifyMaintenanceMainBridge} from '../.github/scripts/release-origin.mjs';
import {fullMatrixLogicalOwners,fullMatrixOwners} from '../.github/scripts/ci-owner-contract.mjs';
import {coverageFixtureZip} from './support/coverage_artifact_fixture.mjs';
import {ciOwnerWorkflowResponse} from './support/ci_owner_fixture.mjs';
import {canReuseHostedQualification,requireMatchingQualificationAuthority} from '../.github/scripts/develop-integration.mjs';
import {qualifyCiInstallation} from '../.github/scripts/ci-installation.mjs';

{
    const runId=100,attempt=1;
    const mandatory={name:'Develop integration / Complete required CI matrix',
        run_id:runId,run_attempt:attempt,workflow_name:'Integrate into develop',
        status:'completed',conclusion:'success'};
    const skipped={...mandatory,name:'Issue 445 exact prepared WinApp evidence',
        conclusion:'skipped'};
    const capacityGate={...mandatory,name:'Verify applicable log capacity'};
    const skippedCapacity=[
        'Develop integration / Validate isolated capacity dispatch',
        'Develop integration / Log capacity ${{ matrix.owner }} / ${{ matrix.engine.slug }}',
    ].map(name=>({...skipped,name}));
    const expected=new Set([mandatory.name,capacityGate.name]);
    verifyFeatureJobInventory([mandatory,capacityGate],expected,runId,attempt);
    verifyFeatureJobInventory([mandatory,capacityGate,skipped,...skippedCapacity],expected,runId,attempt);
    const planning={...mandatory,name:'Plan applicable log capacity'};
    const selected=new Set([...expected,planning.name]);
    verifyFeatureJobInventory([mandatory,planning,capacityGate],selected,runId,attempt);
    verifyFeatureJobInventory([mandatory,{...planning,conclusion:'skipped'},capacityGate],expected,runId,attempt);
    assert.throws(()=>verifyFeatureJobInventory([mandatory,planning,capacityGate],expected,runId,attempt),
        /BLOCKED unexpected native feature qualification job/);
    for (const placeholder of skippedCapacity) {
        assert.throws(()=>verifyFeatureJobInventory([mandatory,capacityGate,{...placeholder,conclusion:'success'}],
            expected,runId,attempt),/BLOCKED unexpected native feature qualification job/);
        assert.throws(()=>verifyFeatureJobInventory([mandatory,capacityGate,placeholder,placeholder],
            expected,runId,attempt),/BLOCKED unexpected native feature qualification job/);
    }
    for (const patch of [
        {name:'Unexpected optional workflow'},
        {status:'queued',conclusion:null},
        {conclusion:'success'}, {conclusion:'failure'},
        {run_id:101}, {run_attempt:2}, {workflow_name:'Unrelated workflow'},
    ]) {
        assert.throws(()=>verifyFeatureJobInventory([mandatory,{...skipped,...patch}],
            expected,runId,attempt),/BLOCKED unexpected native feature qualification job/);
    }
    assert.throws(()=>verifyFeatureJobInventory([mandatory,skipped,{...skipped}],
        expected,runId,attempt),/BLOCKED unexpected native feature qualification job/);
}

/** Build real in-memory archives and independently mutable provider evidence for a feature execution.
 * @param {boolean} [scoped=false] Include complete hosted scope and archive bytes.
 * @param {boolean} hosted Include modern hosted evidence in the retained seal.
 * @returns {{repository:string,expected:{candidate:string,tree:string,base:string},record:Record<string,unknown>,run:Record<string,unknown>,jobs:Record<string,unknown>[],api:function(string):Record<string,unknown>,download:function(string,number):Buffer,hostedArtifact:Record<string,unknown>,logicalProof:Record<string,unknown>}} Inert exact-source execution and provider records; no Git or network writes occur.
 */
function featureFixture(hosted=false,scoped=false) {
    const repository='owner/gallery',candidate='a'.repeat(40),tree='b'.repeat(40),base='c'.repeat(40),authority=hosted?candidate:'d'.repeat(40);
    const run={id:100,run_attempt:1,head_sha:authority,head_branch:'feature/test-changes',
        path:'.github/workflows/develop-integration.yml',event:'workflow_dispatch',status:'completed',conclusion:'failure',
        actor:{login:'owner'},triggering_actor:{login:'owner'}};
    const jobs=fullMatrixOwners().map((name,index)=>({id:1000+index,name:'Develop integration / '+name,
        workflow_name:'Integrate into develop',run_id:100,run_attempt:1,status:'completed',conclusion:'success'}));
    jobs.push({id:1100,name:'Retain integration execution',workflow_name:'Integrate into develop',
        run_id:100,run_attempt:1,status:'completed',conclusion:'success'});
    const report={profile:'basic',status:'PASS',source:{head_sha:candidate,comparison_base:base,worktree_dirty:false},
        tasks:['php-lint','js-lint','source-documentation-changed'].map(id=>({id,status:'PASS'}))};
    const reportBytes=Buffer.from(JSON.stringify(report));
    const basic=bindTrustedBasicReport(report,{authority,source:candidate,tree,base},reportBytes);
    const comparator={schema_version:1,scope:'runtime-plan-qualification',base_sha:base,candidate_sha:candidate,
        status:'PASS',plan:{base:{},candidate:{}},routes:{},dependency_diff:{},problems:[]};
    const comparatorBytes=Buffer.from(JSON.stringify(comparator)+'\n');
    const runtimeAdmission=bindRuntimePlanAdmission(comparator,{base_sha:base,candidate_sha:candidate,policy_sha:base,
        baseline_sha256:'sha256:'+'1'.repeat(64)},comparatorBytes);
    const runtimeRecord={schema_version:1,scope:'runtime-plan-admission-record',comparator,admission:runtimeAdmission};
    const retainedBasic={...basic,runtime_plan_admission:runtimeAdmission};
    const basicBytes=coverageFixtureZip([['trusted-basic.json',Buffer.from(JSON.stringify(retainedBasic))],
        ['trusted-basic.json.report.json',reportBytes],['runtime-plan-admission.json',Buffer.from(JSON.stringify(runtimeRecord))],
        ['runtime-plan-admission.json.report.json',comparatorBytes]]);
    const basicDigest='sha256:'+createHash('sha256').update(basicBytes).digest('hex');
    const runtimeProof={artifact_id:400,artifact_digest:'',run_id:'100'};
    const logicalProof={schema:'full-ci-logical-owner-proof-v1',A:candidate,P:base,W:authority,
        workflow_run:'100',workflow_attempt:'1',
        logical_owners:fullMatrixLogicalOwners(5).map(owner=>({owner,result:'success'})),
        runtime_route_evidence:['mariadb:10.11','mariadb:11.4','mysql:8.4'].map(database=>({
            database,php_version:'8.5.0',database_version:database.split(':')[1]+'.1',route_count:2,
            samples_per_route:4,report_sha256:'sha256:'+'1'.repeat(64),routes:{route_one:{},route_two:{}},
        }))};
    const proofBytes=coverageFixtureZip([['full-ci-logical-owner-proof.json',Buffer.from(JSON.stringify(logicalProof))]]);
    runtimeProof.artifact_digest='sha256:'+createHash('sha256').update(proofBytes).digest('hex');
    const record={schema_version:2,repository,source_branch:'feature/test-changes',source_sha:candidate,
        candidate_sha:candidate,candidate_tree:tree,source_base:base,expected_develop_sha:base,
        workflow_sha:authority,workflow_path:run.path,run_id:'100',run_attempt:'1',native_owners:jobs.slice(0,-1),
        feature_qualification:{schema_version:1,input_tree:tree,basic:{...retainedBasic,artifact_id:300,artifact_sha256:basicDigest},
            execution:{run_id:'100',run_attempt:'1',workflow_sha:authority},runtime_proof:runtimeProof}};
    const hostedArtifact={id:500,name:'develop-integration-hosted-qualification',
        digest:'sha256:'+'5'.repeat(64),expired:false,size_in_bytes:100,
        workflow_run:{id:100,head_sha:authority}};
    if (hosted) {
        jobs.push({id:1200,name:'Inherited BASIC authority',workflow_name:'Integrate into develop',
            run_id:100,run_attempt:1,status:'completed',conclusion:'success',
            steps:HOSTED_QUALIFICATION_STEPS.map(name=>({name,status:'completed',conclusion:'success'}))},
        {id:1201,name:'Publish develop integration',workflow_name:'Integrate into develop',
            run_id:100,run_attempt:1,status:'completed',conclusion:'failure'});
        record.feature_qualification.hosted={...record.feature_qualification.execution,
            job_id:1200,artifact_id:hostedArtifact.id,artifact_digest:hostedArtifact.digest};
    }
    const inputs={schema_version:1,candidate_sha:candidate,base_sha:base,tree_sha:tree,
        main_sha:'7'.repeat(40),comparison_base:'7'.repeat(40)};
    const scopeBytes=coverageFixtureZip([['hosted-inputs.json',Buffer.from(JSON.stringify(inputs))]]);
    const hostedBytes=coverageFixtureZip([['report.json',Buffer.from('{"status":"PASS"}')]]);
    const scopeArtifact={...hostedArtifact,id:501,name:'develop-integration-hosted-inputs',
        size_in_bytes:scopeBytes.length,digest:'sha256:'+createHash('sha256').update(scopeBytes).digest('hex')};
    if (scoped) {
        hostedArtifact.size_in_bytes=hostedBytes.length;
        hostedArtifact.digest='sha256:'+createHash('sha256').update(hostedBytes).digest('hex');
        Object.assign(record.feature_qualification.hosted,{artifact_digest:hostedArtifact.digest,
            inputs:{...inputs,artifact_id:scopeArtifact.id,artifact_digest:scopeArtifact.digest}});
        jobs.find(job=>job.name==='Inherited BASIC authority').steps.push({
            name:'Retain hosted qualification inputs',status:'completed',conclusion:'success'});
    }
    const bytes=coverageFixtureZip([['develop-execution.json',Buffer.from(JSON.stringify(record))]]);
    const digest='sha256:'+createHash('sha256').update(bytes).digest('hex');
    const metadata=(id,name,data,hash)=>({id,name,digest:hash,expired:false,size_in_bytes:data.length,workflow_run:{id:100}});
    const executionArtifact=metadata(200,'develop-integration-execution',bytes,digest);
    const proofArtifact=metadata(400,'full-ci-logical-owner-proof',proofBytes,runtimeProof.artifact_digest);
    const workflowBlob=Buffer.from('name: Integrate into develop\n- name: Compare runtime plan under frozen develop policy\n');
    const workflowBlobSha='f'.repeat(40),workflowTreeSha='e'.repeat(40);
    const api=path=>{
        const workflow=ciOwnerWorkflowResponse(path);if (workflow) return workflow;
        if (path.endsWith('/collaborators/owner/permission')) return {permission:'admin'};
        if (path.endsWith('/commits/'+authority)) return {sha:authority,commit:{tree:{sha:workflowTreeSha}}};
        if (path.endsWith('/git/trees/'+workflowTreeSha+'?recursive=1')) return {sha:workflowTreeSha,truncated:false,tree:[
            {path:'.github/scripts/runtime-plan-admission.mjs',mode:'100644',type:'blob',sha:'1'.repeat(40)},
            {path:'.github/workflows/develop-integration.yml',mode:'100644',type:'blob',sha:workflowBlobSha},
        ]};
        if (path.endsWith('/git/blobs/'+workflowBlobSha)) return {sha:workflowBlobSha,encoding:'base64',
            size:workflowBlob.length,content:workflowBlob.toString('base64')};
        if (path.endsWith('/actions/runs/100')) return structuredClone(run);
        if (path.endsWith('/actions/runs/100/attempts/1/jobs?per_page=100&page=1')) return {total_count:jobs.length,jobs:structuredClone(jobs)};
        if (path.endsWith('/actions/runs/100/artifacts?per_page=100&page=1')) {
            const artifacts=[executionArtifact,proofArtifact,...(hosted?[hostedArtifact]:[]),
                ...(scoped?[scopeArtifact,{...metadata(300,'develop-integration-inherited-basic',basicBytes,basicDigest),
                    workflow_run:{id:100,head_sha:authority}}]:[])];
            return {total_count:artifacts.length,artifacts};
        }
        if (path.endsWith('/actions/artifacts/501')) return scopeArtifact;
        if (path.endsWith('/actions/artifacts/500')) return hostedArtifact;
        if (path.endsWith('/actions/artifacts/200')) return executionArtifact;
        if (path.endsWith('/actions/artifacts/400')) return proofArtifact;
        if (path.endsWith('/actions/artifacts/300')) return metadata(300,'develop-integration-inherited-basic',basicBytes,basicDigest);
        throw new Error('Unexpected fixture API: '+path);
    };
    return {repository,expected:{candidate,tree,base},record,run,jobs,api,hostedArtifact,logicalProof,
        download:(_repository,id)=>new Map([[200,bytes],[300,basicBytes],[400,proofBytes],
            [500,hostedBytes],[501,scopeBytes]]).get(id)};
}

/** Model either direction of an admitted sibling failure without a global seal.
 * @param {'hosted'|'full'} successful Successful independent branch.
 * @returns {ReturnType<typeof featureFixture>} Original provider run, attempts, jobs and authentic in-memory archives.
 */
function independentFixture(successful) {
    const f=featureFixture(true,true);
    const hosted=f.jobs.find(job=>job.name==='Inherited BASIC authority');
    hosted.name=HOSTED_QUALIFICATION_JOB;
    for (const [index,name] of ['Select squashed source','Prepare integration artifacts',
        'Publish prepared integration candidate','Inherited BASIC authority'].entries()) {
        f.jobs.push({name,id:1300+index,run_id:100,run_attempt:1,
            workflow_name:'Integrate into develop',status:'completed',conclusion:'success'});
    }
    for (const name of ['Retain integration execution','Publish develop integration']) {
        f.jobs.find(job=>job.name===name).conclusion='skipped';
    }
    const failed=successful==='hosted' ? 'Develop integration / Complete required CI matrix' : HOSTED_QUALIFICATION_JOB;
    f.jobs.find(job=>job.name===failed).conclusion='failure';
    return f;
}

for (const branch of ['full','hosted']) {
    const f=independentFixture(branch);
    const expected={...f.expected,branch:f.run.head_branch,workflow:f.run.head_sha};
    const verified=loadIndependentQualification(f.repository,'100/1',expected,f);
    assert.equal(verified.branch,branch);
    assert.equal(verified.execution.run_id,'100');
    assert.equal(verified.execution.run_attempt,'1');
    assert.equal(branch==='full'?verified.runtimeProof.artifact_id:verified.hosted.artifact_id,branch==='full'?400:500);
    assert.equal(branch==='full'?verified.owners.length:verified.hosted.inputs.candidate_sha,
        branch==='full'?fullMatrixOwners().length:expected.candidate);
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/BLOCKED/);
    for (const patch of [{candidate:'f'.repeat(40)},{tree:'f'.repeat(40)},{base:'f'.repeat(40)},
        {workflow:'f'.repeat(40)},{branch:'feature/other'}]) {
        assert.throws(()=>loadIndependentQualification(f.repository,'100/1',{...expected,...patch},f),/BLOCKED/);
    }
    assert.throws(()=>loadIndependentQualification(f.repository,'100/2',expected,f),/exact prepared/);
    f.run.run_attempt=2;
    assert.throws(()=>loadIndependentQualification(f.repository,'100/1',expected,f),/superseded/);
    f.run.run_attempt=1;
    f.run.triggering_actor.login='other';
    assert.throws(()=>loadIndependentQualification(f.repository,'100/1',expected,f),/unauthorized/);
    f.run.triggering_actor.login='owner';
    const job=f.jobs.find(row=>row.name===(branch==='hosted'?HOSTED_QUALIFICATION_JOB:'Develop integration / Complete required CI matrix'));
    job.run_attempt=2;
    assert.throws(()=>loadIndependentQualification(f.repository,'100/1',expected,f),/mixes attempts/);
    job.run_attempt=1;
    job.conclusion='failure';
    assert.throws(()=>loadIndependentQualification(f.repository,'100/1',expected,f),/one successful branch/);
    job.conclusion='success';
    const changedArchive=branch==='full'?400:500;
    assert.throws(()=>loadIndependentQualification(f.repository,'100/1',expected,{...f,
        download:(repo,id)=>id===changedArchive?Buffer.alloc(f.download(repo,id).length):f.download(repo,id),
    }),/digest/);
    if (branch==='hosted') {
        job.steps.find(step=>step.name===HOSTED_QUALIFICATION_STEPS[0]).conclusion='skipped';
        assert.throws(()=>loadIndependentQualification(f.repository,'100/1',expected,f),/successful native hosted/);
    } else {
        const owner=f.jobs.findIndex(row=>row.name.startsWith('Develop integration / ') && row!==job);
        f.jobs.splice(owner,1);
        assert.throws(()=>loadIndependentQualification(f.repository,'100/1',expected,f),/native FULL owners are mixed, missing or duplicated/);
    }
}

for (const branch of ['full','hosted']) {
    const f=independentFixture(branch);
    const expected={...f.expected,branch:f.run.head_branch,workflow:f.run.head_sha};
    const original=loadIndependentQualification(f.repository,'100/1',expected,f);
    const record=structuredClone(f.record);
    record.run_id='101';
    const feature=record.feature_qualification;
    feature.schema_version=2;
    feature.branch_recovery={branch,origin:'100/1'};
    const hosted=feature.hosted;
    const runtimeBytes=coverageFixtureZip([['full-ci-logical-owner-proof.json',Buffer.from(JSON.stringify({
        ...f.logicalProof,workflow_run:'101',
    }))]]);
    if (branch==='full') {
        record.native_owners=original.owners;
        Object.assign(hosted,{run_id:'101',job_id:3100,artifact_id:503});
        hosted.inputs.artifact_id=502;
    } else {
        record.native_owners=record.native_owners.map(({id,name,status})=>({id:id+10000,name,status,conclusion:'success'}));
        feature.execution.run_id='101';
        feature.runtime_proof={run_id:'101',artifact_id:401,
            artifact_digest:'sha256:'+createHash('sha256').update(runtimeBytes).digest('hex')};
    }
    record.feature_qualification.basic.artifact_id=301;
    const jobIdentity={run_id:101,run_attempt:1,workflow_name:'Integrate into develop',
        status:'completed',conclusion:'success'};
    const jobs=[{...jobIdentity,id:3100,name:HOSTED_QUALIFICATION_JOB,steps:[
        ...HOSTED_QUALIFICATION_STEPS,'Retain hosted qualification inputs',
    ].map(name=>({name,status:'completed',conclusion:'success'}))},
    {...jobIdentity,id:3101,name:'Retain integration execution'},
    ...(branch==='hosted'?record.native_owners.map(row=>({...jobIdentity,...row})):[])];
    const currentRun={...f.run,id:101,conclusion:'success'};
    const sealBytes=coverageFixtureZip([['develop-execution.json',Buffer.from(JSON.stringify(record))]]);
    const providerRun={id:101,head_sha:record.workflow_sha};
    const artifacts=[{id:201,name:'develop-integration-execution',expired:false,size_in_bytes:sealBytes.length,
        digest:'sha256:'+createHash('sha256').update(sealBytes).digest('hex'),workflow_run:providerRun},
    ...[[300,301],[500,503],[501,502]].map(([originalId,id])=>({
        ...f.api(`repos/${f.repository}/actions/artifacts/${originalId}`),id,workflow_run:providerRun,
    })),
    ...(branch==='hosted'?[{id:401,name:'full-ci-logical-owner-proof',expired:false,size_in_bytes:runtimeBytes.length,
        digest:feature.runtime_proof.artifact_digest,workflow_run:providerRun}]:[])];
    /** Read one later completed mixed seal alongside the independently authenticated origin.
     * @param {string} path Exact fixture provider path.
     * @returns {Record<string,unknown>} The requested provider row or collection.
     */
    const api=path=>{
        if (path.endsWith('/actions/runs/101')) return currentRun;
        if (path.includes('/actions/runs/101/attempts/1/jobs')) return {total_count:jobs.length,jobs};
        if (path.includes('/actions/runs/101/artifacts')) return {total_count:artifacts.length,artifacts};
        return artifacts.find(row=>path.endsWith('/actions/artifacts/'+row.id)) ?? f.api(path);
    };
    /** Return the original bytes associated with each fixture artifact.
     * @param {string} repository Exact fixture repository.
     * @param {number} id Synthetic provider identity.
     * @returns {Buffer} Independently hashed archive bytes.
     */
    const download=(repository,id)=>id===201?sealBytes:id===401?runtimeBytes:f.download(repository,new Map([[301,300],[503,500],[502,501]]).get(id) ?? id);
    const mixed=loadFeatureExecution(f.repository,'101',f.expected,{api,download}).record;
    assert.deepEqual(mixed.feature_qualification.execution,branch==='full'?original.execution:feature.execution);
    assert.deepEqual(mixed.feature_qualification.hosted,hosted);
    assert.equal(canReuseHostedQualification(mixed,expected.workflow,()=>({object:{sha:hosted.inputs.main_sha}})),true);
    assert.equal(mixed.feature_qualification.branch_recovery.origin,'100/1');
    assert.equal(mixed.feature_qualification.hosted.run_id,branch==='hosted'?'100':'101');
    jobs[1].conclusion='failure';
    assert.throws(()=>loadFeatureExecution(f.repository,'101',f.expected,{api,download}),/independently sealed/);
    jobs[1].conclusion='success';
    f.run.run_attempt=2;
    assert.throws(()=>loadFeatureExecution(f.repository,'101',f.expected,{api,download}),/superseded/);
}

{
    const f=featureFixture(true);
    const {record}=loadFeatureExecution(f.repository,'100',f.expected,f);
    assert.deepEqual(record.feature_qualification.hosted,f.record.feature_qualification.hosted);
    const policyFile={path:'.github/workflows/develop-integration.yml',mode:'100644',type:'blob',sha:'1'.repeat(40)};
    const baseTree='e'.repeat(40);
    /** Read inert protected/candidate policy trees for a reuse decision.
     * @param {string} path Provider path under test.
     * @returns {Record<string,unknown>} The complete commit or tree response.
     */
    const policy=path=>path.endsWith('/commits/'+f.expected.base)
        ? {sha:f.expected.base,commit:{tree:{sha:baseTree}}}
        : {sha:path.includes(baseTree)?baseTree:f.expected.tree,truncated:false,tree:[policyFile]};
    assert.equal(canReuseHostedQualification(record,f.expected.candidate,policy),true);
    assert.equal(canReuseHostedQualification(record,'f'.repeat(40),policy),false);
    assert.equal(canReuseHostedQualification(record,f.expected.candidate,path=>path.includes(f.expected.tree)
        ? {sha:f.expected.tree,truncated:false,tree:[{...policyFile,sha:'2'.repeat(40)}]} : policy(path)),false);
    const modern=featureFixture(true,true);
    const scoped=loadFeatureExecution(modern.repository,'100',modern.expected,modern).record;
    assert.deepEqual(scoped.feature_qualification.hosted,modern.record.feature_qualification.hosted);
    assert.throws(()=>loadFeatureExecution(modern.repository,'100',modern.expected,{...modern,
        download:(repository,id)=>id===500?Buffer.alloc(modern.hostedArtifact.size_in_bytes):modern.download(repository,id),
    }),/diagnostic archive bytes/);
    const main='7'.repeat(40);
    /** Read current hosted comparison scope and reject historical tree comparisons.
     * @param {string} path Exact provider ref path.
     * @returns {{object:{sha:string}}} Current main ref.
     */
    const currentScope=path=>{
        assert.ok(path.endsWith('/git/ref/heads/main'));
        return {object:{sha:main}};
    };
    assert.equal(canReuseHostedQualification(scoped,f.expected.candidate,currentScope),true);
    const prepared=structuredClone(scoped);
    const initialWorkflow='f'.repeat(40);
    prepared.feature_qualification.hosted.workflow_sha=initialWorkflow;
    const originalTree='6'.repeat(40);
    const manifest={path:'app/core-manifest.json',mode:'100644',type:'blob',sha:'3'.repeat(40)};
    const scopeFile={path:'.github/ci-python-version',mode:'100644',type:'blob',sha:'4'.repeat(40)};
    const originalEntries=[policyFile,manifest,scopeFile];
    const preparedEntries=[policyFile,{...manifest,sha:'5'.repeat(40)},scopeFile];
    const scopedProvider=(entries,truncated=false)=>path=>{
        if (path.endsWith('/git/ref/heads/main')) return {object:{sha:main}};
        if (path.endsWith('/commits/'+initialWorkflow)) return {sha:initialWorkflow,commit:{tree:{sha:originalTree}}};
        if (path.endsWith('/commits/'+f.expected.candidate)) {
            return {sha:f.expected.candidate,commit:{tree:{sha:f.expected.tree}}};
        }
        if (path.includes('/git/trees/'+originalTree)) return {sha:originalTree,truncated:false,tree:originalEntries};
        assert.ok(path.includes('/git/trees/'+f.expected.tree));
        return {sha:f.expected.tree,truncated,tree:entries};
    };
    assert.equal(canReuseHostedQualification(prepared,f.expected.candidate,scopedProvider(preparedEntries)),true,
        'manifest-only preparation preserves the exact scoped hosted results');
    assert.equal(canReuseHostedQualification(prepared,initialWorkflow,currentScope),true,
        'the same dispatcher may qualify a distinct prepared checkout');
    for (const entries of [
        [{...policyFile,sha:'8'.repeat(40)},...preparedEntries.slice(1)],
        [...preparedEntries.slice(0,2),{...scopeFile,sha:'9'.repeat(40)}],
        [...preparedEntries.slice(0,1),{...preparedEntries[1],mode:'100755'},scopeFile],
        [policyFile,scopeFile],
    ]) {
        assert.equal(canReuseHostedQualification(prepared,f.expected.candidate,scopedProvider(entries)),false);
    }
    assert.throws(()=>canReuseHostedQualification(prepared,f.expected.candidate,
        scopedProvider(preparedEntries,true)),/unavailable or truncated/);
    const historical=structuredClone(prepared);
    delete historical.feature_qualification.hosted.inputs;
    assert.equal(canReuseHostedQualification(historical,f.expected.candidate,scopedProvider(preparedEntries)),false);
    assert.equal(canReuseHostedQualification(scoped,f.expected.candidate,()=>({object:{sha:baseTree}})),false);
    assert.equal(canReuseHostedQualification(scoped,f.expected.candidate,currentScope,'feature/other'),false);
    for (const key of ['candidate_sha','base_sha','tree_sha','schema_version']) {
        const changed=structuredClone(scoped);
        changed.feature_qualification.hosted.inputs[key]=baseTree;
        assert.equal(canReuseHostedQualification(changed,f.expected.candidate,currentScope),false);
    }
    for (const change of [{candidate:'f'.repeat(40)},{tree:'f'.repeat(40)},{base:'f'.repeat(40)}]) {
        assert.throws(()=>loadFeatureExecution(f.repository,'100',{...f.expected,...change},f),/BLOCKED/);
    }
    const hosted=f.jobs.find(job=>job.name==='Inherited BASIC authority');
    hosted.steps[0].conclusion='skipped';
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/hosted qualification stages/);
    hosted.steps[0].conclusion='success';
    const digest=f.hostedArtifact.digest;
    f.hostedArtifact.digest='sha256:'+'6'.repeat(64);
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/hosted qualification differs/);
    f.hostedArtifact.digest=digest;
    f.hostedArtifact.expired=true;
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/expired/);
    f.hostedArtifact.expired=false;
    f.run.triggering_actor.login='other';
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/maintainer/);
    f.run.triggering_actor.login='owner';
    f.run.conclusion='cancelled';
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/cancelled/);
    f.run.conclusion='failure';
    f.jobs.find(job=>job.name==='Publish develop integration').conclusion='skipped';
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/before any failure/);
}

{
    const f=featureFixture(true);
    const hosted=f.jobs.find(job=>job.name==='Inherited BASIC authority');
    hosted.name=HOSTED_QUALIFICATION_JOB;
    const shared={...hosted,id:1202,name:'Inherited BASIC authority',steps:[
        {name:'Verify candidate and shared qualification contracts',status:'completed',conclusion:'success'},
    ]};
    f.jobs.push(shared);
    assert.deepEqual(loadFeatureExecution(f.repository,'100',f.expected,f).record.feature_qualification.hosted,
        f.record.feature_qualification.hosted);
    hosted.run_attempt=2;
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/BLOCKED/);
    hosted.run_attempt=1;
    hosted.run_id=101;
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/BLOCKED/);
    hosted.run_id=100;
    f.jobs.splice(f.jobs.indexOf(hosted),1);
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,f),/hosted qualification stages/);
}

{
    const f=featureFixture();
    const accepted=loadFeatureExecution(f.repository,'100',f.expected,f);
    assert.equal(accepted.record.candidate_sha,f.expected.candidate);
    assert.equal(accepted.record.feature_qualification.execution.workflow_sha,'d'.repeat(40));
    assert.equal(accepted.record.feature_qualification.runtime_proof.artifact_id,400,
        'The sealed execution includes the exact original FULL paired-route proof.');
    assert.equal(f.run.conclusion,'failure','a failed publication does not erase sealed successful FULL');
    for (const change of [{candidate:'f'.repeat(40)},{tree:'f'.repeat(40)},{base:'f'.repeat(40)}]) {
        assert.throws(()=>loadFeatureExecution(f.repository,'100',{...f.expected,...change},f),/BLOCKED/);
    }
    for (const conclusion of ['failure','cancelled','skipped']) {
        const g=featureFixture();g.jobs[0].conclusion=conclusion;
        assert.throws(()=>loadFeatureExecution(g.repository,'100',g.expected,g),/BLOCKED/,'a bad mandatory owner cannot be inherited');
    }
    const failedEngine=featureFixture();
    const mysqlOwner=failedEngine.jobs.find(job=>job.name.includes('mysql:8.4'));
    assert.ok(mysqlOwner,'the sealed fixture includes the distinct MySQL workflow owner');
    mysqlOwner.conclusion='failure';
    assert.throws(()=>loadFeatureExecution(failedEngine.repository,'100',failedEngine.expected,failedEngine),/BLOCKED/,
        'A failed MySQL owner blocks reuse after successful hosted checkout admission');
    for (const change of [
        value=>{value.run.triggering_actor={login:'attacker'};},
        value=>{value.run.event='push';},value=>{value.run.run_attempt=2;},
        value=>{value.run.conclusion='cancelled';},
        value=>{value.jobs.at(-1).conclusion='failure';},
        value=>{value.jobs.push({...value.jobs[0],id:9999});},
    ]) {
        const g=featureFixture();change(g);
        assert.throws(()=>loadFeatureExecution(g.repository,'100',g.expected,g),/BLOCKED/);
    }
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,{...f,
        api:path=>path.endsWith('/actions/runs/100/artifacts?per_page=100&page=1')
            ?{total_count:1,artifacts:[{id:200,name:'develop-integration-execution',digest:'sha256:'+'1'.repeat(64)}]}
            :f.api(path)}),/BLOCKED/,'a missing paired runtime proof cannot be recovered from otherwise successful FULL jobs');
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,{...f,
        api:path=>path.endsWith('/actions/artifacts/400')?{...f.api(path),expired:true}:f.api(path)}),/BLOCKED/,
        'an expired full-owner proof artifact cannot authorize publish-only recovery');
    const changedProofRecord=structuredClone(f.record);
    changedProofRecord.feature_qualification.runtime_proof.artifact_id=401;
    const alteredArchive=coverageFixtureZip([['develop-execution.json',Buffer.from(JSON.stringify(changedProofRecord))]]);
    const alteredDigest='sha256:'+createHash('sha256').update(alteredArchive).digest('hex');
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,{...f,
        api:path=>path.endsWith('/actions/artifacts/200')?{...f.api(path),digest:alteredDigest,size_in_bytes:alteredArchive.length}:f.api(path),
        download:(_repository,id)=>id===200?alteredArchive:id===400?f.download(_repository,id):f.download(_repository,id)}),/BLOCKED/,
        'a sealed execution cannot name a different original runtime proof artifact');
    const ownerRows=f.record.native_owners;
    assert.equal(verifyFeatureOwners(f.repository,f.record.feature_qualification.execution,ownerRows,f.api).length,19,
        'The v5 execution retains 18 native matrix owners and the seal control job.');
    for (const name of ['Portable Node and WinApp','Required Chromium fixtures','Shared source contracts']) {
        const ownerName='Develop integration / '+name;
        const missing=ownerRows.filter(row=>row.name!==ownerName);
        assert.throws(()=>verifyFeatureOwners(f.repository,f.record.feature_qualification.execution,missing,f.api),/BLOCKED/);
        for (const outcome of ['failure','cancelled','skipped']) {
            const invalid=path=>path.includes('/attempts/1/jobs?')
                ? {...f.api(path),jobs:f.jobs.map(job=>job.name===ownerName?{...job,conclusion:outcome}:job)}
                : f.api(path);
            assert.throws(()=>verifyFeatureOwners(f.repository,f.record.feature_qualification.execution,ownerRows,invalid),
                /BLOCKED unsuccessful feature FULL owner/);
        }
    }
    for (const outcome of ['failure','timed_out','cancelled','skipped',null]) {
        const advisory=featureFixture();
        advisory.jobs.push({id:1200,name:'Develop integration / Advisory macOS production package',
            workflow_name:'Integrate into develop',run_id:100,run_attempt:1,
            status:outcome===null?'queued':'completed',conclusion:outcome});
        assert.doesNotThrow(()=>verifyFeatureOwners(advisory.repository,
            advisory.record.feature_qualification.execution,advisory.record.native_owners,advisory.api),
        'Advisory macOS never determines required qualification.');
        for (const platform of ['ubuntu-24.04','windows-2025']) {
            const missing=advisory.record.native_owners.filter(row=>
                row.name!==`Develop integration / Positive production package (${platform})`);
            assert.throws(()=>verifyFeatureOwners(advisory.repository,
                advisory.record.feature_qualification.execution,missing,advisory.api),/BLOCKED/,
            'Advisory macOS cannot replace either mandatory package platform.');
        }
    }
    assert.throws(()=>loadFeatureExecution(f.repository,'100',f.expected,{...f,download:()=>Buffer.from('corrupt archive')}),/BLOCKED/);
}

{
    const f=featureFixture();
    const original=f.record.feature_qualification.execution.workflow_sha;
    const subsequent='9'.repeat(40),originalTree='8'.repeat(40),currentTree='7'.repeat(40);
    const workflowEntry={path:'.github/workflows/develop-integration.yml',mode:'100644',type:'blob',sha:'6'.repeat(40)};
    for (const workflowChanged of [false,true]) {
        const api=path=>{
            if (path.endsWith('/commits/'+original)) return {sha:original,commit:{tree:{sha:originalTree}}};
            if (path.endsWith('/commits/'+subsequent)) return {sha:subsequent,commit:{tree:{sha:currentTree}}};
            if (path.endsWith('/git/trees/'+originalTree+'?recursive=1')) {
                return {sha:originalTree,truncated:false,tree:[workflowEntry]};
            }
            assert.ok(path.endsWith('/git/trees/'+currentTree+'?recursive=1'));
            const nextWorkflow=workflowChanged?{...workflowEntry,sha:'5'.repeat(40)}:workflowEntry;
            return {sha:currentTree,truncated:false,tree:[nextWorkflow,
                {path:'app/core-manifest.json',mode:'100644',type:'blob',sha:'4'.repeat(40)}]};
        };
        if (workflowChanged) {
            assert.throws(()=>requireMatchingQualificationAuthority(f.record,subsequent,api),/BLOCKED prior FULL/);
        } else {
            assert.doesNotThrow(()=>requireMatchingQualificationAuthority(f.record,subsequent,api));
        }
    }
}

{
    const f=featureFixture();
    const legacy={...f.record.feature_qualification.basic};
    delete legacy.runtime_plan_admission;
    delete legacy.artifact_id;delete legacy.artifact_sha256;
    const legacyArchive=coverageFixtureZip([
        ['trusted-basic.json',Buffer.from(JSON.stringify(legacy))],
        ['trusted-basic.json.report.json',Buffer.from(JSON.stringify({profile:'basic',status:'PASS',
            source:{head_sha:f.expected.candidate,comparison_base:f.expected.base,worktree_dirty:false},
            tasks:['php-lint','js-lint','source-documentation-changed'].map(id=>({id,status:'PASS'}))}))],
    ]);
    const digest='sha256:'+createHash('sha256').update(legacyArchive).digest('hex');
    const api=path=>path.endsWith('/actions/artifacts/301')
        ?{id:301,name:'develop-integration-inherited-basic',digest,size_in_bytes:legacyArchive.length,expired:false,workflow_run:{id:100}}
        :path.includes('/git/trees/')?{sha:'e'.repeat(40),truncated:false,tree:[]}:f.api(path);
    verifyFeatureBasic({...legacy,artifact_id:301,artifact_sha256:digest},
        {authority:'d'.repeat(40),source:f.expected.candidate,tree:f.expected.tree,base:f.expected.base,run:'100'},
        f.repository,{api,download:()=>legacyArchive});
}

{
    const candidate='a'.repeat(40),tree='b'.repeat(40),main='c'.repeat(40),stable='d'.repeat(40),old='e'.repeat(40);
    const call=path=>{
        assert.ok(!/artifacts|check-runs|actions\/runs|pulls/.test(path),'release never reopens historical CI qualification');
        if (path.endsWith('/git/ref/heads/develop')) return {object:{sha:candidate}};
        if (path.endsWith('/commits/'+candidate)) return {sha:candidate,commit:{tree:{sha:tree}}};
        if (path.endsWith('/commits/'+main)) return {sha:main,parents:[{sha:stable},{sha:candidate}]};
        if (path.endsWith('/git/ref/tags/v_1.0')) return {object:{type:'commit',sha:stable}};
        if (path.endsWith('/commits/'+stable)) return {sha:stable,commit:{tree:{sha:tree}},parents:[{sha:old},{sha:candidate}]};
        throw new Error('Unexpected release fixture: '+path);
    };
    assert.deepEqual(loadDevelopSource('owner/gallery',candidate,{api:call}),{candidate_sha:candidate,candidate_tree:tree,trust:'protected-develop'});
    assert.equal(releaseStableMain('1.1',main,'owner/gallery',{api:call,stableTags:[{tag:'v_1.0',sha:stable}]}),stable);
    assert.doesNotThrow(()=>verifyMaintenanceMainBridge({version:'1.1',initial_main_sha:main,previous_stable_sha:stable,
        previous_stable_tag:'v_1.0'},'owner/gallery',{api:call}));
    assert.throws(()=>loadDevelopSource('owner/gallery','f'.repeat(40),{api:()=>({})}),/BLOCKED/);
    const workflow=readFileSync(new URL('../.github/workflows/release-qualification.yml',import.meta.url),'utf8');
    assert.ok(!workflow.includes('scripts/audit.php'),'release assembles qualified develop without another audit');
    assert.ok(!workflow.includes('loadIntegrationQualification'),'release does not require expiring FULL archives');
    assert.ok(workflow.includes('loadDevelopSource'));
}
process.stdout.write('PASS owner-selected feature FULL, sealed publication recovery and protected-develop release source\n');

{
    const f=featureFixture(),env={GITHUB_REPOSITORY:f.repository,GITHUB_ACTOR:'owner',GITHUB_EVENT_NAME:'workflow_dispatch',
        GITHUB_REF_NAME:'feature/ci-install',GITHUB_SHA:'d'.repeat(40),GITHUB_RUN_ID:'100',GITHUB_RUN_ATTEMPT:'1',
        CANDIDATE_SHA:f.expected.candidate,SOURCE_BASE:f.expected.base};
    const rules=[{type:'deletion'},{type:'non_fast_forward'},
        {type:'required_status_checks',parameters:{do_not_enforce_on_create:false,strict_required_status_checks_policy:false,
            required_status_checks:[{context:'Release qualification',integration_id:15368}]}},
        {type:'pull_request',parameters:{required_approving_review_count:1,dismiss_stale_reviews_on_push:true,
            require_code_owner_review:false,require_last_push_approval:false,required_review_thread_resolution:true,allowed_merge_methods:['merge']}}];
    const name='Reviewed release promotion to main';
    const jobs=[...fullMatrixOwners(),'Authoritative release audit'].map((label,index)=>({id:5000+index,
        name:'Full CI for the published prepared SHA / '+label,run_id:100,run_attempt:1,status:'completed',conclusion:'success'}));
    const call=path=>{
        if (path.endsWith('/collaborators/owner/permission')) return {permission:'admin'};
        if (path.endsWith('/actions/runs/100')) return {...f.run,path:'.github/workflows/candidate-preparation.yml',
            head_branch:env.GITHUB_REF_NAME,status:'in_progress',conclusion:null};
        if (path.endsWith('/git/ref/heads/main')) return {object:{sha:env.SOURCE_BASE}};
        if (path.endsWith('/git/ref/heads/'+env.GITHUB_REF_NAME)) return {object:{sha:env.CANDIDATE_SHA}};
        if (path.includes('/compare/')) return {status:'ahead',behind_by:0,ahead_by:1,merge_base_commit:{sha:env.SOURCE_BASE},
            files:[{filename:'.github/scripts/ci-installation.mjs',status:'added'},{filename:'.github/AGENTS.md',status:'modified'}]};
        if (path.endsWith('/rulesets?per_page=100')) return [{id:1,name,enforcement:'active',target:'branch'}];
        if (path.endsWith('/rulesets/1')) return {id:1,name,enforcement:'active',target:'branch',source:f.repository,
            bypass_actors:[],current_user_can_bypass:'never',conditions:{ref_name:{include:['refs/heads/main'],exclude:[]}},rules};
        if (path.endsWith('/rules/branches/main')) return rules;
        if (path.endsWith('/actions/runs/100/attempts/1/jobs?per_page=100&page=1')) return {total_count:jobs.length,jobs};
        if (path.endsWith('/commits/'+env.CANDIDATE_SHA)) return {sha:env.CANDIDATE_SHA,parents:[{sha:env.SOURCE_BASE}],commit:{tree:{sha:f.expected.tree}}};
        throw new Error('Unexpected CI installation fixture: '+path);
    };
    assert.equal(qualifyCiInstallation(env,call).native_owners.length,19,
        'CI main installation retains 18 native FULL owners plus release audit');
    jobs.at(-1).conclusion='failure';
    assert.throws(()=>qualifyCiInstallation(env,call),/BLOCKED/,'a failed release audit prevents any PR qualification');
    jobs.at(-1).conclusion='success';
    assert.throws(()=>qualifyCiInstallation({...env,GITHUB_ACTOR:'attacker'},call),/BLOCKED/);
    assert.throws(()=>qualifyCiInstallation(env,path=>path.includes('/compare/')
        ?{...call(path),ahead_by:2}:call(path)),/BLOCKED/,'FULL installation cannot accept an unsquashed feature');
    assert.throws(()=>qualifyCiInstallation(env,path=>path.endsWith('/commits/'+env.CANDIDATE_SHA)
        ?{...call(path),parents:[{sha:env.SOURCE_BASE},{sha:'8'.repeat(40)}]}:call(path)),/BLOCKED/,'the final candidate has exactly one parent at the frozen main base');
    assert.throws(()=>qualifyCiInstallation(env,path=>path.includes('/compare/')
        ?{...call(path),files:[{filename:'app/controllers/unreviewed.php'}]}:call(path)),/BLOCKED/,'CI installation cannot smuggle product changes into main');
}
