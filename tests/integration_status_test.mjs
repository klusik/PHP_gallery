/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/integration_status_test.mjs
 * Module Type: Integration Status Regression Test
 * Purpose: Bind protected-branch status publication to exact verified FULL and actual Actions identity.
 * Responsibilities: Exercise missing status, immutable qualification identity and adverse provider metadata.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {authenticatePriorStatusRun,publishIntegrationStatus,requireIntegrationStatus} from '../.github/scripts/develop-integration.mjs';

const repository='owner/gallery',candidate='a'.repeat(40),run='123';
let statuses=[];
const writes=[];
let losePostReply=false;
let postOverride=null;
const call=(path,method='GET',payload=null)=>{
    if (method==='POST') {
        assert.equal(path,`repos/${repository}/statuses/${candidate}`);
        writes.push(payload);
        const status=postOverride??{...payload,id:456,creator:{login:'github-actions[bot]'}};
        statuses=[status];
        if (losePostReply) throw new Error('simulated lost POST response');
        return status;
    }
    if (path===`repos/${repository}/commits/${candidate}/status?per_page=100&page=1`) {
        // GitHub's combined response omits creator; history below supplies it.
        return {total_count:statuses.length,statuses:statuses.map(({creator,...status})=>status)};
    }
    if (path===`repos/${repository}/commits/${candidate}/statuses?per_page=100&page=1`) return statuses;
    assert.fail(`unexpected API call ${path}`);
};
assert.throws(()=>requireIntegrationStatus(repository,candidate,
    {id:456,targetUrl:`https://github.com/${repository}/actions/runs/${run}`},call),/BLOCKED/,
    'a Check-only qualification cannot stand in for the branch-rule commit status');
losePostReply=true;
const retained=publishIntegrationStatus(repository,candidate,run,call);
losePostReply=false;
requireIntegrationStatus(repository,candidate,retained,call);
assert.deepEqual(retained,{id:456,targetUrl:`https://github.com/${repository}/actions/runs/${run}`});
assert.equal(writes[0].context,'Complete required CI matrix');
assert.equal(writes[0].state,'success');
assert.equal(writes.length,1,'status publication is separate from source execution and never invokes FULL');
assert.deepEqual(publishIntegrationStatus(repository,candidate,run,call),retained,
    'a retried publisher recognizes the exact already-published status without replaying POST');
assert.equal(writes.length,1);
const original=statuses[0];
const sealedPrior={...original,target_url:`https://github.com/${repository}/actions/runs/99`};
statuses=[sealedPrior];
assert.deepEqual(publishIntegrationStatus(repository,candidate,'124',call,
    'All required native FULL owners verified for this exact commit.',['99']),
    {id:sealedPrior.id,targetUrl:sealedPrior.target_url},
    'only an explicitly authenticated sealed prior run can supply status provenance');
assert.equal(writes.length,1);
statuses=[original];
for (const altered of [[],[original,original],[{...original,id:457}],
    ...['failure','pending','error'].map(state=>[{...original,state}]),
    [{...original,target_url:'https://example.invalid/other-run'}],
    [{...original,context:'Another check'}]]) {
    statuses=altered;
    assert.throws(()=>requireIntegrationStatus(repository,candidate,retained,call),/BLOCKED/,
        'changed identity, state or required context cannot authorize a ref update');
}
for (const altered of [{...original,creator:{login:'owner'}},{...original,creator:undefined},
    {...original,state:'failure'},{...original,context:'Another check'},
    {...original,target_url:'https://example.invalid/other-run'}]) {
    statuses=[];postOverride=altered;
    assert.throws(()=>publishIntegrationStatus(repository,candidate,run,call),/BLOCKED/,
        'readback authenticates the Actions author and exact status before its immutable ID can authorize publication');
}
postOverride=null;
for (const [repo,sha,runId] of [['owner/gallery;other',candidate,run],[repository,'HEAD',run],
    [repository,candidate,'0']]) {
    assert.throws(()=>publishIntegrationStatus(repo,sha,runId,()=>assert.fail('invalid identities cannot publish')),/BLOCKED/);
}
assert.throws(()=>publishIntegrationStatus(repository,candidate,run,()=>({id:0})),/BLOCKED/);
const workflow=readFileSync(new URL('../.github/workflows/develop-integration.yml',import.meta.url),'utf8');
{
    const retainedPublisher='234';
    const target=`https://github.com/${repository}/actions/runs/${retainedPublisher}`;
    const selected={candidate,tree:'b'.repeat(40),base:'c'.repeat(40)};
    const execution={run_id:'111',run_attempt:'1',workflow_sha:'d'.repeat(40)};
    const checks=['Develop integration qualification','Complete required CI matrix'].map((name,index)=>({
        id:100+index,name,head_sha:candidate,status:'completed',conclusion:'success',app:{id:15368},
        external_id:`integration:${retainedPublisher}:2:${candidate}`,
    }));
    const provider=()=>({total_count:checks.length,check_runs:checks});
    const readSeal=(repo,id,request)=>{
        assert.equal(repo,repository);
        assert.equal(id,retainedPublisher);
        assert.deepEqual(request,selected);
        return {record:{run_attempt:'2',feature_qualification:{execution}}};
    };
    assert.equal(authenticatePriorStatusRun(repository,selected,execution,target,provider,readSeal),retainedPublisher,
        'a previous publish-only attempt may supply the authentic status while preserving the original FULL lineage');
    assert.throws(()=>authenticatePriorStatusRun(repository,selected,{...execution,run_id:'112'},target,provider,readSeal),
        /different FULL execution/);
    assert.throws(()=>authenticatePriorStatusRun(repository,selected,execution,target,provider,(...args)=>({
        record:{...readSeal(...args).record,run_attempt:'3'},
    })),/exact required check/);
}
const publisher=workflow.slice(workflow.indexOf('  publish-develop:'));
assert.match(publisher,/statuses: write/,'only the privileged verified publication job requests status authority');
assert.ok(!workflow.slice(0,workflow.indexOf('  publish-develop:')).includes('statuses: write'));
process.stdout.write('PASS exact FULL status binding, Actions creator, stale/adverse metadata and scoped publication authority\n');
