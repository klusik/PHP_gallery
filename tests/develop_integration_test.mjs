/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/develop_integration_test.mjs
 * Module Type: Hosted Integration Publisher Contract Test
 * Purpose: Exercise protected develop integration validation against inert GitHub API and artifact fixtures.
 * Responsibilities:
 *   - Prove source S is one direct commit over P and candidate A is S or one generated-only child
 *   - Bind BASIC to the latest exact source qualification and FULL to all actual native owners on A
 *   - Reject stale, adverse, incomplete, duplicate and wrong-context evidence before any ref write
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFileSync,mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {runInNewContext} from 'node:vm';
import {buildBootstrapCandidate,requireBrokenAuthority,resolveIntegrationBootstrap,verifyBootstrapChain,validateBootstrapSource} from '../.github/scripts/integration-bootstrap.mjs';
import {integrateDevelop,recoverDevelop,cleanupIntegratedBranch,publishPreparedCandidate,selectDevelopIntegration,validBranchName,validateDevelopIntegration,requireTrustedBasicEvidence,
    requireAuthorityUpdateSource,requireAuthorityUpdateSourcePaths,dispatchPreparedBasic,waitForPreparedBasic,
    requireWinappVersion,dispatchAdvisoryMacos} from '../.github/scripts/develop-integration.mjs';
import {runAdvisoryMacos476Fixture} from './support/advisory_macos_476_fixture.mjs';
import {runRetainedCapacity476Fixture} from './support/retained_capacity_476_fixture.mjs';
import {runIntegrationDiagnostics476Fixture} from './support/integration_diagnostics_476_fixture.mjs';
import {bindTrustedBasicRoot,bindTrustedBasicReport} from '../.github/scripts/trusted-basic.mjs';
import {verifyIntegrationEvidence} from '../.github/scripts/release-promotion.mjs';
import {ciOwnerWorkflowResponse} from './support/ci_owner_fixture.mjs';
import {fullMatrixLogicalOwners,fullMatrixOwners,requireCurrentWorkflowOwners} from '../.github/scripts/ci-owner-contract.mjs';
import {createCapacityLifecycle} from '../.github/scripts/log-capacity-lifecycle.mjs';

/** Complete recursive-tree leaf used by version admission fixtures.
 * @typedef {{path:string,mode:string,type:string,sha:string}} WinappTreeRow
 */
/** Build independently mutable main/candidate trees and complete real Git blobs.
 * @param {string} mainVersion Version retained by the published main baseline.
 * @param {string} candidateVersion Version proposed by an integration candidate.
 * @returns {{call:IntegrationApi,main:string,mainTree:string,candidateTree:string,before:WinappTreeRow[],after:WinappTreeRow[],blobs:Map<string,Buffer>}} Read-only fake provider with mutable tree/blob evidence; any unexpected API access fails.
 */
function winappVersionFixture(mainVersion='0.6.1',candidateVersion=mainVersion) {
    const main='1'.repeat(40),mainTree='2'.repeat(40),candidateTree='3'.repeat(40);
    const blobs=new Map();
    const version=text=>{
        const bytes=Buffer.from(text+'\n');
        const sha=createHash('sha1').update(`blob ${bytes.length}\0`).update(bytes).digest('hex');
        blobs.set(sha,bytes);
        return {path:'winapp/VERSION',mode:'100644',type:'blob',sha};
    };
    const runtime={path:'winapp/uploader/runtime.py',mode:'100644',type:'blob',sha:'4'.repeat(40)};
    const before=[version(mainVersion),{...runtime}],after=[version(candidateVersion),{...runtime}];
    const call=(path,method='GET')=>{
        assert.equal(method,'GET','version admission never writes remote state');
        if (path==='repos/owner/gallery/git/ref/heads/main') return {object:{sha:main}};
        if (path==='repos/owner/gallery/commits/'+main) return {sha:main,commit:{tree:{sha:mainTree}}};
        for (const [sha,tree] of [[mainTree,before],[candidateTree,after]]) {
            if (path==='repos/owner/gallery/git/trees/'+sha+'?recursive=1') return {sha,truncated:false,tree};
        }
        const sha=path.split('/git/blobs/')[1],bytes=blobs.get(sha);
        if (bytes) return {sha,encoding:'base64',size:bytes.length,content:bytes.toString('base64')};
        throw new Error('Unexpected WinApp version fixture API: '+path);
    };
    return {call,main,mainTree,candidateTree,before,after,blobs};
}

{
    const f=winappVersionFixture();
    assert.deepEqual(requireWinappVersion(f.call,'owner/gallery',f.candidateTree),{
        main_sha:f.main,main_version:'0.6.1',candidate_version:'0.6.1',inputs_changed:false,
    });
    for (const path of ['winapp/tests/test_runtime.py','winapp/README.md','winapp/AGENTS.md','index.php']) {
        f.after.push({path,mode:'100644',type:'blob',sha:'5'.repeat(40)});
    }
    assert.equal(requireWinappVersion(f.call,'owner/gallery',f.candidateTree).inputs_changed,false,
        'tests, instructions, readme and CMS edits do not require an installer version bump');
}

for (const change of ['modified','added','deleted','renamed','mode']) {
    const f=winappVersionFixture(),runtime=f.after[1];
    if (change==='modified') runtime.sha='5'.repeat(40);
    if (change==='added') f.after.push({...runtime,path:'winapp/new_runtime.py'});
    if (change==='deleted') f.after.pop();
    if (change==='renamed') runtime.path='winapp/uploader/renamed.py';
    if (change==='mode') runtime.mode='100755';
    assert.throws(()=>requireWinappVersion(f.call,'owner/gallery',f.candidateTree),
        /must be greater than published/,change+' installer input requires a bump');
}

for (const [published,candidate] of [['0.6.1','0.7.0'],['0.9.0','0.10.0'],['0.7.0','0.7.1']]) {
    const f=winappVersionFixture(published,candidate);
    f.after[1].sha='5'.repeat(40);
    assert.equal(requireWinappVersion(f.call,'owner/gallery',f.candidateTree).candidate_version,candidate);
    // Another integration within the same upcoming version still compares with
    // published main, not its preceding develop commit or the previous check.
    f.after[1].sha='6'.repeat(40);
    assert.equal(requireWinappVersion(f.call,'owner/gallery',f.candidateTree).candidate_version,candidate);
}

for (const candidate of ['0.6.1','0.5.9']) {
    const f=winappVersionFixture('0.6.1',candidate);
    f.after[1].sha='5'.repeat(40);
    assert.throws(()=>requireWinappVersion(f.call,'owner/gallery',f.candidateTree),/must be greater than published/);
}
{
    const f=winappVersionFixture('0.7.0','0.7.0');
    f.after[1].sha='5'.repeat(40);
    assert.throws(()=>requireWinappVersion(f.call,'owner/gallery',f.candidateTree),/must be greater than published/,
        'after publishing 0.7.0, its next runtime edit needs another version');
}
for (const invalid of ['0.7','v0.7.0','00.7.0','0.7.0-beta','0.7.0\n0.7.1']) {
    const f=winappVersionFixture('0.6.1',invalid);
    assert.throws(()=>requireWinappVersion(f.call,'owner/gallery',f.candidateTree),/canonical numeric/);
}
{
    const f=winappVersionFixture('0.6.1','0.7.0');
    for (const mutate of [
        response=>({...response,truncated:true}),
        response=>({...response,tree:response.tree.filter(entry=>entry.path!=='winapp/VERSION')}),
        response=>({...response,tree:response.tree.map(entry=>entry.path==='winapp/VERSION'
            ?{...entry,mode:'120000'}:entry)}),
    ]) {
        assert.throws(()=>requireWinappVersion(path=>path.endsWith('/git/trees/'+f.candidateTree+'?recursive=1')
            ?mutate(f.call(path)):f.call(path),'owner/gallery',f.candidateTree),/BLOCKED/);
    }
    for (const mutate of [
        response=>({...response,content:response.content.slice(0,-4)}),
        response=>({...response,sha:'f'.repeat(40)}),
        response=>({...response,size:response.size+1}),
        response=>({...response,content:Buffer.from('0.9.0\n').toString('base64')}),
    ]) {
        assert.throws(()=>requireWinappVersion(path=>path.includes('/git/blobs/')
            ?mutate(f.call(path)):f.call(path),'owner/gallery',f.candidateTree),/BLOCKED/);
    }
    let mainReads=0;
    assert.throws(()=>requireWinappVersion(path=>{
        // The second main read verifies the initially frozen comparison lease.
        if (path.endsWith('/git/ref/heads/main') && ++mainReads===2) return {object:{sha:'e'.repeat(40)}};
        return f.call(path);
    },'owner/gallery',f.candidateTree),/main moved/);
}

/** Create real isolated Git objects for the source/origin/overlay recovery ancestry contract.
 * @returns {{record:import('../.github/scripts/integration-bootstrap.mjs').BootstrapRecord,origin:{schema_version:number,version:string,release_branch:string,selected_develop_sha:string,initial_main_sha:string,previous_stable_tag:string,previous_stable_sha:string},git:function(string,string[],(string|null)=):string,cleanup:function():void}} Disposable tree builder and exact recovery identities; no network or user refs are used.
 */
function bootstrapFixture() {
    const directory=mkdtempSync(join(tmpdir(),'gallery-integration-bootstrap-'));
    const git=(executable,args,input=null)=>{
        assert.equal(executable,'git');
        assert.ok(!['push','fetch','checkout','update-ref'].includes(args[0]),'fixture never touches remote/protected refs');
        const result=spawnSync(executable,args,{cwd:directory,encoding:'utf8',input,
            env:{...process.env,GIT_AUTHOR_NAME:'Fixture',GIT_AUTHOR_EMAIL:'fixture@example.invalid',
                GIT_COMMITTER_NAME:'Fixture',GIT_COMMITTER_EMAIL:'fixture@example.invalid'}});
        assert.equal(result.status,0,result.stderr);
        return args.includes('-z') || args[0]==='diff'?result.stdout:result.stdout.trim();
    };
    git('git',['init','--quiet']);
    const leaf=content=>git('git',['hash-object','-w','--stdin'],content);
    const tree=rows=>git('git',['mktree'],rows.join('\n')+'\n');
    const sourceWorkflows=tree([
        '100644 blob '+leaf('# Fixture workflow\n      artifact_digest: sha256:${{ steps.upload.outputs.artifact-digest }}\n')+'\tdevelop-integration.yml',
        '100644 blob '+leaf('# Fixture workflow\n      delta_artifact_sha256: sha256:${{ steps.upload-delta.outputs.artifact-digest }}\n')+'\trelease-qualification.yml']);
    const empty=git('git',['mktree'],'');
    const develop=git('git',['commit-tree',empty,'-m','Actual develop']);
    const sourceTree=tree(['040000 tree '+tree(['040000 tree '+sourceWorkflows+'\tworkflows'])+'\t.github']);
    const source=git('git',['commit-tree',sourceTree,'-p',develop,'-m','Reviewed digest repair']);
    const main='7dcfadf153b1c941fd81edee43272f8accb475a1';
    return {record:{schema_version:1,repository:'klusik/PHP_gallery',version:'0.127.4',main_sha:main,develop_sha:develop,
        source_sha:source,source_tree:sourceTree,source_branch:'feature/recovery',retained_origin_sha:null,reason:'upload-artifact-digest-prefix'},
        origin:{schema_version:1,version:'0.127.4',release_branch:'release/v_0.127.4',selected_develop_sha:develop,
            initial_main_sha:main,previous_stable_tag:'v_0.127.2',previous_stable_sha:main},git,
        cleanup:()=>rmSync(directory,{recursive:true,force:true})};
}

{
    const f=bootstrapFixture();
    try {
        const built=buildBootstrapCandidate(f.record,f.origin,{previous_stable_tag:'v_0.127.2'},f.git);
        verifyBootstrapChain(f.record,built.candidate_sha,f.git);
        const retainedRecord={...f.record,retained_origin_sha:built.origin_sha};
        const reused=buildBootstrapCandidate(retainedRecord,f.origin,{previous_stable_tag:'v_0.127.2'},f.git);
        assert.equal(reused.origin_sha,built.origin_sha,'retained recovery reuses the exact original O object');
        assert.equal(f.git('git',['rev-parse',reused.candidate_sha+'^']),built.origin_sha);
        assert.throws(()=>resolveIntegrationBootstrap(f.record.repository,reused.candidate_sha,f.record.version,
            path=>path.endsWith('/git/ref/heads/main')?{object:{sha:f.record.main_sha}}:{sha:'749a48265f07a10de636ff07bfeacc6c1d9d1cb4'},
            (executable,args,input=null)=>args[0]==='fetch'?'':f.git(executable,args,input)),/known origin/);
        assert.equal(f.git('git',['rev-parse',built.origin_sha+'^']),f.record.develop_sha);
        assert.equal(f.git('git',['rev-parse',built.candidate_sha+'^']),built.origin_sha);
        assert.equal(f.git('git',['for-each-ref']), '','preparation builds objects without creating branch refs');
        assert.equal(f.git('git',['status','--porcelain']), '','preparation leaves checkout and index unchanged');
        const call=path=>path.endsWith('/git/ref/heads/main')?{object:{sha:f.record.main_sha}}
            :{sha:'749a48265f07a10de636ff07bfeacc6c1d9d1cb4'};
        const readOnly=(executable,args,input=null)=>args[0]==='fetch'?'':f.git(executable,args,input);
        assert.deepEqual(resolveIntegrationBootstrap(f.record.repository,built.candidate_sha,f.record.version,call,readOnly),f.record);
        assert.equal(resolveIntegrationBootstrap(f.record.repository,f.record.source_sha,f.record.version,call,readOnly),null,
            'ordinary release source without the marker cannot select recovery FULL');
        for (const changed of [{repository:'other/gallery'},{reason:'skip-full'},{source_tree:'0'.repeat(40)},
            {develop_sha:f.record.source_sha},{source_branch:'develop'}]) {
            assert.throws(()=>validateBootstrapSource({...f.record,...changed},f.git),/BLOCKED/);
        }
        assert.throws(()=>requireBrokenAuthority(f.record.repository,'0'.repeat(40),'749a48265f07a10de636ff07bfeacc6c1d9d1cb4'),/BLOCKED/);
        assert.throws(()=>requireBrokenAuthority(f.record.repository,f.record.main_sha,'0'.repeat(40)),/BLOCKED/);
        assert.throws(()=>resolveIntegrationBootstrap(f.record.repository,built.candidate_sha,'0.127.4',
            path=>path.endsWith('/git/ref/heads/main')?{object:{sha:'0'.repeat(40)}}:call(path),readOnly),/BLOCKED/);
        assert.throws(()=>buildBootstrapCandidate(f.record,{...f.origin,selected_develop_sha:f.record.source_sha},{},f.git),/BLOCKED/);
        const unrelated=f.git('git',['commit-tree',f.git('git',['rev-parse',built.candidate_sha+'^{tree}']),
            '-p',f.record.develop_sha,'-m','Fabricated origin chain']);
        assert.throws(()=>verifyBootstrapChain(f.record,unrelated,f.git),/BLOCKED/);
        const marker='.github/release-bootstrap-recovery/v_0.127.4.json';
        f.git('git',['read-tree',built.candidate_sha]);
        const alteredBlob=f.git('git',['hash-object','-w','--stdin'],JSON.stringify({...f.record,source_tree:'0'.repeat(40)}));
        f.git('git',['update-index','--cacheinfo','100644',alteredBlob,marker]);
        const altered=f.git('git',['commit-tree',f.git('git',['write-tree']),'-p',built.candidate_sha,'-m','Changed marker']);
        assert.throws(()=>verifyBootstrapChain(f.record,altered,f.git),/immutable/);
        const arbitraryTree=f.git('git',['mktree'],f.git('git',['ls-tree',f.record.source_tree])+'\n100644 blob '+alteredBlob+'\tindex.php\n');
        const arbitrary=f.git('git',['commit-tree',arbitraryTree,'-p',f.record.develop_sha,'-m','Unrelated product change']);
        assert.throws(()=>validateBootstrapSource({...f.record,source_sha:arbitrary,source_tree:arbitraryTree},f.git),/repair scope/);
    } finally {f.cleanup();}
}

