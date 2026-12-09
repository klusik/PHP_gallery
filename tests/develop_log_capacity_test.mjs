/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/develop_log_capacity_test.mjs
 * Module Type: Regression Test
 * Purpose: Keep trusted log-capacity qualification and verification bound to immutable source evidence.
 * Responsibilities:
 *   - Exercise actual Git name-status parsing for renames, deletions and generated metadata
 *   - Prove unrelated changes never dispatch or call hosted APIs in qualify or verify modes
 *   - Reject stale/malformed receipts and mismatched synthetic report identities or digests
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {
    parseNameStatus,
    readChangedPaths,
    readEquivalentCapacityInputs,
    sourceImpactPaths,
    readCapacityImpact,
    qualifyLogCapacity,
    verifyLogCapacity,
    validateCapacityArtifact,
    validateCapacityJobs,
} from '../.github/scripts/develop-log-capacity.mjs';

const candidate='a'.repeat(40),base='b'.repeat(40),workflowSha=candidate;
const diffBytes=[
    'R100',
    'app/services/admin_log_archive_jobs.php',
    'app/services/admin_log_export_jobs.php',
    'D',
    'app/services/admin_log_archives.php',
    'M',
    'app/core-manifest.json',
].join('\0')+'\0';
const calls=[];
const execute=(program,args)=>{
    calls.push([program,args]);
    if (args[0]==='diff') return diffBytes;
    return '';
};
const records=readChangedPaths(base,candidate,execute);
assert.deepEqual(parseNameStatus(diffBytes),[
    {status:'R100',oldPath:'app/services/admin_log_archive_jobs.php',
        newPath:'app/services/admin_log_export_jobs.php'},
    {status:'D',path:'app/services/admin_log_archives.php'},
    {status:'M',path:'app/core-manifest.json'},
]);
assert.deepEqual(sourceImpactPaths(records),[
    'app/services/admin_log_archive_jobs.php',
    'app/services/admin_log_archives.php',
    'app/services/admin_log_export_jobs.php',
]);
assert.throws(()=>parseNameStatus('R100\0old-only\0'),/BLOCKED/);

const retained='c'.repeat(40);
const integrationRepair='M\0.github/scripts/feature-qualification.mjs\0';
const equivalentGit=(delta,retainedBase=base)=>(program,args)=>{
    if (args[0]==='rev-list') {
        const head=args.at(-1);
        return `${head} ${head===retained ? retainedBase : base}\n`;
    }
    return args[0]==='diff' ? delta : '';
};
assert.deepEqual(readEquivalentCapacityInputs(base,retained,candidate,equivalentGit(integrationRepair)),
    ['.github/scripts/feature-qualification.mjs']);
for (const path of ['app/services/admin_log_archive_jobs.php','scripts/audit_registry.php',
    'tests/admin_log_export_job_load_test.php','.github/workflows/gallery-workflows.yml',
    '.github/scripts/log-capacity-policy.mjs','app/core-manifest.json']) {
    assert.throws(()=>readEquivalentCapacityInputs(base,retained,candidate,equivalentGit(`M\0${path}\0`)),/BLOCKED/);
}
assert.throws(()=>readEquivalentCapacityInputs(base,retained,candidate,equivalentGit(integrationRepair,'d'.repeat(40))),/frozen develop/);

const docsDiff='M\0docs/PRODUCTION_RELIABILITY.md\0M\0app/core-manifest.json\0';
const immutableObjects=new Map(),immutableEntries=new Map();
const registerBlob=(path,bytes)=>{
    const digest=createHash('sha1').update(`blob ${Buffer.byteLength(bytes,'utf8')}\0`).update(bytes).digest('hex');
    immutableObjects.set(digest,bytes);
    immutableEntries.set(path,digest);
};
registerBlob('app/core-manifest.json',readFileSync(new URL('../app/core-manifest.json',import.meta.url),'utf8'));
registerBlob('app/runtime/modules.php',readFileSync(new URL('../app/runtime/modules.php',import.meta.url),'utf8'));
registerBlob('app/views/picture_game.php',readFileSync(new URL('../app/views/picture_game.php',import.meta.url),'utf8'));
const immutableGit=(delta)=>(program,args)=>{
    if (args[0]==='diff') return delta;
    if (args[0]==='ls-tree') {
        const path=args.at(-1),digest=immutableEntries.get(path);
        return digest ? `100644 blob ${digest}\t${path}\0` : '';
    }
    if (args[0]==='cat-file' && args[1]==='blob') return immutableObjects.get(args[2]) ?? '';
    return '';
};
const docsExecute=immutableGit(docsDiff);
const directImpact=readCapacityImpact(base,candidate,docsExecute);
assert.deepEqual(directImpact.owners,[]);
assert.deepEqual(directImpact.impact.decisions,{archive:'not_applicable',export:'not_applicable'});
assert.ok(directImpact.impact.changes.some(change=>change.path==='docs/PRODUCTION_RELIABILITY.md'
    && change.classification==='unrelated' && /documentation/.test(change.reason)));
assert.ok(directImpact.impact.changes.some(change=>change.path==='app/core-manifest.json'
    && change.reason==='generated-preparation-output'));
assert.equal(directImpact.changedPaths.includes('app/core-manifest.json'),false,
    'Generated manifest output is disclosed as filtered without becoming source impact.');
const env={REPOSITORY:'owner/gallery',SOURCE_BRANCH:'feature/capacity-transport',
    CANDIDATE_SHA:candidate,DEVELOP_SHA:base};
