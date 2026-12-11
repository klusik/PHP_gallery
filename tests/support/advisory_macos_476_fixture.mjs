/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/advisory_macos_476_fixture.mjs
 * Module Type: Advisory macOS Dispatch Regression Fixture
 * Purpose: Exercise conservative deduplication and fresh dispatch for issue 476.
 * Responsibilities: Model provider-visible workflow identity, immutable ancestry and macOS job outcomes.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';

/**
 * Run the deterministic provider contract cases for advisory macOS admission.
 * @param {Function} dispatchAdvisoryMacos Production dispatcher under test.
 * @param {{repository:string,branch:string,candidateSha:string,expectedDevelopSha:string,context:object}} identities Exact trusted request identities used by the parent fixture.
 * @returns {void} Throws at the first incorrect dispatch, reuse or refusal result.
 */
export function runAdvisoryMacos476Fixture(dispatchAdvisoryMacos,identities) {
    const {repository,branch,candidateSha,expectedDevelopSha,context}=identities;
    const request={repository,branch,candidateSha,expectedDevelopSha};
    const workflowPath='.github/workflows/gallery-workflows.yml';
    const displayTitle=`Advisory macOS package ${candidateSha} | base ${expectedDevelopSha}`;
    const baseCall=(runs=[],jobsByRun={},options={})=>{
        const calls=[];
        const call=(path,method='GET',payload)=>{
            calls.push({path,method,payload});
            if (path===`repos/${repository}/git/ref/heads/${encodeURIComponent(branch).replace(/%2F/gi,'/')}`)
                return {object:{sha:options.headSha??candidateSha}};
            if (path===`repos/${repository}/git/commits/${candidateSha}`)
                return {sha:candidateSha,parents:[{sha:options.parentSha??expectedDevelopSha}]};
            if (path.startsWith(`repos/${repository}/actions/workflows/gallery-workflows.yml/runs?`))
                return {total_count:runs.length,workflow_runs:runs};
            const jobMatch=path.match(new RegExp(`^repos/${repository}/actions/runs/(\\d+)/attempts/(\\d+)/jobs\\?per_page=100$`));
            if (jobMatch) {
                const jobs=jobsByRun[jobMatch[1]]??[];
                return {total_count:jobs.length,jobs};
            }
            if (path===`repos/${repository}/actions/workflows/gallery-workflows.yml/dispatches`) {
                assert.equal(method,'POST');
                assert.deepEqual(payload,{ref:branch,inputs:{advisory_macos:true,
                    checkout_ref:candidateSha,source_base:expectedDevelopSha},return_run_details:true});
                return {workflow_run_id:9001};
            }
            throw new Error('Unexpected advisory provider read: '+path);
        };
        return {call,calls};
    };
    const run=(id,status,conclusion,overrides={})=>({id,repository:{full_name:repository},
        head_repository:{full_name:repository},path:workflowPath,event:'workflow_dispatch',
        head_branch:branch,head_sha:candidateSha,actor:{login:'github-actions[bot]'},
        triggering_actor:{login:'github-actions[bot]'},display_title:displayTitle,
        run_attempt:2,status,conclusion,...overrides});
    const job=(id,status,conclusion,attempt=2,overrides={})=>({id,run_id:77,
        name:'Advisory macOS production package',status,conclusion,run_attempt:attempt,...overrides});

    {
        const f=baseCall();
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:true,runId:'9001',reason:'queued'});
        assert.equal(f.calls.filter(call=>call.method==='POST').length,1);
    }
    for (const [runStatus,runConclusion,jobStatus,jobConclusion,reason] of [
        ['in_progress',null,'in_progress',null,'already_active'],
        ['completed','success','completed','success','already_qualified'],
    ]) {
        const runs=[run(77,runStatus,runConclusion)],jobs={'77':[job(88,jobStatus,jobConclusion)]};
        const f=baseCall(runs,jobs);
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:true,runId:'77',reason});
        assert.equal(f.calls.some(call=>call.method==='POST'),false,'a verified active/successful run suppresses a duplicate POST');
    }
    for (const status of ['queued','in_progress']) {
        const f=baseCall([run(77,status,null)],{});
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:true,runId:'77',reason:'already_active'},'active provider run is reusable before any job rows exist');
        assert.equal(f.calls.some(call=>call.path.includes('/dispatches')),false);
    }
    for (const adverse of [
        run(77,'completed','failure'),run(77,'completed','cancelled'),
    ]) {
        const f=baseCall([adverse],{'77':[job(88,'completed',adverse.conclusion)]});
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:true,runId:'9001',reason:'queued'},'failed and cancelled attempts permit a fresh advisory retry');
    }
    for (const mismatch of [
        {actor:{login:'maintainer'}},{path:'.github/workflows/other.yml'},
        {head_sha:'e'.repeat(40)},{display_title:'Advisory macOS package '+candidateSha},
        {repository:{full_name:'other/gallery'}},{head_repository:undefined},
        {run_attempt:undefined},{triggering_actor:undefined},
    ]) {
        const f=baseCall([run(77,'completed','success',mismatch)],{'77':[job(88,'completed','success')]});
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:false,reason:'duplicate_ambiguous'},'wrong actor/workflow/SHA/repository/base marker blocks unsafe reuse and replay');
        assert.equal(f.calls.some(call=>call.method==='POST'),false);
    }
    {
        const f=baseCall([run(77,'completed','success'),run(78,'in_progress',null)],{
            '77':[job(88,'completed','success')],'78':[job(89,'in_progress',null)],
        });
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:false,reason:'duplicate_ambiguous'});
        assert.equal(f.calls.some(call=>call.method==='POST'),false,'ambiguity is diagnostic and never creates another run');
    }
    for (const malformedJobs of [
        [job(88,'completed','success'),job(89,'completed','success')],
        [job(88,'completed','success',2,{run_id:999})],
        [job(88,'completed','success',2,{name:''})],
    ]) {
        const f=baseCall([run(77,'completed','success')],{'77':malformedJobs});
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:false,reason:'duplicate_ambiguous'},'duplicate or malformed attempt job inventory cannot establish success');
        assert.equal(f.calls.some(call=>call.method==='POST'),false);
    }
    {
        const manual=run(77,'completed','success',{actor:{login:repository.split('/')[0]},
            triggering_actor:{login:repository.split('/')[0]}});
        const f=baseCall([manual],{'77':[job(88,'completed','success')]});
        assert.deepEqual(dispatchAdvisoryMacos(request,context,f.call),
            {queued:true,runId:'9001',reason:'queued'},'owner-dispatched manual checks remain independent fresh attempts');
    }
    {
        const f=baseCall([]);
        assert.deepEqual(dispatchAdvisoryMacos({...request,fresh:true},context,f.call),
            {queued:true,runId:'9001',reason:'queued'});
        assert.equal(f.calls.some(call=>call.path.includes('/runs?')),false,'explicit fresh dispatch deliberately bypasses automatic deduplication');
    }
    assert.deepEqual(dispatchAdvisoryMacos(request,context,baseCall([],{},{headSha:'e'.repeat(40)}).call),
        {queued:false,reason:'source_moved'});
    assert.deepEqual(dispatchAdvisoryMacos(request,context,baseCall([],{},{parentSha:'e'.repeat(40)}).call),
        {queued:false,reason:'base_mismatch'});
    assert.deepEqual(dispatchAdvisoryMacos(request,context,()=>{throw new Error('provider unavailable');}),
        {queued:false,reason:'dispatch_unavailable'},'provider read failures remain nonblocking advisory diagnostics');
}