{
    const original="<?php\nfunction project_root(): string\n{\n    return dirname(__DIR__);\n}\n// preserve other code\n";
    const bound=bindTrustedBasicRoot(original,"/tmp/candidate's source");
    assert.ok(bound.includes("return '/tmp/candidate\\'s source';"));
    assert.ok(bound.endsWith('// preserve other code\n'));
    assert.throws(()=>bindTrustedBasicRoot(original+original,'/tmp/source'),/BLOCKED/,'ambiguous inherited accessors fail closed');
    assert.throws(()=>bindTrustedBasicRoot(original.replace('dirname(__DIR__)','getcwd()'),'/tmp/source'),/BLOCKED/);
    assert.throws(()=>bindTrustedBasicRoot(original,'relative/source'),/BLOCKED/);
    const identity={authority:'d'.repeat(40),source:'a'.repeat(40),tree:'1'.repeat(40),base:'d'.repeat(40)};
    const report={profile:'basic',status:'PASS',source:{head_sha:identity.source,comparison_base:identity.base,worktree_dirty:false},
        tasks:['php-lint','js-lint','source-documentation-changed'].map(id=>({id,status:'PASS'}))};
    const bytes=Buffer.from(JSON.stringify(report));
    const proof=bindTrustedBasicReport(report,identity,bytes);
    const request={sourceSha:identity.source,expectedDevelopSha:identity.base};
    const context={headSha:identity.authority};
    assert.equal(requireTrustedBasicEvidence(proof,request,context,identity.tree),proof);
    for (const mutate of [
        value=>{value.source.worktree_dirty=true;},value=>{value.source.head_sha='b'.repeat(40);},
        value=>{value.tasks[0].status='SKIP';},value=>{value.tasks.push({...value.tasks[0]});},
    ]) {
        const bad=structuredClone(report);mutate(bad);
        assert.throws(()=>bindTrustedBasicReport(bad,identity,bytes),/BLOCKED/);
    }
    for (const mutate of [
        value=>{value.source_tree='2'.repeat(40);},value=>{value.authority_sha='e'.repeat(40);},
        value=>{value.report_sha256='unqualified';},value=>{value.successful=false;},
        value=>{value.suites=['php-lint-changed','js-lint-changed','source-documentation-changed'];},
        value=>{value.override=true;},
    ]) {
        const bad=structuredClone(proof);mutate(bad);
        assert.throws(()=>requireTrustedBasicEvidence(bad,request,context,identity.tree),/BLOCKED/);
    }
}

const repository='klusik/PHP_gallery';
const sourceSha='a'.repeat(40),candidateSha='b'.repeat(40),developSha='d'.repeat(40);
const workflowSha='f'.repeat(40),candidateTree='c'.repeat(40),sourceTree='1'.repeat(40),developTree='0'.repeat(40);
const branch='feature/185_#source,selected';
const context={repository,workflowPath:'.github/workflows/develop-integration.yml',
    workflowRef:repository+'/.github/workflows/develop-integration.yml@refs/heads/main',eventName:'workflow_dispatch',
    ref:'refs/heads/main',runId:901,runAttempt:2,headSha:workflowSha};
const request={branch,sourceSha,candidateSha,expectedDevelopSha:developSha,sourceBase:developSha,
    basicRunId:801,basicRunAttempt:3};
requireCurrentWorkflowOwners(repository,workflowSha,path=>ciOwnerWorkflowResponse(path,5));
requireCurrentWorkflowOwners(repository,workflowSha,path=>ciOwnerWorkflowResponse(path,3),3);
assert.throws(()=>requireCurrentWorkflowOwners(repository,workflowSha,path=>ciOwnerWorkflowResponse(path,3)),/BLOCKED/,
    'historical mandatory macOS does not silently become the current advisory contract');
assert.throws(()=>requireCurrentWorkflowOwners(repository,workflowSha,path=>ciOwnerWorkflowResponse(path,2)),/BLOCKED/,
    'protected-develop authority cannot accept the prior unsharded matrix');
assert.throws(()=>requireCurrentWorkflowOwners(repository,workflowSha,path=>ciOwnerWorkflowResponse(path,1)),/BLOCKED/,
    'protected-develop authority cannot accept historical PHP 8.3 provisioning');
const ownerNames=fullMatrixOwners();
assert.deepEqual(ownerNames,[
    'Read-only generated-state and source preflight',
    'Positive production package (ubuntu-24.04)','Positive production package (windows-2025)',
    'Shared source contracts','Portable Node and WinApp',
    ...['mysql:8.4','mariadb:10.11','mariadb:11.4'].map(database=>
        `PHP 8.5 workflows (${database}, Unicode, shared fixture)`),
    ...[1,2,3,4].map(shard=>`PHP 8.1 source (unicode, shard ${shard}/4)`),
    ...[1,2,3,4].map(shard=>`PHP 8.5 source (ascii, shard ${shard}/4)`),
    'Required Chromium fixtures','Complete required CI matrix',
],'fresh integration evidence must preserve every exact current native owner label');
assert.equal(fullMatrixOwners().length,18,
    'Contract 5 records the real number of native FULL owner results.');
assert.equal(fullMatrixLogicalOwners().length,27,
    'Contract 5 separately retains every logical result row.');

runAdvisoryMacos476Fixture(dispatchAdvisoryMacos,
    {repository,branch:'feature/advisory',candidateSha,expectedDevelopSha:developSha,context});
runRetainedCapacity476Fixture();
runIntegrationDiagnostics476Fixture();

{
    const source='ebde37ae7bd5c80ad1cb8733b7fb8fd2acb6cac1',tree='4f01e2e5bf24bd5b34137a515075b4105889f87c';
    const runId=38790736942,attempt=2,expectedBranch='feature/ci_parallelization';
    const sealed=new Map([
        ['.github/workflows/candidate-preparation.yml','fd4d95e7ad7d8a4494c29016b17b7c6b65ae82de'],
        ['scripts/audit.php','b09c00f41800de806f91a86477999921966e4419'],
        ['scripts/audit_lib.php','10fa4f72de1a624125221f8c4a05db6e8908b8c5'],
        ['scripts/audit_source_evidence.php','3881cc132866ccecc83cca1059f32b0070cd54f4'],
        ['scripts/audit_registry.php','4fb229c0be42dfd5d086c948a47f1b7e25dca398'],
        ['scripts/audit_php_registry.php','783544714d6f918b35e2c09c3a7016bd7a26b82d'],
    ]);
    const generated=new Map([
        ['app/core-manifest.json','42a26c98cb69a39406fb34e7183343c0d65b8d09'],
    ]);
    const jobs=fullMatrixOwners(3).map((name,index)=>({id:4000+index,
        name:'Full CI for the published prepared SHA / '+name,run_id:runId,run_attempt:attempt,
        status:'completed',conclusion:'success'}));
    const checks=['Candidate qualification','Complete required CI matrix'].map((name,index)=>({id:4100+index,name,
        head_sha:source,external_id:`candidate:${runId}:${attempt}:${source}`,app:{id:15368},status:'completed',conclusion:'success'}));
    const provider=(path,branch=expectedBranch)=>{
        if (path.endsWith('/commits/'+source)) return {sha:source,commit:{tree:{sha:tree}}};
        if (path.endsWith('/actions/runs/'+runId+'/attempts/'+attempt)) return {id:runId,run_attempt:attempt,
            head_sha:source,head_branch:branch,path:'.github/workflows/candidate-preparation.yml',event:'workflow_dispatch',
            status:'completed',conclusion:'success',actor:{login:'klusik'}};
        if (path.endsWith('/git/trees/'+tree+'?recursive=1')) return {sha:tree,truncated:false,tree:[...sealed,...generated].map(([path,sha])=>
            ({path,mode:'100644',type:'blob',sha}))};
        if (path.endsWith('/attempts/'+attempt+'/jobs?per_page=100&page=1')) return {total_count:jobs.length,jobs};
        if (path.endsWith('/commits/'+source+'/check-runs?filter=all&per_page=100&page=1')) {
            return {total_count:checks.length,check_runs:checks};
        }
        assert.fail('Unexpected finite evaluator qualification fixture GET '+path);
    };
    assert.doesNotThrow(()=>requireAuthorityUpdateSource(repository,provider),
        'the exact maintenance FULL must prove all 28 v3 owner jobs and sealed source blobs');
    assert.throws(()=>requireAuthorityUpdateSource(repository,path=>provider(path,'feature/other')),/missing or inconsistent/,
        'a maintenance run from any other source branch cannot own the evaluator map');
    const alteredManifestProvider=path=>{
        const response=provider(path);
        if (path.endsWith('/git/trees/'+tree+'?recursive=1')) {
            return {...response,tree:response.tree.map(entry=>entry.path==='app/core-manifest.json'
                ? {...entry,sha:'c'.repeat(40)} : entry)};
        }
        return response;
    };
    assert.throws(()=>requireAuthorityUpdateSource(repository,alteredManifestProvider),/generated companion differs/,
        'the maintenance tree must authenticate the exact generated manifest blob');
    const missingManifestProvider=path=>{
        const response=provider(path);
        if (path.endsWith('/git/trees/'+tree+'?recursive=1')) {
            return {...response,tree:response.tree.filter(entry=>entry.path!=='app/core-manifest.json')};
        }
        return response;
    };
    assert.throws(()=>requireAuthorityUpdateSource(repository,missingManifestProvider),/generated companion differs/,
        'the maintenance source must contain the generated companion path');

    const prior=new Map([...sealed,...generated].map(([path])=>[path,'100644:blob:'+'a'.repeat(40)]));
    const qualified=new Map([...sealed,...generated].map(([path,sha])=>[path,'100644:blob:'+sha]));
    assert.doesNotThrow(()=>requireAuthorityUpdateSourcePaths(qualified,prior),
        'stage 2 may replace only sealed evaluator files and the exact qualified generated manifest');
    const unowned=new Map(qualified);unowned.set('app/unreviewed.php','100644:blob:'+'b'.repeat(40));
    assert.throws(()=>requireAuthorityUpdateSourcePaths(unowned,prior),/outside its exact sealed evaluator and manifest blobs/,
        'an unrelated stage-2 path is rejected before the publisher can write checks or refs');
    const unknownJson=new Map(qualified);unknownJson.set('app/other-generated.json','100644:blob:'+'b'.repeat(40));
    assert.throws(()=>requireAuthorityUpdateSourcePaths(unknownJson,prior),/outside its exact sealed evaluator and manifest blobs/,
        'an arbitrary generated JSON input is not admitted with the manifest companion');
    const changedSeal=new Map(qualified);changedSeal.set('scripts/audit.php','100644:blob:'+'b'.repeat(40));
    assert.throws(()=>requireAuthorityUpdateSourcePaths(changedSeal,prior),/outside its exact sealed evaluator and manifest blobs/,
        'an approved path must still match its independently qualified blob');
    const deletedSeal=new Map(qualified);deletedSeal.delete('scripts/audit_registry.php');
    assert.throws(()=>requireAuthorityUpdateSourcePaths(deletedSeal,prior),/outside its exact sealed evaluator and manifest blobs/,
        'deleting an approved evaluator input is not a permitted transition');
    const changedManifest=new Map(qualified);changedManifest.set('app/core-manifest.json','100644:blob:'+'c'.repeat(40));
    assert.throws(()=>requireAuthorityUpdateSourcePaths(changedManifest,prior),/outside its exact sealed evaluator and manifest blobs/,
        'the generated manifest must match the exact independently qualified blob');
    const deletedManifest=new Map(qualified);deletedManifest.delete('app/core-manifest.json');
    assert.throws(()=>requireAuthorityUpdateSourcePaths(deletedManifest,prior),/outside its exact sealed evaluator and manifest blobs/,
        'the stage-2 candidate cannot omit its qualified generated manifest companion');
    const alternateManifest=new Map(qualified);alternateManifest.set('app/production-files.json','100644:blob:'+'d'.repeat(40));
    assert.throws(()=>requireAuthorityUpdateSourcePaths(alternateManifest,prior),/outside its exact sealed evaluator and manifest blobs/,
        'another manifest-like JSON path is never an approved generated companion');
    const missingManifest=new Map([...qualified].filter(([path])=>path!=='app/core-manifest.json'));
    assert.throws(()=>requireAuthorityUpdateSourcePaths(missingManifest,prior),/outside its exact sealed evaluator and manifest blobs/,
        'the authenticated maintenance source must include the exact core manifest');
}