let apiCalls=0,dispatchCalls=0;
const adapters={
    execute:docsExecute,
    api:()=>{apiCalls++;throw new Error('unexpected hosted API call');},
    dispatch:()=>{dispatchCalls++;throw new Error('unexpected workflow dispatch');},
};
const qualified=await qualifyLogCapacity(env,adapters);
assert.equal(qualified.candidate_sha,candidate);
assert.equal(qualified.base_sha,base);
assert.equal(qualified.decision,'not_applicable');
assert.deepEqual(qualified.owners,[]);
assert.deepEqual(qualified.impact.decisions,{archive:'not_applicable',export:'not_applicable'});
assert.equal(qualified.impact.capacity_jobs_dispatched,0);
assert.ok(qualified.impact.sha256);
const verifiedUnrelated=await verifyLogCapacity({
    ...env,
    LAST_CAPACITY_REPORT:JSON.stringify(qualified),
},adapters);
assert.deepEqual(verifiedUnrelated,qualified);
assert.equal(apiCalls,0);
assert.equal(dispatchCalls,0);

const isolatedView=await qualifyLogCapacity(env,{
    ...adapters,
    execute:immutableGit('M\0app/views/picture_game.php\0'),
});
assert.equal(isolatedView.decision,'not_applicable');
assert.deepEqual(isolatedView.impact.decisions,{archive:'not_applicable',export:'not_applicable'});
assert.equal(isolatedView.impact.capacity_jobs_dispatched,0);
assert.equal(apiCalls,0);
assert.equal(dispatchCalls,0);

const expectVerifyBlocked=async (receipt,label)=>{
    await assert.rejects(
        verifyLogCapacity({...env,LAST_CAPACITY_REPORT:receipt},adapters),
        /BLOCKED/,
        label,
    );
};
await expectVerifyBlocked('{malformed','Malformed prior capacity receipt must block verification.');
await expectVerifyBlocked(JSON.stringify({...qualified,base_sha:'d'.repeat(40)}),
    'Stale prior capacity receipt must block verification.');
await expectVerifyBlocked(JSON.stringify({...qualified,decision:'verified',owners:['archive'],
    workflow_run:'490001',workflow_attempt:'1',workflow_sha:workflowSha,
    source_branch:env.SOURCE_BRANCH,workflow_path:'.github/workflows/gallery-workflows.yml',
    event:'workflow_dispatch',artifacts:[],impact:{...qualified.impact,dispatch:'new_run',
        capacity_jobs_dispatched:3},}),
    'Contradictory prior capacity evidence must block verification.');
assert.equal(apiCalls,0);
assert.equal(dispatchCalls,0);

const reportObject={
    status:'PASS',
    source:{head_sha:candidate,comparison_base:base,requested_base:base,worktree_dirty:false},
    tasks:[{id:'log-archive-capacity',status:'PASS',counts:{
        passed:1,failed:0,skipped:0,blocked:0,total:1,
    },details:{tests:[{name:'admin_log_archive_scheduler_database_test.php',
        status:'PASS',exit_code:0,timed_out:false,metrics:{verified_capacity_rows:200000}}],execution_inventory:[{
            test:'admin_log_archive_scheduler_database_test.php',
            classification:'capacity',arguments:['--capacity'],workload:200000,
        }]}}],
};
const reportBytes=Buffer.from(JSON.stringify(reportObject));
const attestation={
    schema_version:1,owner:'archive',engine:'mysql:8.4',source_sha:candidate,base_sha:base,
    workflow_run:'490001',workflow_attempt:'1',workflow_sha:workflowSha,workload:200000,
    status:'PASS',report_sha256:createHash('sha256').update(reportBytes).digest('hex'),
};
const proofBytes=Buffer.from(JSON.stringify(attestation));
const entries=new Map([['latest.json',reportBytes],['log-capacity-attestation.json',proofBytes]]);
const expected={owner:'archive',engine:'mysql:8.4',runId:'490001',attempt:1,
    candidate,base,workflowSha};
const matching=validateCapacityArtifact(entries,expected);
assert.deepEqual(matching,{owner:'archive',engine:'mysql:8.4',source_sha:candidate,
    base_sha:base,workflow_run:490001,workflow_sha:workflowSha,workload:200000,status:'PASS'});
assert.throws(()=>validateCapacityArtifact(entries,{...expected,runId:'490002'}),/BLOCKED/);
assert.throws(()=>validateCapacityArtifact(new Map([
    ['latest.json',reportBytes],
    ['log-capacity-attestation.json',Buffer.from(JSON.stringify({
        ...attestation,report_sha256:'0'.repeat(64),
    }))],
]),expected),/BLOCKED/);

const capacityRun={id:490001,run_attempt:1,head_sha:candidate,display_title:`Log capacity archive ${candidate}`};
const capacityJobs=['mariadb-10-11','mariadb-11-4','mysql-8-4'].map((engine,index)=>({
    id:index+1,run_id:capacityRun.id,run_attempt:capacityRun.run_attempt,head_sha:candidate,
    name:`Log capacity archive / ${engine}`,workflow_name:capacityRun.display_title,
    status:'completed',conclusion:'success',started_at:'2026-01-01T10:00:00Z',completed_at:'2026-01-01T10:05:00Z',
}));
assert.equal(validateCapacityJobs(capacityJobs,['archive'],capacityRun).size,3);
for (const mismatched of [{workflow_name:'Isolated gallery workflows'},{head_sha:base},{run_attempt:2},{conclusion:'failure'}]) {
    assert.throws(()=>validateCapacityJobs([
        {...capacityJobs[0],...mismatched},...capacityJobs.slice(1),
    ],['archive'],capacityRun),/BLOCKED/);
}

process.stdout.write('PASS trusted log capacity gate transport: Git rename/deletion parsing, unrelated no-dispatch verification, and synthetic report binding\n');