const basicAuthorityPaths=['.github/workflows/candidate-preparation.yml','scripts/audit.php','scripts/cli_guard.php',
    'scripts/audit_lib.php','scripts/audit_process.php','scripts/audit_performance.php','scripts/audit_source_evidence.php',
    'scripts/audit_route_performance.php','scripts/audit_winapp.php','scripts/runtime_plan_metrics.php','scripts/audit_registry.php','scripts/audit_php_registry.php',
    'scripts/audit_performance_registry.php','scripts/audit_route_probe_registry.php','scripts/source_contract_debt_baseline.json',
    'scripts/check_source_documentation.php','scripts/source_contracts/debt_ratchet.php','scripts/source_contracts/inventory.php',
    'scripts/source_contracts/php.php','scripts/source_contracts/javascript.php','scripts/source_contracts/python.php',
    'scripts/source_contracts/scripts.php','scripts/source_contracts/changes.php','scripts/source_contracts/python_scan.py'];

/** Produce complete recursive-tree rows including directory objects and BASIC executable inputs.
 * @param {string} treeKind Exact fixture identity for directory and generated leaf hashes.
 * @returns {Array<{path:string,mode:string,type:string,sha:string}>} Valid recursive Git tree entries.
 */
function treeRows(treeKind) {
    const variant=treeKind==='candidate'? '9':'8';
    const rows=[
        {path:'.github',mode:'040000',type:'tree',sha:variant.repeat(40)},
        {path:'.github/workflows',mode:'040000',type:'tree',sha:variant.repeat(40)},
        {path:'app',mode:'040000',type:'tree',sha:variant.repeat(40)},
        {path:'app/runtime',mode:'040000',type:'tree',sha:variant.repeat(40)},
        {path:'scripts',mode:'040000',type:'tree',sha:variant.repeat(40)},
        {path:'scripts/source_contracts',mode:'040000',type:'tree',sha:variant.repeat(40)},
    ];
    for (const [index,path] of basicAuthorityPaths.entries())
        rows.push({path,mode:'100644',type:'blob',sha:(index+10).toString(16).repeat(40).slice(0,40)});
    const generated=['app/runtime/modules.php','app/production-files.json','app/core-manifest.json'];
    for (const [index,path] of generated.entries()) {
        const digit=treeKind==='candidate' ? String(index+4) : String(index+1);
        rows.push({path,mode:'100644',type:'blob',sha:digit.repeat(40)});
    }
    return rows;
}

/** Calculate the ZIP checksum used by the inert stored-entry archive.
 * @param {Buffer} bytes Complete uncompressed file bytes.
 * @returns {number} Unsigned ZIP CRC-32.
 */
function crc32(bytes) {
    let crc=0xffffffff;
    for (const byte of bytes) {crc^=byte;for (let bit=0;bit<8;bit++) crc=(crc>>>1)^((crc&1)?0xedb88320:0);}
    return (crc^0xffffffff)>>>0;
}

/** Assemble a minimal complete stored ZIP for the three generated data files.
 * @param {Map<string,Buffer>} files Exact flat archive entry bytes.
 * @returns {Buffer} Complete ZIP with central directory and end record.
 */
function storedZip(files) {
    const locals=[],centrals=[];let offset=0;
    for (const [name,bytes] of files) {
        const nameBytes=Buffer.from(name),crc=crc32(bytes),local=Buffer.alloc(30+nameBytes.length);
        local.writeUInt32LE(0x04034b50,0);local.writeUInt16LE(20,4);local.writeUInt32LE(crc,14);
        local.writeUInt32LE(bytes.length,18);local.writeUInt32LE(bytes.length,22);local.writeUInt16LE(nameBytes.length,26);nameBytes.copy(local,30);
        locals.push(local,bytes);
        const central=Buffer.alloc(46+nameBytes.length);central.writeUInt32LE(0x02014b50,0);central.writeUInt16LE(20,4);
        central.writeUInt16LE(20,6);central.writeUInt32LE(crc,16);central.writeUInt32LE(bytes.length,20);
        central.writeUInt32LE(bytes.length,24);central.writeUInt16LE(nameBytes.length,28);central.writeUInt32LE(offset,42);nameBytes.copy(central,46);
        centrals.push(central);offset+=local.length+bytes.length;
    }
    const directory=Buffer.concat(centrals),end=Buffer.alloc(22);end.writeUInt32LE(0x06054b50,0);
    end.writeUInt16LE(files.size,8);end.writeUInt16LE(files.size,10);end.writeUInt32LE(directory.length,12);
    end.writeUInt32LE(offset,16);return Buffer.concat([...locals,directory,end]);
}

/** GitHub transport independently narrowed by integration validators.
 * @typedef {import('../.github/scripts/develop-integration.mjs').GithubApi} IntegrationApi
 */
/** Captured normal integration fast-forward request.
 * @typedef {{path:string,method:string,payload:{sha:string,force:boolean}}} FixtureRefWrite
 */
/** Captured exact-candidate Actions check metadata.
 * @typedef {{id:number,name:string,head_sha:string,external_id:string,app:{id:number},status:string,conclusion:string,check_suite:{id:number},details_url:string|null}} FixtureCheck
 */
/** Inert provider surface with mutable heads and independently captured metadata/ref writes.
 * @typedef {{call:IntegrationApi,state:{source:string,develop:string,updates:FixtureRefWrite[],checks:FixtureCheck[],statuses:Array<{id:number,state:string,context:string,target_url:string,creator:{login:string}}>}}} IntegrationFixture
 */
/** Build an inert successful evidence surface with mutable remote refs and captured writes.
 * @param {string} sourceHead Initial remote feature head; defaults to the prepared candidate A.
 * @returns {IntegrationFixture} API fixture, mutable refs and captured check/ref writes.
 */
function fixture(sourceHead=candidateSha) {
    const state={source:sourceHead,develop:developSha,updates:[],checks:[],statuses:[]};
    const basic={id:1001,name:'Basic source qualification',app:{id:15368},head_sha:sourceSha,
        check_suite:{id:7001},details_url:'https://github.com/'+repository+'/actions/runs/801',
        external_id:'basic:801:3:'+sourceSha,status:'completed',conclusion:'success'};
    const jobs=ownerNames.map((name,index)=>({id:2000+index,name:'Develop integration / '+name,run_id:901,
        run_attempt:2,workflow_name:'Integrate into develop',status:'completed',conclusion:'success'}));
    const workflowStepId=2000+ownerNames.length;
    for (const [index,name] of ['Select squashed source','Prepare integration artifacts','Publish prepared integration candidate'].entries())
        jobs.push({id:workflowStepId+index,name,run_id:901,run_attempt:2,workflow_name:'Integrate into develop',status:'completed',conclusion:'success'});
    jobs.push({id:workflowStepId+3,name:'Publish develop integration',run_id:901,
        run_attempt:2,workflow_name:'Integrate into develop',status:'in_progress',conclusion:null});
    const call=(path,method='GET',payload=null)=>{
        if (path==='repos/'+repository+'/git/ref/heads/'+encodeURIComponent(branch).replace(/%2F/gi,'/'))
            return {ref:'refs/heads/'+branch,object:{type:'commit',sha:state.source}};
        if (path==='repos/'+repository+'/git/ref/heads/develop')
            return {ref:'refs/heads/develop',object:{type:'commit',sha:state.develop}};
        if (path==='repos/'+repository+'/actions/runs/801') return {id:801,path:'.github/workflows/candidate-preparation.yml',
            head_branch:branch,head_sha:sourceSha,event:'push',status:'completed',conclusion:'success',run_attempt:3,check_suite_id:7002};
        if (path==='repos/'+repository+'/actions/workflows/candidate-preparation.yml/runs?branch='
            +encodeURIComponent(branch)+'&head_sha='+sourceSha+'&per_page=100&page=1') return {total_count:1,workflow_runs:[
                {id:801,head_branch:branch,head_sha:sourceSha,event:'push',status:'completed',conclusion:'success',run_attempt:3,
                    run_number:1,created_at:'2026-10-12T00:00:00Z'}]};
        if (path==='repos/'+repository+'/check-suites/7001') return {id:7001,head_branch:branch,head_sha:sourceSha,
            status:'completed',conclusion:'success',app:{id:15368}};
        if (path==='repos/'+repository+'/check-suites/7002') return {id:7002,head_branch:branch,head_sha:sourceSha,
            status:'completed',conclusion:'success',app:{id:15368}};
        if (path==='repos/'+repository+'/actions/runs/801/attempts/3/jobs?per_page=100&page=1') return {total_count:1,jobs:[
            {id:1901,name:'Basic source checks',run_id:801,run_attempt:3,workflow_name:'Basic source checks',status:'completed',conclusion:'success'}]};
        if (path==='repos/'+repository+'/actions/runs/901') return {id:901,path:'.github/workflows/develop-integration.yml',
            head_branch:'main',head_sha:workflowSha,event:'workflow_dispatch',status:'in_progress',run_attempt:2};
        if (path==='repos/'+repository+'/actions/runs/901/attempts/2/jobs?per_page=100&page=1') return {total_count:jobs.length,jobs};
        if (path==='repos/'+repository+'/git/trees/'+sourceTree+'?recursive=1') return {sha:sourceTree,truncated:false,tree:treeRows('source')};
        if (path==='repos/'+repository+'/git/trees/'+candidateTree+'?recursive=1') return {sha:candidateTree,truncated:false,tree:treeRows('candidate')};
        if (path==='repos/'+repository+'/git/trees/'+developTree+'?recursive=1') return {sha:developTree,truncated:false,tree:treeRows('develop')};
        if (path==='repos/'+repository+'/commits/'+developSha) return {sha:developSha,commit:{tree:{sha:developTree}},parents:[]};
        if (path==='repos/'+repository+'/commits/'+sourceSha) return {sha:sourceSha,commit:{tree:{sha:sourceTree}},parents:[{sha:developSha}]};
        if (path==='repos/'+repository+'/commits/'+candidateSha) return {sha:candidateSha,commit:{tree:{sha:candidateTree}},parents:[{sha:sourceSha}]};
        if (path==='repos/'+repository+'/compare/'+sourceSha+'...'+candidateSha) return {base_commit:{sha:sourceSha},head_commit:{sha:candidateSha},
            ahead_by:1,behind_by:0,status:'ahead',files:[{filename:'app/runtime/modules.php'},{filename:'app/production-files.json'},{filename:'app/core-manifest.json'}]};
        if (path==='repos/'+repository+'/commits/'+sourceSha+'/check-runs?filter=all&per_page=100&page=1') return {total_count:1,check_runs:[basic]};
        if (path==='repos/'+repository+'/commits/'+candidateSha+'/check-runs?filter=all&per_page=100&page=1') return {total_count:state.checks.length,check_runs:state.checks};
        if (path==='repos/'+repository+'/check-runs' && method==='POST') {
            const check={id:state.checks.length+3000,name:payload.name,head_sha:payload.head_sha,external_id:payload.external_id,
                app:{id:15368},status:'completed',conclusion:'success',check_suite:{id:7002},
                details_url:'https://github.com/'+repository+'/actions/runs/901'};state.checks.push(check);return check;
        }
        if (path==='repos/'+repository+'/statuses/'+candidateSha && method==='POST') {
            const status={...payload,id:4000+state.statuses.length,creator:{login:'github-actions[bot]'}};
            state.statuses.unshift(status);return status;
        }
        if (path==='repos/'+repository+'/commits/'+candidateSha+'/status?per_page=100&page=1') {
            return {total_count:state.statuses.length,statuses:state.statuses.map(({creator,...status})=>status)};
        }
        if (path==='repos/'+repository+'/commits/'+candidateSha+'/statuses?per_page=100&page=1') return state.statuses;
        if (path==='repos/'+repository+'/git/refs/heads/develop' && method==='PATCH') {
            state.updates.push({path,method,payload});state.develop=payload.sha;return {ref:'refs/heads/develop',object:{type:'commit',sha:payload.sha}};
        }
        throw new Error('Unexpected fixture request: '+method+' '+path);
    };
    return {call,state};
}

{
    const f=fixture(sourceSha),original=f.call;
    const selectedContext={...context,featureQualification:true,ref:'refs/heads/feature/ci-tests',
        workflowRef:repository+'/.github/workflows/develop-integration.yml@refs/heads/feature/ci-tests'};
    const versionBytes=Buffer.from('0.6.1\n');
    const versionSha=createHash('sha1').update(`blob ${versionBytes.length}\0`).update(versionBytes).digest('hex');
    const selectedApi=(path,method='GET',payload=null)=>{
        if (path.endsWith('/collaborators/klusik/permission')) return {permission:'admin'};
        if (path.endsWith('/git/ref/heads/main')) return {object:{sha:developSha}};
        if (path.endsWith('/git/blobs/'+versionSha)) return {
            sha:versionSha,encoding:'base64',size:versionBytes.length,content:versionBytes.toString('base64'),
        };
        const result=original(path,method,payload);
        if (path.endsWith('/actions/runs/901')) return {...result,head_branch:'feature/ci-tests',
            actor:{login:'klusik'},triggering_actor:{login:'klusik'}};
        if ([sourceTree,developTree].some(tree=>path.endsWith('/git/trees/'+tree+'?recursive=1'))) {
            return {...result,tree:[...result.tree.map(entry=>
                entry.path==='scripts/audit_registry.php' && path.includes(sourceTree)
                    ?{...entry,sha:'e'.repeat(40)}:entry),
            {path:'winapp/VERSION',mode:'100644',type:'blob',sha:versionSha}]};
        }
        return result;
    };
    assert.equal(selectDevelopIntegration(branch,selectedContext,repository,selectedApi).sourceSha,sourceSha,
        'explicit feature workflow selection accepts actual changed test/audit definitions before main installation');
    assert.throws(()=>selectDevelopIntegration(branch,selectedContext,repository,(path,method='GET',payload=null)=>{
        const response=selectedApi(path,method,payload);
        return path.endsWith('/git/trees/'+sourceTree+'?recursive=1')
            ? {...response,tree:[...response.tree,{path:'winapp/new_runtime.py',mode:'100644',type:'blob',sha:'f'.repeat(40)}]}
            : response;
    }),/must be greater than published/,'unchanged WinApp version rejects selection before preparation or FULL');
    assert.throws(()=>selectDevelopIntegration(branch,selectedContext,repository,(path,method='GET',payload=null)=>
        path.endsWith('/actions/runs/901')?{...selectedApi(path,method,payload),triggering_actor:{login:'attacker'}}
            :selectedApi(path,method,payload)),/BLOCKED/,'an unselected actor cannot authorize feature publication');
}

assert.equal(validBranchName(branch),true,'comma and hash are valid Git branch characters');
for (const invalid of ['feature/a b','feature/a#x\\y','feature/a..b','feature/.hidden','feature/end.lock'])
    assert.equal(validBranchName(invalid),false,'invalid ref '+invalid+' must fail');

{
    const f=fixture(sourceSha);
    // REST-created custom checks can share a prior suite while this native BASIC attempt owns a new suite.
    assert.deepEqual(selectDevelopIntegration(branch,context,repository,f.call),{branch,sourceSha,
        expectedDevelopSha:developSha,sourceBase:developSha,basicRunId:'801',basicRunAttempt:'3'});
}

{
    const f=fixture(sourceSha),original=f.call;
    f.call=(path,...args)=>path.endsWith('/check-suites/7001')
        ? {...original(path,...args),conclusion:'failure'} : original(path,...args);
    assert.deepEqual(selectDevelopIntegration(branch,context,repository,f.call),{branch,sourceSha,
        expectedDevelopSha:developSha,sourceBase:developSha,basicRunId:'801',basicRunAttempt:'3'},
    'An unrelated aggregate failure in the custom check run’s associated suite cannot override native BASIC success.');
}

for (const [label,patch] of [
    ['associated suite identity',{id:7003}],
    ['associated suite branch',{head_branch:'feature/other'}],
    ['associated suite source SHA',{head_sha:'e'.repeat(40)}],
    ['associated suite Actions App',{app:{id:1}}],
]) {
    const f=fixture(sourceSha),original=f.call;
    f.call=(path,...args)=>path.endsWith('/check-suites/7001')
        ? {...original(path,...args),...patch} : original(path,...args);
    assert.throws(()=>selectDevelopIntegration(branch,context,repository,f.call),/BLOCKED/,
        label+' mismatch remains rejected even though its aggregate result is not authoritative.');
}

{
    const f=fixture(sourceSha),original=f.call;
    f.call=(path,...args)=>{
        if (path==='repos/'+repository+'/commits/'+sourceSha
            +'/check-runs?filter=all&per_page=100&page=1') {
            const response=original(path,...args);
            return {...response,check_runs:response.check_runs.map(check=>({
                ...check,conclusion:'failure',
            }))};
        }
        return original(path,...args);
    };
    assert.throws(()=>selectDevelopIntegration(branch,context,repository,f.call),/BLOCKED/,
        'A failed exact custom BASIC check remains rejected even when its native suite/job are green.');
}

for (const [label,patch] of [
    ['foreign native suite',{head_branch:'feature/other'}],
    ['red native suite',{conclusion:'failure'}],
    ['wrong native suite App',{app:{id:1}}],
    ['native suite on another commit',{head_sha:'e'.repeat(40)}],
]) {
    const f=fixture(sourceSha),original=f.call;
    f.call=(path,...args)=>path.endsWith('/check-suites/7002')
        ? {...original(path,...args),...patch} : original(path,...args);
    assert.throws(()=>selectDevelopIntegration(branch,context,repository,f.call),/BLOCKED/,label+' rejected');
}

{
    const f=fixture();
    const checked=validateDevelopIntegration(request,context,repository,f.call);
    assert.deepEqual(checked.plan,{branch:'develop',oldSha:developSha,newSha:candidateSha});
    assert.equal(checked.record.native_owners.length,18,
        'Persist only the 18 actual native owner results.');
    assert.equal(checked.record.source_sha,sourceSha);
    assert.equal(checked.record.candidate_sha,candidateSha);
}

{
    // Parent directory object IDs change with generated leaves and are not extra source changes.
    const f=fixture(),original=f.call;
    f.call=(path,...args)=>path.endsWith('/git/trees/'+candidateTree+'?recursive=1')
        ? {...original(path,...args),tree:original(path,...args).tree.map(entry=>entry.type==='tree'
            ? {...entry,sha:'7'.repeat(40)} : entry)} : original(path,...args);
    assert.doesNotThrow(()=>validateDevelopIntegration(request,context,repository,f.call));
}

for (const [label,change] of [
    ['wrong repository',c=>{c.repository='attacker/PHP_gallery';}],
        ['candidate-sourced workflow',c=>{c.workflowRef=repository+'/.github/workflows/develop-integration.yml@refs/heads/feature/x';}],
    ['non-dispatch event',c=>{c.eventName='push';}],
    ['wrong workflow file',c=>{c.workflowPath='.github/workflows/candidate-preparation.yml';}],
]) {
    const f=fixture(),bad={...context};change(bad);
    assert.throws(()=>validateDevelopIntegration(request,bad,repository,f.call),/BLOCKED/,label+' rejected');
}

for (const [label,mutate] of [
    ['stale source head',f=>{f.state.source='e'.repeat(40);}],
    ['stale develop lease',f=>{f.state.develop='e'.repeat(40);}],
]) {
    const f=fixture();mutate(f);
    assert.throws(()=>validateDevelopIntegration(request,context,repository,f.call),/BLOCKED/,label+' rejected');
    if (label==='stale develop lease') {
        assert.throws(()=>integrateDevelop(request,context,repository,f.call),/BLOCKED/);
        assert.equal(f.state.updates.length,0,'a stale lease cannot write develop');
        assert.equal(f.state.checks.length,0,'a stale lease cannot publish green custom checks');
    }
}

for (const [label,mutate] of [
    ['source is not one direct commit over develop',f=>{f.call=(path,...args)=>path.endsWith('/commits/'+sourceSha)
        ? {sha:sourceSha,commit:{tree:{sha:sourceTree}},parents:[{sha:'e'.repeat(40)}]} : f.original(path,...args);}],
    ['source edits its own BASIC authority workflow',f=>{f.call=(path,...args)=>path.endsWith('/git/trees/'+sourceTree+'?recursive=1')
        ? {...f.original(path,...args),tree:f.original(path,...args).tree.map(entry=>entry.path==='.github/workflows/candidate-preparation.yml'
            ? {...entry,sha:'9'.repeat(40)} : entry)} : f.original(path,...args);}],
    ['source edits transitive BASIC audit code',f=>{f.call=(path,...args)=>path.endsWith('/git/trees/'+sourceTree+'?recursive=1')
        ? {...f.original(path,...args),tree:f.original(path,...args).tree.map(entry=>entry.path==='scripts/audit.php'
            ? {...entry,sha:'9'.repeat(40)} : entry)} : f.original(path,...args);} ],
    ['recursive tree response must identify the requested tree',f=>{f.call=(path,...args)=>path.endsWith('/git/trees/'+sourceTree+'?recursive=1')
        ? {...f.original(path,...args),sha:'e'.repeat(40)} : f.original(path,...args);} ],
    ['candidate includes an unowned path',f=>{f.call=(path,...args)=>path.endsWith('/git/trees/'+candidateTree+'?recursive=1')
        ? {...f.original(path,...args),tree:[...f.original(path,...args).tree,{path:'src/unreviewed.php',mode:'100644',type:'blob',sha:'7'.repeat(40)}]}
        : f.original(path,...args);}],
]) {
    const f=fixture();f.original=f.call;mutate(f);
    assert.throws(()=>validateDevelopIntegration(request,context,repository,f.call),/BLOCKED/,label+' rejected');
}

for (const [label,mutate] of [
    ['BASIC from another source SHA',checks=>{checks[0].head_sha='e'.repeat(40);}],
    ['BASIC external identity from another attempt',checks=>{checks[0].external_id='basic:800:2:'+sourceSha;}],
    ['wrong BASIC workflow path',run=>{run.path='.github/workflows/other.yml';}],
]) {
    const f=fixture(),original=f.call;
    f.call=(path,...args)=>{
        const result=original(path,...args);
        if (label==='wrong BASIC workflow path' && path.endsWith('/actions/runs/801')) mutate(result);
        if (label!=='wrong BASIC workflow path' && path.endsWith('/check-runs?filter=all&per_page=100&page=1')) mutate(result.check_runs);
        return result;
    };
    assert.throws(()=>validateDevelopIntegration(request,context,repository,f.call),/BLOCKED/,label+' rejected');
}

for (const [label,mutate] of [
    ['missing native owner',jobs=>{jobs.pop();}],
    ['red native owner',jobs=>{jobs[0].conclusion='failure';}],
    ['duplicate native owner',jobs=>{jobs.push({...jobs[0],id:9999});}],
    ['wrong native attempt',jobs=>{jobs[0].run_attempt=1;}],
]) {
    const f=fixture(),original=f.call;
    f.call=(path,...args)=>{
        const response=original(path,...args);
        if (path.endsWith('/attempts/2/jobs?per_page=100&page=1')) {mutate(response.jobs);response.total_count=response.jobs.length;}
        return response;
    };
    assert.throws(()=>validateDevelopIntegration(request,context,repository,f.call),/BLOCKED/,label+' rejected');
}

{
    const f=fixture();
    const result=integrateDevelop(request,context,repository,f.call);
    assert.equal(result.state,'published');
    assert.equal(result.sha,candidateSha);
    assert.equal(result.record.check_run_id,3000);
    assert.equal(result.record.matrix_check_run_id,3001);
    assert.equal(result.record.matrix_status_id,4000);
    assert.equal(result.record.matrix_status_target_url,`https://github.com/${repository}/actions/runs/${context.runId}`);
    assert.deepEqual(f.state.updates[0].payload,{sha:candidateSha,force:false});
}

{
    const f=fixture(),original=f.call;
    f.call=(path,method='GET',payload=null)=>{
        const result=original(path,method,payload);
        if (method==='POST' && (path==='repos/'+repository+'/check-runs'
            || path==='repos/'+repository+'/statuses/'+candidateSha)) {
            throw new Error('simulated lost provider write response');
        }
        return result;
    };
    const result=integrateDevelop(request,context,repository,f.call);
    assert.equal(result.state,'published','read-after-write reconciliation completes exact publication');
    assert.equal(f.state.checks.length,2,'lost check responses are reconciled without duplicate POST');
    assert.equal(f.state.statuses.length,1,'lost status response is reconciled without replaying POST');
    assert.equal(f.state.updates.length,1,'confirmed publication performs one develop update');
}

for (const [visibility,errorPattern,expectedWaits] of [
    ['delayed',null,2],
    ['missing',/required check Complete required CI matrix did not become visible after creation/,5],
    ['duplicate',/required check is missing or duplicated/,0],
]) {
    const f=fixture(),call=f.call,waits=[];
    const name='Complete required CI matrix';
    const checkList=`repos/${repository}/commits/${candidateSha}/check-runs?filter=all&per_page=100&page=1`;
    let readsAfterWrite=0;
    const transport=(path,method='GET',payload=null)=>{
        const response=call(path,method,payload);
        if (visibility==='delayed' && method==='POST' && path===`repos/${repository}/check-runs` && payload.name===name) {
            throw new Error('GitHub API request failed: ECONNRESET');
        }
        if (path!==checkList || !f.state.checks.some(check=>check.name===name)) return response;
        readsAfterWrite++;
        if (visibility==='delayed' && readsAfterWrite===1) throw new Error('GitHub API request failed: HTTP 503');
        if (visibility==='duplicate') {
            const duplicate={...response.check_runs.find(check=>check.name===name),id:3999};
            return {total_count:response.total_count+1,check_runs:[...response.check_runs,duplicate]};
        }
        if (visibility==='missing' || readsAfterWrite===2) {
            return {total_count:response.total_count-1,check_runs:response.check_runs.filter(check=>check.name!==name)};
        }
        return response;
    };
    const publish=()=>integrateDevelop(request,context,repository,transport,delay=>waits.push(delay));
    if (errorPattern) {
        assert.throws(publish,errorPattern);
        assert.equal(f.state.statuses.length,0);
        assert.equal(f.state.updates.length,0);
    } else {
        assert.equal(publish().record.matrix_check_run_id,3001);
        assert.equal(f.state.updates.length,1);
    }
    assert.deepEqual(waits,Array(expectedWaits).fill(2000));
    assert.equal(f.state.checks.length,2,'Each required check is created once during reconciliation.');
}

{
    const f=fixture(),call=f.call,waits=[];
    const combined=`repos/${repository}/commits/${candidateSha}/status?per_page=100&page=1`;
    const history=`repos/${repository}/commits/${candidateSha}/statuses?per_page=100&page=1`;
    let combinedReads=0,historyReads=0;
    const transport=(path,method='GET',payload=null)=>{
        const response=call(path,method,payload);
        if (path===combined && f.state.statuses.length===1 && ++combinedReads===1) {
            return {total_count:0,statuses:[]};
        }
        if (path===history && f.state.statuses.length===1 && ++historyReads===1) return [];
        return response;
    };
    const result=integrateDevelop(request,context,repository,transport,delay=>waits.push(delay));
    assert.deepEqual(waits,[2000,2000]);
    assert.equal(result.record.matrix_status_id,4000);
    assert.equal(f.state.statuses.length,1,'Delayed rollup and history are read again after a single status POST.');
    assert.equal(f.state.updates.length,1);
}

{
    const f=fixture(),original=f.call;
    f.call=(path,method='GET',payload=null)=>{
        const result=original(path,method,payload);
        if (method==='PATCH') throw new Error('GitHub API request failed: gh: read: connection reset by peer (ECONNRESET)');
        return result;
    };
    const result=integrateDevelop(request,context,repository,f.call);
    assert.equal(result.state,'published','lost PATCH reply is reconciled from exact current refs and checks');
    assert.equal(f.state.updates.length,1,'ambiguous PATCH is never replayed');
}

{
    const f=fixture(),original=f.call;
    f.call=(path,method='GET',payload=null)=>{
        const result=original(path,method,payload);
        return method==='PATCH' ? {} : result;
    };
    assert.equal(integrateDevelop(request,context,repository,f.call).state,'published',
        'a missing success body is resolved by exact read-after-write checks');
    assert.equal(f.state.updates.length,1);
}

{
    const f=fixture(),original=f.call;
    f.call=(path,...args)=>{
        const result=original(path,...args);
        if (path.endsWith('/attempts/2/jobs?per_page=100&page=1')) result.jobs[0].conclusion='failure';
        return result;
    };
    assert.throws(()=>integrateDevelop(request,context,repository,f.call),/BLOCKED/);
    assert.equal(f.state.statuses.length,0,'failed FULL cannot publish a successful commit status');
    assert.equal(f.state.updates.length,0,'failed FULL cannot move develop');
}

{
    const f=fixture(),original=f.call;
    f.call=(path,method='GET',payload=null)=>{
        const result=original(path,method,payload);
        if (method==='POST' && path==='repos/'+repository+'/statuses/'+candidateSha) result.creator.login='attacker';
        return result;
    };
    assert.throws(()=>integrateDevelop(request,context,repository,f.call),/BLOCKED/);
    assert.equal(f.state.updates.length,0,'a status from another publisher cannot move develop');
}

{
    const repository='owner/gallery',candidate='a'.repeat(40),workflowSha='b'.repeat(40),moved='c'.repeat(40);
    const record={schema_version:2,repository,source_branch:'feature/cleanup',candidate_sha:candidate,
        observed_develop_sha:candidate,ref_write:true,matrix_status_id:55,
        matrix_status_target_url:`https://github.com/${repository}/actions/runs/900`,run_id:'900',run_attempt:'1',
        workflow_sha:workflowSha,feature_qualification:{execution:{run_id:'900'}}};
    const context={repository,workflowPath:'.github/workflows/develop-integration.yml',
        workflowRef:'.github/workflows/develop-integration.yml@refs/heads/develop',eventName:'workflow_dispatch',
        ref:'refs/heads/develop',runId:'910',runAttempt:'1',headSha:candidate};
    const checks=['Develop integration qualification','Complete required CI matrix'].map((name,index)=>({
        id:60+index,name,head_sha:candidate,external_id:`integration:900:1:${candidate}`,
        status:'completed',conclusion:'success',app:{id:15368},check_suite:{id:70+index},details_url:null}));
    const status={id:55,state:'success',context:'Complete required CI matrix',
        target_url:record.matrix_status_target_url,creator:{login:'github-actions[bot]'}};
    let deleteCalls=0;
    const call=(path)=>{
        if (path===`repos/${repository}/actions/runs/910/attempts/1`) return {id:910,run_attempt:1,
            head_sha:candidate,head_branch:'develop',path:context.workflowPath,event:'workflow_dispatch',status:'in_progress',
            actor:{login:'owner'},triggering_actor:{login:'owner'}};
        if (path===`repos/${repository}/collaborators/owner/permission`) return {permission:'admin'};
        if (path===`repos/${repository}/actions/runs/900/attempts/1`) return {id:900,run_attempt:1,
            head_sha:workflowSha,path:context.workflowPath,status:'completed',conclusion:'success'};
        if (path===`repos/${repository}/commits/${candidate}/check-runs?filter=all&per_page=100&page=1`)
            return {total_count:checks.length,check_runs:checks};
        if (path===`repos/${repository}/commits/${candidate}/status?per_page=100&page=1`)
            return {total_count:1,statuses:[{id:55,state:'success',context:status.context,target_url:status.target_url}]};
        if (path===`repos/${repository}/commits/${candidate}/statuses?per_page=100&page=1`) return [status];
        if (path===`repos/${repository}/git/ref/heads/develop`) return {object:{sha:candidate}};
        if (path===`repos/${repository}/git/ref/heads/feature/cleanup`) return {object:{sha:moved}};
        throw new Error('Unexpected cleanup fixture request: '+path);
    };
    assert.throws(()=>cleanupIntegratedBranch(record,context,repository,call,()=>{deleteCalls++;}),/moved/,
        'cleanup refuses a source branch that advanced after publication');
    assert.equal(deleteCalls,0,'a moved branch never reaches the exact-lease deletion adapter');
    const missing=(path)=>{
        if (path===`repos/${repository}/git/ref/heads/feature/cleanup`) {
            throw new Error('BLOCKED_API_NOT_FOUND: gh command failed (1).');
        }
        return call(path);
    };
    assert.equal(cleanupIntegratedBranch(record,context,repository,missing,()=>{deleteCalls++;}).state,
        'cleanup_complete','an exact provider 404 proves the source branch is already absent');
    assert.equal(deleteCalls,0);
}

// Reproduce the exact provider rejection from integration run 38899855917 without network or real delays.
const requiredCheckPending='GitHub API request failed: gh: Repository rule violations found\n\n'
    +'Required status check "Complete required CI matrix" is expected.\n\n (HTTP 422)\n';
for (const failures of [1,5,6]) {
    const f=fixture(),waits=[];let attempts=0;
    const call=(path,method='GET',payload=null)=>{
        if (method==='PATCH') {
            attempts++;
            assert.deepEqual(payload,{sha:candidateSha,force:false},'every retry preserves the exact non-forced target');
            if (attempts<=failures) throw new Error(requiredCheckPending);
        }
        return f.call(path,method,payload);
    };
    const publish=()=>integrateDevelop(request,context,repository,call,milliseconds=>waits.push(milliseconds));
    if (failures===6) assert.throws(publish,{message:requiredCheckPending},'persistent rejection remains fatal');
    else assert.equal(publish().sha,candidateSha,'a delayed required check can settle without replaying FULL');
    assert.equal(attempts,Math.min(failures+1,6));
    assert.deepEqual(waits,Array(Math.min(failures,5)).fill(2000),'bounded waits occur only between rejected attempts');
    assert.equal(f.state.checks.length,2,'retries reuse the original exact-candidate check IDs');
    assert.equal(f.state.statuses.length,1,'retries retain the same authenticated commit status');
    assert.equal(f.state.updates.length,failures===6?0:1,'only a confirmed successful request changes the fixture ref');
}

for (const message of [
    requiredCheckPending.replace('HTTP 422','HTTP 403'),
    requiredCheckPending.replace('HTTP 422','HTTP 500'),
    requiredCheckPending.replace('Complete required CI matrix','Other required check'),
    requiredCheckPending.replace('\n\n (HTTP 422)','\nChanges must be made through a pull request.\n\n (HTTP 422)'),
    'GitHub API request failed: connection reset after request',
]) {
    const f=fixture();let attempts=0;
    const call=(path,method='GET',payload=null)=>{
        if (method==='PATCH') {attempts++;throw new Error(message);}
        return f.call(path,method,payload);
    };
    assert.throws(()=>integrateDevelop(request,context,repository,call,()=>assert.fail('permanent/ambiguous errors cannot wait')),
        {message},'unrelated or mixed failures must not retry');
    assert.equal(attempts,1);
    assert.equal(f.state.updates.length,0);
}

for (const [label,change] of [
    ['feature moved',f=>{f.state.source='e'.repeat(40);}],
    ['develop moved',f=>{f.state.develop='e'.repeat(40);}],
    ['check failed',f=>{f.state.checks[1].conclusion='failure';}],
    ['check missing',f=>{f.state.checks.pop();}],
    ['check duplicated',f=>{f.state.checks.push({...f.state.checks[1],id:9999});}],
    ['check replaced',f=>{f.state.checks[1].id=9999;}],
    ['wrong check app',f=>{f.state.checks[1].app.id=1;}],
    ['wrong check SHA',f=>{f.state.checks[1].head_sha='e'.repeat(40);}],
    ['status failed',f=>{f.state.statuses[0].state='failure';}],
    ['status missing',f=>{f.state.statuses=[];}],
    ['status replaced',f=>{f.state.statuses[0].id=9999;}],
    ['native owner failed',f=>{
        const original=f.call;
        f.call=(path,...args)=>{
            const result=original(path,...args);
            if (path.endsWith('/attempts/2/jobs?per_page=100&page=1')) result.jobs[0].conclusion='failure';
            return result;
        };
    }],
    ['BASIC superseded',f=>{
        const original=f.call;
        f.call=(path,...args)=>{
            const result=original(path,...args);
            if (path.includes('/candidate-preparation.yml/runs?')) {
                result.workflow_runs.push({...result.workflow_runs[0],id:802});result.total_count++;
            }
            return result;
        };
    }],
    ['publisher cancelled',f=>{
        const original=f.call;
        f.call=(path,...args)=>{
            const result=original(path,...args);
            if (path.endsWith('/actions/runs/901')) result.status='completed';
            return result;
        };
    }],
]) {
    const f=fixture();let attempts=0,waits=0;
    const call=(path,method='GET',payload=null)=>{
        if (method==='PATCH') {attempts++;throw new Error(requiredCheckPending);}
        return f.call(path,method,payload);
    };
    assert.throws(()=>integrateDevelop(request,context,repository,call,()=>{waits++;change(f);}),/BLOCKED/,
        label+' during propagation must invalidate publication');
    assert.equal(waits,1,label+' stops after the first wait');
    assert.equal(attempts,1,label+' cannot reach another ref write');
    assert.equal(f.state.updates.length,0);
}

{
    const generated=new Map([['modules.php',Buffer.from('runtime')],['production-files.json',Buffer.from('{}')],['core-manifest.json',Buffer.from('{}')]]);
    const archive=storedZip(generated),uploadDigest=createHash('sha256').update(archive).digest('hex');
    const digest='sha256:'+uploadDigest;
    // Exercise the workflow-to-helper boundary with the actual bare upload-action output.
    const workflow=readFileSync(new URL('../.github/workflows/develop-integration.yml',import.meta.url),'utf8');
    const fullJob=workflow.match(/^  full:\n([\s\S]*?)(?=^  [a-z][a-z0-9-]*:)/m)?.[1] ?? '';
    assert.match(fullJob,/^    needs: \[select, publish-candidate, inherited-basic\]$/m,
        'FULL must wait for selected source, prepared candidate and independent BASIC');
    const fullCondition=fullJob.match(/^    if: \$\{\{ ([^\n]+) \}\}$/m)?.[1] ?? '';
    const expectedFullCondition="!cancelled() && inputs.qualified_run == '' && needs.select.result == 'success' && needs.publish-candidate.result == 'success' && (needs.inherited-basic.result == 'success' || inputs.recover_existing) && needs.publish-candidate.outputs.candidate_sha == needs.publish-candidate.outputs.final_source_sha";
    assert.equal(fullCondition,expectedFullCondition,
        'FULL must require cancellation safety, successful direct dependencies and the BASIC-qualified final source SHA');
    assert.match(fullJob,/checkout_ref: \$\{\{ needs\.publish-candidate\.outputs\.candidate_sha \}\}/,
        'FULL checkout must remain bound to the published candidate');
    const executableFullCondition=fullCondition.replaceAll('needs.publish-candidate','needs["publish-candidate"]').replaceAll('needs.inherited-basic','needs["inherited-basic"]');
    const fullConditionCases=[
        {name:'ordinary feature integration requires independent BASIC',cancelled:false,select:'success',publish:'success',candidate:sourceSha,source:sourceSha,
            optional:{prepare:'success','inherited-basic':{result:'success'}},expected:true},
        {name:'authority update retains successful optional BASIC',cancelled:false,select:'success',publish:'success',candidate:sourceSha,source:sourceSha,
            optional:{prepare:'success','inherited-basic':{result:'success'}},expected:true},
        {name:'sealed execution suppresses duplicate FULL',cancelled:false,select:'success',publish:'success',candidate:sourceSha,source:sourceSha,
            optional:{},qualifiedRun:'123',expected:false},
        {name:'failed independent BASIC blocks FULL',cancelled:false,select:'success',publish:'success',candidate:sourceSha,source:sourceSha,
            optional:{'inherited-basic':{result:'failure'}},expected:false},
        ...['failure','skipped','cancelled'].flatMap(result=>[
            {name:'select '+result+' blocks FULL',cancelled:false,select:result,publish:'success',candidate:sourceSha,source:sourceSha,optional:{},expected:false},
            {name:'publication '+result+' blocks FULL',cancelled:false,select:'success',publish:result,candidate:sourceSha,source:sourceSha,optional:{},expected:false},
        ]),
        {name:'cancelled workflow blocks FULL',cancelled:true,select:'success',publish:'success',candidate:sourceSha,source:sourceSha,optional:{},expected:false},
        {name:'generated child requires a new squash checkpoint',cancelled:false,select:'success',publish:'success',candidate:candidateSha,source:sourceSha,optional:{},expected:false},
        {name:'automatic squash with fresh BASIC proceeds',cancelled:false,select:'success',publish:'success',candidate:candidateSha,source:sourceSha,qualified:candidateSha,optional:{},expected:true},
        {name:'missing final qualification blocks FULL',cancelled:false,select:'success',publish:'success',candidate:candidateSha,source:sourceSha,qualified:'',optional:{},expected:false},
    ];
    for (const scenario of fullConditionCases) {
        const needs={select:{result:scenario.select,outputs:{source_sha:scenario.source}},
            'publish-candidate':{result:scenario.publish,outputs:{candidate_sha:scenario.candidate,final_source_sha:scenario.qualified ?? scenario.source}},
            'inherited-basic':{result:'success'},...scenario.optional};
        const inputs={qualified_run:scenario.qualifiedRun ?? '',recover_existing:false};
        assert.equal(runInNewContext(executableFullCondition,{cancelled:()=>scenario.cancelled,needs,inputs}),scenario.expected,
            'FULL condition evaluation: '+scenario.name);
    }
    const planJob=workflow.match(/^  log-capacity-plan:\n([\s\S]*?)(?=^  log-capacity:)/m)?.[1] ?? '';
    const capacityJob=workflow.match(/^  log-capacity:\n([\s\S]*?)(?=^  full:)/m)?.[1] ?? '';
    assert.match(planJob,/^    needs: \[select, publish-candidate, inherited-basic\]$/m,
        'applicability planning can finish while the ordinary matrix runs');
    assert.match(planJob,/^    permissions:\n      contents: read$/m,
        'the early plan has a read-only token');
    assert.doesNotMatch(planJob,/develop-log-capacity\.mjs" qualify|actions: write/,
        'the plan cannot dispatch capacity');
    assert.match(capacityJob,/^    needs: \[select, publish-candidate, inherited-basic, full, log-capacity-plan\]$/m,
        'the capacity gate sees the authoritative ordinary matrix outcome');
    const capacityCondition=capacityJob.match(/^    if: \$\{\{ ([^\n]+) \}\}$/m)?.[1] ?? '';
    const executableCapacityCondition=capacityCondition.replace(/needs\.([a-z]+(?:-[a-z]+)+)/g,
        (_match,job)=>'needs["'+job+'"]');
    for (const [full,plan,qualified,expected] of [
        ['success','success','',true],
        ['failure','success','',false],
        ['cancelled','success','',false],
        ['skipped','success','',false],
        ['success','failure','',false],
        ['skipped','skipped','123',true],
    ]) {
        const needs={select:{result:'success'},
            'publish-candidate':{result:'success',outputs:{candidate_sha:sourceSha,final_source_sha:sourceSha}},
            'inherited-basic':{result:'success'},full:{result:full},'log-capacity-plan':{result:plan}};
        const inputs={qualified_run:qualified,recover_existing:false};
        assert.equal(runInNewContext(executableCapacityCondition,{cancelled:()=>false,needs,inputs}),expected,
            'capacity gate admission for FULL '+full+', plan '+plan+', retained run '+qualified);
    }
    const publisher=workflow.match(/^  publish-candidate:\n([\s\S]*?)(?=^  full:)/m)?.[1] ?? '';
    const finalPublisher=workflow.match(/^  publish-develop:\n([\s\S]*)/m)?.[1] ?? '';
    assert.match(publisher,/checks: read/,'fresh BASIC authentication can read native and custom checks');
    assert.match(publisher,/qualified=await waitForPreparedBasic\(/,'publication must await authenticated BASIC');
    for (const [environment,output] of [['SOURCE_SHA','final_source_sha'],['BASIC_RUN_ID','basic_run_id'],['BASIC_RUN_ATTEMPT','basic_run_attempt']]) {
        assert.ok(finalPublisher.includes(environment+': ${{ needs.publish-candidate.outputs.'+output+' }}'),
            'final integration consumes the prepared candidate qualification: '+environment);
        assert.ok(publisher.includes(output+': ${{ steps.publish.outputs.'+output+' }}'),
            'publisher exposes the exact final qualification: '+output);
    }
    const expression=workflow.match(/^\s+artifact_digest: (.+)$/m)?.[1].trim();
    assert.ok(expression,'preparation exposes the archive digest');
    const dispatchedDigest=expression.replace('${{ steps.upload.outputs.artifact-digest }}',uploadDigest);
    assert.equal(dispatchedDigest,digest,'upload hex must match algorithm-qualified provider metadata');
    const releaseWorkflow=readFileSync(new URL('../.github/workflows/release-qualification.yml',import.meta.url),'utf8');
    assert.ok(!releaseWorkflow.includes('delta_artifact_sha256:'),'release trusts protected develop instead of reopening source delta evidence');
    const sourceOnly={...context,runId:901};
    const published=[];let blobCount=0,sourceRef=sourceSha;
    const api=(path,method='GET',payload=null)=>{
        if (path==='repos/'+repository+'/actions/runs/901') return {id:901,path:'.github/workflows/develop-integration.yml',
            head_branch:'main',head_sha:workflowSha,event:'workflow_dispatch',status:'in_progress',run_attempt:2};
        if (path==='repos/'+repository+'/actions/artifacts/44') return {id:44,name:'develop-integration-prepared-state',digest,
            expired:false,workflow_run:{id:901},size_in_bytes:archive.length};
        if (path==='repos/'+repository+'/git/ref/heads/'+encodeURIComponent(branch).replace(/%2F/gi,'/')) return {object:{sha:sourceRef}};
        if (path==='repos/'+repository+'/git/ref/heads/develop') return {object:{sha:developSha}};
        if (path==='repos/'+repository+'/commits/'+sourceSha) return {sha:sourceSha,commit:{tree:{sha:sourceTree},message:'Implement feature\n\nRefs: #185'},parents:[{sha:developSha}]};
        if (path==='repos/'+repository+'/git/blobs') return {sha:(++blobCount).toString(16).padStart(40,'0')};
        if (path==='repos/'+repository+'/git/trees') {published.push({kind:'tree',payload});return {sha:candidateTree};}
        if (path==='repos/'+repository+'/git/commits') {published.push({kind:'commit',payload});return {sha:candidateSha};}
        if (path==='repos/'+repository+'/git/refs/heads/'+encodeURIComponent(branch).replace(/%2F/gi,'/') && payload) {
            published.push({kind:'ref',payload});sourceRef=payload.sha;return {object:{sha:payload.sha}};
        }
        throw new Error('Unexpected artifact fixture request '+path);
    };
    const result=publishPreparedCandidate({repository,branch,sourceSha,expectedDevelopSha:developSha,
        artifactId:44,artifactDigest:dispatchedDigest,runId:901},sourceOnly,
        (path,method,payload)=>api(path,method,payload),{api,download:()=>archive});
    assert.equal(result.candidateSha,candidateSha);
    assert.equal(published.find(item=>item.kind==='commit').payload.parents[0],sourceSha);
    sourceRef=sourceSha;
    const noOp=publishPreparedCandidate({repository,branch,sourceSha,expectedDevelopSha:developSha,
        artifactId:44,artifactDigest:digest,runId:901},sourceOnly,
        (path,method,payload)=>path==='repos/'+repository+'/git/trees'
            ? {sha:sourceTree} : api(path,method,payload),
        {api:path=>path==='repos/'+repository+'/git/trees' ? {sha:sourceTree} : api(path),download:()=>archive});
    assert.equal(noOp.candidateSha,sourceSha,'identical generated state reuses S instead of creating a no-op child');
    const before=published.length;
    assert.throws(()=>publishPreparedCandidate({repository,branch,sourceSha,expectedDevelopSha:developSha,
        artifactId:44,artifactDigest:'sha256:'+'0'.repeat(64),runId:901},sourceOnly,
        (path,method,payload)=>api(path,method,payload),{api,download:()=>archive}),/BLOCKED/);
    assert.equal(published.length,before,'a provider digest mismatch cannot create candidate Git objects or refs');

    let mutationFailure=false;
    const autoApi=(path,method='GET',payload=null)=>{
        if (path==='repos/'+repository) return {full_name:repository,node_id:'R_fixture'};
        if (path==='graphql') {
            assert.equal(method,'POST');
            assert.deepEqual(payload.variables.input.refUpdates,[{
                name:'refs/heads/'+branch,beforeOid:sourceSha,afterOid:candidateSha,force:true,
            }],'only the selected feature ref can be rewritten under its exact old-head lease');
            if (mutationFailure) return {errors:[{message:'stale beforeOid'}]};
            sourceRef=candidateSha;
            return {data:{updateRefs:{clientMutationId:payload.variables.input.clientMutationId}}};
        }
        return api(path,method,payload);
    };
    const autoRequest={repository,branch,sourceSha,expectedDevelopSha:developSha,
        autoSquashGenerated:true,artifactId:44,artifactDigest:digest,runId:901};
    sourceRef=sourceSha;
    const squashed=publishPreparedCandidate(autoRequest,sourceOnly,autoApi,{api:autoApi,download:()=>archive});
    assert.equal(squashed.candidateSha,candidateSha);
    const squashCommit=published.filter(item=>item.kind==='commit').at(-1).payload;
    assert.deepEqual(squashCommit.parents,[developSha],'prepared tree remains exactly one commit above develop');
    assert.equal(squashCommit.tree,candidateTree);
    assert.equal(squashCommit.message,'Implement feature\n\nRefs: #185\n\nPrepared-From: '+sourceSha);
    sourceRef=sourceSha;
    mutationFailure=true;
    assert.throws(()=>publishPreparedCandidate(autoRequest,sourceOnly,autoApi,{api:autoApi,download:()=>archive}),/conditional feature branch update/);
    assert.equal(sourceRef,sourceSha,'a rejected atomic lease preserves the concurrent branch head');
    mutationFailure=false;
    let refWrites=0;
    const lostReply=(path,method,payload)=>{
        const reply=autoApi(path,method,payload);
        if (path==='graphql') {
            refWrites++;
            throw new Error('GitHub API POST failed: HTTP 503');
        }
        return reply;
    };
    const reconciled=publishPreparedCandidate(autoRequest,sourceOnly,lostReply,{api:lostReply,download:()=>archive});
    assert.equal(reconciled.candidateSha,candidateSha,'an ambiguous leased write recovers the exact published candidate');
    assert.equal(refWrites,1,'provider readback must never issue a second feature mutation');
    sourceRef=sourceSha;
    assert.throws(()=>publishPreparedCandidate({...autoRequest,autoSquashGenerated:'true'},sourceOnly,autoApi,
        {api:autoApi,download:()=>archive}),/BLOCKED/,'non-boolean automatic rewrite consent is refused');
    const autoNoOp=(path,method,payload)=>path==='repos/'+repository+'/git/trees' ? {sha:sourceTree} : autoApi(path,method,payload);
    const unchanged=publishPreparedCandidate(autoRequest,sourceOnly,autoNoOp,{api:autoNoOp,download:()=>archive});
    assert.equal(unchanged.candidateSha,sourceSha,'automatic mode preserves an already prepared commit');
    assert.throws(()=>publishPreparedCandidate(autoRequest,sourceOnly,(path,method,payload)=>{
        if (path==='graphql') return {data:{updateRefs:{clientMutationId:payload.variables.input.clientMutationId}}};
        return autoApi(path,method,payload);
    },{api:autoApi,download:()=>archive}),/changed after publication/,
    'a mutation response alone cannot replace the final feature-ref read');
}

/** Build an already squashed candidate with a freshly dispatched exact-SHA BASIC attempt.
 * @param {boolean} [existing=false] Whether an authorized exact BASIC run is visible before a dispatch is attempted.
 * @returns {IntegrationFixture} Inert provider with one-commit ancestry and successful dispatch/native/custom BASIC metadata.
 */
function preparedBasicFixture(existing=false) {
    const f=fixture(sourceSha),original=f.call;
    let dispatched=existing;
    f.call=(path,method='GET',payload=null)=>{
        if (path==='repos/'+repository+'/actions/workflows/candidate-preparation.yml/dispatches') {
            assert.equal(method,'POST');
            assert.deepEqual(payload,{ref:branch,inputs:{maintenance_full:false},return_run_details:true});
            dispatched=true;
            return {workflow_run_id:801};
        }
        if (path==='repos/'+repository+'/actions/runs/801/attempts/1/jobs?per_page=100&page=1') {
            const response=original(path.replace('/attempts/1/','/attempts/3/'));
            return {...response,jobs:response.jobs.map(job=>({...job,run_attempt:1}))};
        }
        const response=original(path,method,payload);
        if (path==='repos/'+repository+'/actions/runs/801') return {...response,event:'workflow_dispatch',run_attempt:1,
            actor:{login:'github-actions[bot]'},triggering_actor:{login:'github-actions[bot]'}};
        if (path.includes('/actions/workflows/candidate-preparation.yml/runs?')) {
            if (!dispatched) return {total_count:0,workflow_runs:[]};
            return {...response,workflow_runs:response.workflow_runs.map(run=>({...run,
                path:'.github/workflows/candidate-preparation.yml',event:'workflow_dispatch',run_attempt:1,
                actor:{login:'github-actions[bot]'},triggering_actor:{login:'github-actions[bot]'}}))};
        }
        if (path==='repos/'+repository+'/commits/'+sourceSha+'/check-runs?filter=all&per_page=100&page=1') {
            return {...response,check_runs:response.check_runs.map(check=>({...check,external_id:'basic:801:1:'+sourceSha}))};
        }
        return response;
    };
    return f;
}

{
    const preparedRequest={repository,branch,candidateSha:sourceSha,expectedDevelopSha:developSha};
    const f=preparedBasicFixture();
    assert.equal(await dispatchPreparedBasic(preparedRequest,context,f.call,()=>0,async()=>{}),'801');
    await assert.rejects(()=>dispatchPreparedBasic(preparedRequest,{...context,authorityUpdate:true},f.call,()=>0,async()=>{}),/BLOCKED/);
    const lostReply=preparedBasicFixture(),originalPost=lostReply.call;
    lostReply.call=(path,...args)=>path.endsWith('/dispatches')
        ? (()=>{originalPost(path,...args);throw new Error('socket hang up');})() : originalPost(path,...args);
    assert.equal(await dispatchPreparedBasic(preparedRequest,context,lostReply.call,()=>0,async()=>{}),'801',
        'a lost POST reply reconciles the exact server-created workflow run');
    const malformedReply=preparedBasicFixture(),malformedCall=malformedReply.call;
    malformedReply.call=(path,...args)=>path.endsWith('/dispatches')
        ? (malformedCall(path,...args),undefined) : malformedCall(path,...args);
    assert.equal(await dispatchPreparedBasic(preparedRequest,context,malformedReply.call,()=>0,async()=>{}),'801',
        'a 204 response reconciles through the provider listing');
    let missingReads=0;
    const missingRun=preparedBasicFixture(),missingCall=missingRun.call;
    missingRun.call=(path,...args)=>{
        if (path.endsWith('/dispatches')) return (missingCall(path,...args),undefined);
        if (path.includes('/actions/workflows/candidate-preparation.yml/runs?')) {
            missingReads++;
            return {total_count:0,workflow_runs:[]};
        }
        return missingCall(path,...args);
    };
    await assert.rejects(()=>dispatchPreparedBasic(preparedRequest,context,missingRun.call,()=>0,async()=>{}),/outcome was not visible/,
        'a successful POST with no matching provider run fails after bounded discovery');
    assert.equal(missingReads,4,'preflight plus three discovery reads are bounded independently of fake clock advancement');
    const rejectedPost=preparedBasicFixture(),rejectedCall=rejectedPost.call;
    rejectedPost.call=(path,...args)=>path.endsWith('/dispatches')
        ? (()=>{throw new Error('HTTP 422 validation failed');})() : rejectedCall(path,...args);
    await assert.rejects(()=>dispatchPreparedBasic(preparedRequest,context,rejectedPost.call,()=>0,async()=>{}),/HTTP 422/,
        'definitive provider rejection is never reconciled as an ambiguous POST');
    const badActor=preparedBasicFixture(),badActorCall=badActor.call;
    badActor.call=(path,...args)=>{
        const result=badActorCall(path,...args);
        return path.includes('/actions/workflows/candidate-preparation.yml/runs?')
            ? {...result,workflow_runs:result.workflow_runs.map(run=>({...run,actor:{login:'attacker'}}))} : result;
    };
    await assert.rejects(()=>dispatchPreparedBasic(preparedRequest,context,badActor.call,()=>0,async()=>{}),/unauthorized actor/,
        'foreign actors cannot claim the exact candidate dispatch');
    const existingSuccess=preparedBasicFixture(true),existingCall=existingSuccess.call;
    existingSuccess.call=(path,...args)=>{
        const result=existingCall(path,...args);
        if (path.includes('/actions/workflows/candidate-preparation.yml/runs?'))
            return {...result,workflow_runs:result.workflow_runs.map(run=>({...run,event:'push'}))};
        return path==='repos/'+repository+'/actions/runs/801' ? {...result,event:'push'} : result;
    };
    assert.equal(await dispatchPreparedBasic(preparedRequest,context,existingSuccess.call,()=>0,async()=>{}),'801',
        'an exact authorized existing successful BASIC may be adopted');
    assert.equal((await waitForPreparedBasic({...preparedRequest,basicRunId:'801'},context,existingSuccess.call,
        async()=>{},()=>0)).basicRunId,'801','the adopted authoritative push attempt remains the selected BASIC proof');
    const terminalRed=preparedBasicFixture(true),redCall=terminalRed.call;
    terminalRed.call=(path,...args)=>{
        const result=redCall(path,...args);
        return path.includes('/actions/workflows/candidate-preparation.yml/runs?')
            ? {...result,workflow_runs:result.workflow_runs.map(run=>({...run,status:'completed',conclusion:'failure'}))} : result;
    };
    await assert.rejects(()=>dispatchPreparedBasic(preparedRequest,context,terminalRed.call,()=>0,async()=>{}),/terminal: failure/,
        'an exact terminal failure is never adopted or retried');
    const movedBeforeDispatch=preparedBasicFixture();
    movedBeforeDispatch.state.source=candidateSha;
    await assert.rejects(()=>dispatchPreparedBasic(preparedRequest,context,movedBeforeDispatch.call,()=>0,async()=>{}),/ref changed/,
        'a moved source lease blocks dispatch');
    let visibilityTime=0,listReads=0;
    const delayedVisibility=preparedBasicFixture(),visibleCall=delayedVisibility.call;
    delayedVisibility.call=(path,...args)=>{
        if (path.includes('/actions/workflows/candidate-preparation.yml/runs?') && listReads++<2) {
            return {total_count:0,workflow_runs:[]};
        }
        return visibleCall(path,...args);
    };
    assert.equal(await dispatchPreparedBasic(preparedRequest,context,delayedVisibility.call,
        ()=>visibilityTime,async milliseconds=>{visibilityTime+=milliseconds;}),'801',
    'provider indexing delay is retried within the original deadline');
    const superseded=preparedBasicFixture(),supersededCall=superseded.call;
    superseded.call=(path,...args)=>{
        const result=supersededCall(path,...args);
        return path.includes('/actions/workflows/candidate-preparation.yml/runs?') && result.total_count===1
            ? {...result,total_count:2,workflow_runs:[...result.workflow_runs,
                {...result.workflow_runs[0],id:802,run_attempt:2}]} : result;
    };
    await assert.rejects(()=>dispatchPreparedBasic(preparedRequest,context,superseded.call,()=>0,async()=>{}),/superseded/,
        'a newer exact-SHA workflow attempt cannot be hidden behind the returned older ID');

    const waitRequest={...preparedRequest,basicRunId:'801'};
    let elapsed=0,polls=0;
    const queued=(path,...args)=>{
        const response=f.call(path,...args);
        return path==='repos/'+repository+'/actions/runs/801' && polls++===0
            ? {...response,status:'queued',conclusion:null} : response;
    };
    const selected=await waitForPreparedBasic(waitRequest,context,queued,async milliseconds=>{elapsed+=milliseconds;},()=>elapsed);
    assert.equal(elapsed,5000,'queued BASIC uses the named polling interval');
    assert.equal(selected.sourceSha,sourceSha);
    assert.equal(selected.basicRunId,'801');
    assert.equal(selected.basicRunAttempt,'1');
    let initiallyMissing=true;
    elapsed=0;
    const visibleAfterDispatch=await waitForPreparedBasic(waitRequest,context,(path,...args)=>{
        if (initiallyMissing && path==='repos/'+repository+'/actions/runs/801') {
            initiallyMissing=false;
            throw new Error('GitHub API request failed: gh: Not Found (HTTP 404)');
        }
        return f.call(path,...args);
    },async milliseconds=>{elapsed+=milliseconds;},()=>elapsed);
    assert.equal(visibleAfterDispatch.basicRunId,'801','a delayed API read must keep the original dispatched BASIC run');
    assert.equal(elapsed,5000,'a transient 404 is retried within the bounded wait');
    for (const patch of [
        {head_sha:candidateSha},{head_branch:'feature/other'},{run_attempt:2},
        {path:'.github/workflows/other.yml'},{status:'completed',conclusion:'failure'},
        {status:'completed',conclusion:'cancelled'},{status:'unknown'},
    ]) {
        await assert.rejects(()=>waitForPreparedBasic(waitRequest,context,(path,...args)=>{
            const response=f.call(path,...args);
            return path==='repos/'+repository+'/actions/runs/801' ? {...response,...patch} : response;
        }),/BLOCKED/);
    }
    elapsed=0;
    await assert.rejects(()=>waitForPreparedBasic(waitRequest,context,(path,...args)=>{
        const response=f.call(path,...args);
        return path==='repos/'+repository+'/actions/runs/801' ? {...response,status:'queued',conclusion:null} : response;
    },async milliseconds=>{elapsed+=milliseconds;},()=>elapsed),/timed out/);
    assert.equal(elapsed,15*60*1000,'waiting is bounded without real fixture sleeps');
    f.state.source=candidateSha;
    await assert.rejects(()=>waitForPreparedBasic(waitRequest,context,f.call),/BLOCKED/,'a concurrent feature push blocks continuation');
    f.state.source=sourceSha;
    f.state.develop=candidateSha;
    await assert.rejects(()=>waitForPreparedBasic(waitRequest,context,f.call),/BLOCKED/,'a concurrent develop change blocks continuation');
    f.state.develop=developSha;
    await assert.rejects(()=>waitForPreparedBasic(waitRequest,context,(path,...args)=>{
        const response=f.call(path,...args);
        if (path.includes('/actions/workflows/candidate-preparation.yml/runs?')) {
            return {total_count:2,workflow_runs:[...response.workflow_runs,
                {...response.workflow_runs[0],id:802,status:'queued',conclusion:null}]};
        }
        return response;
    }),/BLOCKED/,'a newer unfinished BASIC run supersedes the dispatched evidence');
    await assert.rejects(()=>waitForPreparedBasic(waitRequest,context,(path,...args)=>{
        const response=f.call(path,...args);
        return path.endsWith('/check-suites/7002') ? {...response,conclusion:'failure'} : response;
    }),/BLOCKED/,'a green run cannot hide a failed native BASIC suite');
    const final=validateDevelopIntegration({...request,sourceSha,candidateSha:sourceSha,basicRunId:'801',basicRunAttempt:'1'},context,repository,f.call);
    assert.equal(final.record.source_sha,sourceSha);
    assert.equal(final.record.candidate_sha,sourceSha,'final evidence binds BASIC and FULL to the same one-commit candidate');
}

/** Supply genuine-shaped owner recovery with old maintenance FULL and fresh main-run native owners.
 * @returns {IntegrationFixture} Existing fixture state and independent exact-attempt recovery provider rows.
 */
function recoveryFixture() {
    const f=fixture(sourceSha),original=f.call;
    f.state.develop=sourceSha;
    const previousChecks=['Candidate qualification','Complete required CI matrix'].map((name,index)=>({
        id:1100+index,name,head_sha:sourceSha,external_id:`candidate:801:3:${sourceSha}`,
        app:{id:15368},status:'completed',conclusion:'success'}));
    const previousJobs=[...ownerNames.map((name,index)=>({id:1200+index,
        name:'Full CI for the published prepared SHA / '+name,run_id:801,run_attempt:3,
        workflow_name:'Basic source checks',status:'completed',conclusion:'success'})),
        ...['Prepare source candidate at event SHA','Reject superseded qualification'].map((name,index)=>({
            id:1300+index,name,run_id:801,run_attempt:3,workflow_name:'Basic source checks',status:'completed',conclusion:'success'}))];
    f.call=(path,method='GET',payload=null)=>{
        if (path.endsWith('/collaborators/klusik/permission')) return {permission:'admin'};
        if (path.endsWith('/actions/runs/901')) return {...original(path),actor:{login:'klusik'},triggering_actor:{login:'klusik'}};
        if (path.endsWith('/actions/runs/801') || path.endsWith('/actions/runs/801/attempts/3')) {
            return {...original('repos/'+repository+'/actions/runs/801'),event:'workflow_dispatch'};
        }
        if (path.endsWith('/actions/runs/801/attempts/3/jobs?per_page=100&page=1')) {
            const native=original(path);return {total_count:native.jobs.length+previousJobs.length,jobs:[...native.jobs,...previousJobs]};
        }
        if (path.endsWith('/commits/'+sourceSha+'/check-runs?filter=all&per_page=100&page=1')) {
            const native=original(path);const rows=[...native.check_runs,...previousChecks,...f.state.checks];
            return {total_count:rows.length,check_runs:rows};
        }
        return original(path,method,payload);
    };
    return f;
}
const recoveryRequest={...request,candidateSha:sourceSha};
{
    const f=recoveryFixture();
    assert.equal(selectDevelopIntegration(branch,context,repository,f.call,true).expectedDevelopSha,developSha);
    const recovered=recoverDevelop(recoveryRequest,context,repository,f.call);
    assert.equal(recovered.sha,sourceSha);
    assert.equal(recovered.record.schema_version,1,'retain the artifact protocol accepted by existing release origins');
    assert.equal(recovered.record.recovery_mode,'existing-develop');
    assert.equal(recovered.record.ref_write,false);
    assert.equal(recovered.record.native_owners.length,18,
        'fresh actual native owner results, never logical rows or old job IDs');
    assert.equal(recovered.record.expected_develop_sha,developSha,'retain true historical source parent');
    assert.equal(f.state.updates.length,0,'recovery must never write any Git ref');
    assert.equal(f.state.develop,sourceSha);
    assert.equal(f.state.checks.length,2);
    // Existing release consumers retain schema 1 and all original native owner names.
    const digest='sha256:'+'7'.repeat(64);
    const identity={candidate_sha:sourceSha,candidate_tree:sourceTree,workflow_sha:workflowSha,
        workflow_path:context.workflowPath,run_id:'901',run_attempt:'2',
        check_run_id:recovered.record.check_run_id,artifact_id:7,artifact_sha256:digest};
    const reader=(path,...args)=>{
        const workflow=ciOwnerWorkflowResponse(path);
        if (workflow) return workflow;
        if (path.endsWith('/actions/runs/901/attempts/2')) return {id:901,run_attempt:2,
            path:context.workflowPath,event:'workflow_dispatch',head_branch:'main',head_sha:workflowSha,
            name:'Integrate into develop',status:'completed',conclusion:'success'};
        if (path.endsWith('/commits/'+sourceSha+'/check-runs?per_page=100&page=1&filter=all')) {
            return {total_count:f.state.checks.length,check_runs:f.state.checks};
        }
        if (path.endsWith('/commits/'+workflowSha)) return {sha:workflowSha};
        if (path.endsWith('/git/ref/heads/main')) return {ref:'refs/heads/main',object:{type:'commit',sha:workflowSha}};
        return f.call(path,...args);
    };
    const native=f.call(`repos/${repository}/actions/runs/901/attempts/2/jobs?per_page=100&page=1`).jobs
        .map(job=>job.name==='Publish develop integration' ? {...job,status:'completed',conclusion:'success'} : job);
    assert.equal(verifyIntegrationEvidence({lifecycle_schema:3,coverage_schema:1,selected_develop_sha:sourceSha,integration:identity},
        repository,{api:reader,integrationJobs:native,integrationEvidence:{payload:recovered.record,
            provider:{artifact_id:7,artifact_digest:digest,run_id:'901'}}}).candidate_sha,sourceSha);
    assert.throws(()=>selectDevelopIntegration(branch,context,repository,f.call),/BLOCKED/,
        'normal integration remains strict when source already equals develop');
}
for (const mutate of [
    f=>{const base=f.call;f.call=(path,...args)=>path.endsWith('/actions/runs/901')
        ? {...base(path,...args),actor:{login:'other'}} : base(path,...args);},
    f=>{const base=f.call;f.call=(path,...args)=>path.endsWith('/actions/runs/901')
        ? {...base(path,...args),triggering_actor:{login:'other'}} : base(path,...args);},
    f=>{const base=f.call;f.call=(path,...args)=>path.endsWith('/collaborators/klusik/permission')
        ? {permission:'read'} : base(path,...args);},
    f=>{f.state.develop='e'.repeat(40);},
    f=>{const base=f.call;f.call=(path,...args)=>path.endsWith('/actions/runs/801/attempts/3')
        ? {...base(path,...args),run_attempt:4} : base(path,...args);},
    f=>{const base=f.call;f.call=(path,...args)=>path.endsWith('/actions/runs/801/attempts/3/jobs?per_page=100&page=1')
        ? {...base(path,...args),jobs:base(path,...args).jobs.map(job=>job.name.includes('Required Chromium') ? {...job,conclusion:'skipped'} : job)} : base(path,...args);},
    f=>{const base=f.call;f.call=(path,...args)=>path.endsWith('/actions/runs/901/attempts/2/jobs?per_page=100&page=1')
        ? {...base(path,...args),jobs:base(path,...args).jobs.map(job=>job.name.includes('Required Chromium') ? {...job,conclusion:'failure'} : job)} : base(path,...args);},
    f=>{const base=f.call;f.call=(path,...args)=>path.endsWith('/commits/'+sourceSha+'/check-runs?filter=all&per_page=100&page=1')
        ? {...base(path,...args),check_runs:base(path,...args).check_runs.map(check=>check.name==='Candidate qualification' ? {...check,head_sha:candidateSha} : check)} : base(path,...args);},
]) {
    const f=recoveryFixture();mutate(f);
    assert.throws(()=>recoverDevelop(recoveryRequest,context,repository,f.call),/BLOCKED/);
    assert.equal(f.state.updates.length,0);
    assert.equal(f.state.checks.length,0,'adverse recovery evidence cannot publish green metadata');
}
{
    const f=recoveryFixture(),base=f.call;
    f.call=(path,method,payload)=>{
        const result=base(path,method,payload);
        if (method==='POST') f.state.develop='e'.repeat(40);
        return result;
    };
    assert.throws(()=>recoverDevelop(recoveryRequest,context,repository,f.call),/BLOCKED/);
    assert.equal(f.state.updates.length,0,'a mid-publication race must never be repaired with a ref write');
}

/** Complete job rows used by the lifecycle API fixture.
 * @typedef {Array<Record<string,unknown>>} LifecycleTestJobs
 */
/** Data returned by the fake lifecycle API.
 * @typedef {{requests:Array<{path:string,method:string}>,api:(path:string,method?:string,payload?:unknown|null)=>unknown}} LifecycleApiFixture
 */
/** Create a bounded exact-attempt job inventory for lifecycle policy fixtures.
 * @param {string} runId Exact hosted workflow run ID.
 * @param {number} attempt Exact hosted workflow attempt.
 * @param {LifecycleTestJobs} [overrides] Job rows replacing same-name defaults, with an empty list by default.
 * @returns {LifecycleTestJobs} Complete required-owner rows and one advisory row.
 */
function lifecycleJobs(runId,attempt,overrides=[]) {
    const changed=new Map(overrides.map(job=>[job.name,job]));
    return [...fullMatrixOwners().map((name,index)=>({id:index+1,run_id:Number(runId),run_attempt:attempt,
        name:'Develop integration / '+name,status:'in_progress',conclusion:null})),
    {id:999,run_id:Number(runId),run_attempt:attempt,name:'Develop integration / Advisory macOS production package',
        status:'completed',conclusion:'failure'}].map(job=>({...job,...changed.get(job.name)}));
}

/** Create a hermetic lifecycle API with exact workflow metadata and mutable capacity jobs.
 * @param {LifecycleTestJobs} capacityJobs Exact attempt capacity job rows.
 * @param {string} [title] Provider run title; defaults to a marked archive request.
 * @param {string} [actor] Provider actor login; defaults to github-actions[bot].
 * @param {string} [status=queued] Provider run status; defaults to queued.
 * @returns {LifecycleApiFixture} Inert adapter and captured calls.
 */
function lifecycleApiFixture(capacityJobs,title=`Log capacity archive ${candidateSha} | automatic ${capacityRequest}`,
    actor='github-actions[bot]',status='queued') {
    const requests=[];
    const run={id:Number(capacityRunId),run_attempt:Number(capacityAttempt),path:'.github/workflows/gallery-workflows.yml',
        event:'workflow_dispatch',name:'Isolated gallery workflows',display_title:title,status,actor:{login:actor},
        repository:{full_name:repository},head_repository:{full_name:repository},head_branch:'feature/lifecycle',head_sha:candidateSha};
    return {requests,api:(path,method='GET')=>{
        requests.push({path,method});
        if (path===`repos/${repository}/actions/runs/${capacityRunId}/cancel` && method==='POST') return {};
        if (path===`repos/${repository}/actions/runs/${capacityRunId}`) return run;
        if (path===`repos/${repository}/actions/runs/${capacityRunId}/attempts/${capacityAttempt}/jobs?per_page=100&page=1`) {
            return {total_count:capacityJobs.length,jobs:capacityJobs};
        }
        if (path===`repos/${repository}/actions/runs/${integrationRunId}/attempts/${integrationAttempt}/jobs?per_page=100&page=1`) {
            const jobs=lifecycleJobs(integrationRunId,Number(integrationAttempt));
            return {total_count:jobs.length,jobs};
        }
        throw new Error('Unexpected lifecycle fixture API: '+path);
    }};
}

const integrationRunId='7001',integrationAttempt='2',capacityRunId='8001',capacityAttempt='1';
const capacityRequest=`${integrationRunId}.${integrationAttempt}.${'a'.repeat(64)}`;
const capacityRunRow=actor=>({id:Number(capacityRunId),run_attempt:Number(capacityAttempt),
    actor:{login:actor ?? 'github-actions[bot]'},repository:{full_name:repository},
    head_repository:{full_name:repository},head_branch:'feature/lifecycle',head_sha:candidateSha});
{
    const workflow=readFileSync(new URL('../.github/workflows/gallery-workflows.yml',import.meta.url),'utf8');
    assert.match(workflow,/github\.actor == 'github-actions\[bot\]' && inputs\.capacity_request != ''\s+&& format\('automatic-\{0\}', inputs\.capacity_request\)/,
        'only the token-owned marked dispatch uses automatic fingerprint concurrency');
    assert.match(workflow,/format\('manual-\{0\}', github\.run_id\)/,
        'manual capacity invocations receive independent concurrency groups');
    let reads=0;
    assert.equal(createCapacityLifecycle({}, {api:()=>{reads++;throw new Error('unexpected API');}}).stopReason(),null,
        'hermetic callers without GITHUB_RUN_ID do not query hosted state');
    assert.equal(reads,0);
    const failed='Develop integration / '+fullMatrixOwners()[0];
    const failedJobs=lifecycleJobs(integrationRunId,Number(integrationAttempt),[
        {name:failed,run_id:Number(integrationRunId),run_attempt:Number(integrationAttempt),status:'completed',conclusion:'failure'},
    ]);
    const failedApi=(_path)=>({total_count:failedJobs.length,jobs:failedJobs});
    assert.deepEqual(createCapacityLifecycle({GITHUB_REPOSITORY:repository,GITHUB_RUN_ID:integrationRunId,
        GITHUB_RUN_ATTEMPT:integrationAttempt},{api:failedApi}).stopReason(),
    {job:failed,conclusion:'failure',reason:`Required FULL job ${failed} ended with failure.`},
    'a terminal required FULL failure yields a useful stop diagnosis');
    const skipped='Develop integration / '+fullMatrixOwners()[1];
    const skippedJobs=lifecycleJobs(integrationRunId,Number(integrationAttempt),[
        {name:skipped,run_id:Number(integrationRunId),run_attempt:Number(integrationAttempt),status:'completed',conclusion:'skipped'},
    ]);
    assert.equal(createCapacityLifecycle({GITHUB_REPOSITORY:repository,GITHUB_RUN_ID:integrationRunId,
        GITHUB_RUN_ATTEMPT:integrationAttempt},{api:()=>({total_count:skippedJobs.length,jobs:skippedJobs})}).stopReason().conclusion,'skipped',
    'skipped required FULL owners are adverse terminal outcomes');
    const advisoryOnly=lifecycleJobs(integrationRunId,Number(integrationAttempt));
    assert.equal(createCapacityLifecycle({GITHUB_REPOSITORY:repository,GITHUB_RUN_ID:integrationRunId,
        GITHUB_RUN_ATTEMPT:integrationAttempt},{api:()=>({total_count:advisoryOnly.length,jobs:advisoryOnly})}).stopReason(),null,
    'an advisory failure does not stop capacity admission');
}
{
    const queued=[{id:1,run_id:Number(capacityRunId),run_attempt:Number(capacityAttempt),
        name:'Log capacity archive / mariadb-10-11',status:'queued',conclusion:null}];
    const make=(jobs,title,actor,status)=>{
        const fixture=lifecycleApiFixture(jobs,title,actor,status);
        return {...fixture,lifecycle:createCapacityLifecycle({GITHUB_REPOSITORY:repository},{api:fixture.api})};
    };
    const owned=make(queued);
    assert.deepEqual(owned.lifecycle.handleStop(capacityRunRow(),
        {owned:true,shared:false,request:capacityRequest}),
    {action:'cancel_requested',reason:'Redundant automatic capacity run had not started capacity work.'});
    assert.equal(owned.requests.filter(request=>request.method==='POST').length,1,
        'an exact exclusively owned queued automatic run is cancelled once');
    for (const [label,options,jobs,title,actor] of [
        ['manual', {owned:false,shared:false,request:capacityRequest},queued],
        ['manual marked', {owned:true,shared:false,request:capacityRequest},queued,
            `Log capacity archive ${candidateSha} | automatic ${capacityRequest}`,'contributor'],
        ['shared', {owned:true,shared:true,request:capacityRequest},queued],
        ['spoofed marker', {owned:true,shared:false,request:capacityRequest},queued,
            'Log capacity archive '+candidateSha+' | automatic '+capacityRequest.replace(/a{64}$/,'b'.repeat(64))],
        ['started', {owned:true,shared:false,request:capacityRequest},
            [{...queued[0],status:'in_progress'}]],
        ['completed', {owned:true,shared:false,request:capacityRequest},
            [{...queued[0],status:'completed',conclusion:'success'}]],
    ]) {
        const fixture=make(jobs,title,actor);
        const decision=fixture.lifecycle.handleStop(capacityRunRow(actor),options);
        assert.notEqual(decision.action,'cancel_requested',`${label} capacity must be preserved`);
        assert.equal(fixture.requests.filter(request=>request.method==='POST').length,0,
            `${label} capacity never receives a cancellation request`);
    }
    const noJobs=make([]);
    assert.equal(noJobs.lifecycle.handleStop(capacityRunRow(),
        {owned:true,shared:false,request:capacityRequest}).action,'cancel_requested',
    'a queued run with no provider jobs yet remains inside the pre-start cancellation boundary');
    const validating=make([{id:2,run_id:Number(capacityRunId),run_attempt:Number(capacityAttempt),
        name:'Validate isolated capacity dispatch',status:'in_progress',conclusion:null}],undefined,undefined,'in_progress');
    assert.equal(validating.lifecycle.handleStop(capacityRunRow(),
        {owned:true,shared:false,request:capacityRequest}).action,'cancel_requested',
    'an in-progress input validator can stop before the matrix begins');
    const validatorCompleted=make([{id:3,run_id:Number(capacityRunId),run_attempt:Number(capacityAttempt),
        name:'Validate isolated capacity dispatch',status:'completed',conclusion:'success'}],undefined,undefined,'in_progress');
    assert.equal(validatorCompleted.lifecycle.handleStop(capacityRunRow(),
        {owned:true,shared:false,request:capacityRequest}).action,'preserved',
    'a completed validator without an observable matrix boundary is preserved');
    const incomplete=make(queued);
    const incompleteLifecycle=createCapacityLifecycle({GITHUB_REPOSITORY:repository},{api:(path,method,payload)=>{
        const result=incomplete.api(path,method,payload);
        return path.includes('/attempts/') && path.endsWith('/jobs?per_page=100&page=1')
            ? {...result,total_count:result.total_count+1} : result;
    }});
    assert.equal(incompleteLifecycle.handleStop(capacityRunRow(),
        {owned:true,shared:false,request:capacityRequest}).action,'preserved',
    'a truncated provider job inventory cannot authorize cancellation');
    const duplicate=make([...queued,{...queued[0],name:'Log capacity archive / mysql-8-4'}]);
    const duplicateLifecycle=createCapacityLifecycle({GITHUB_REPOSITORY:repository},{api:(path,method,payload)=>{
        const result=duplicate.api(path,method,payload);
        if (path.includes('/attempts/') && path.endsWith('/jobs?per_page=100&page=1')) {
            return {total_count:2,jobs:[result.jobs[0],{...result.jobs[1],id:result.jobs[0].id}]};
        }
        return result;
    }});
    assert.equal(duplicateLifecycle.handleStop(capacityRunRow(),
        {owned:true,shared:false,request:capacityRequest}).action,'preserved',
    'duplicate provider job IDs invalidate the attempt inventory');
    const moved=make(queued);
    const movedLifecycle=createCapacityLifecycle({GITHUB_REPOSITORY:repository},{api:(path,method,payload)=>{
        const result=moved.api(path,method,payload);
        return path===`repos/${repository}/actions/runs/${capacityRunId}`
            ? {...result,head_sha:'f'.repeat(40)} : result;
    }});
    assert.equal(movedLifecycle.handleStop(capacityRunRow(),
        {owned:true,shared:false,request:capacityRequest}).action,'preserved',
    'a source identity change between discovery and cancellation prevents the write');
    const racing=make(queued);
    const raceLifecycle=createCapacityLifecycle({GITHUB_REPOSITORY:repository},{api:(path,method,payload)=>{
        if (path===`repos/${repository}/actions/runs/${capacityRunId}/cancel`) {
            throw new Error('provider cancellation race');
        }
        return racing.api(path,method,payload);
    }});
    assert.equal(raceLifecycle.handleStop({id:Number(capacityRunId),run_attempt:Number(capacityAttempt),
        actor:{login:'github-actions[bot]'}},{owned:true,shared:false,request:capacityRequest}).action,'preserved',
    'a cancellation API race is recorded without replacing the original FULL stop diagnosis');
}
