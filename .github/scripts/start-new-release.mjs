/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/start-new-release.mjs
 * Module Type: Pushed Release Initialization
 * Purpose: Add an immutable origin to an existing maintainer-pushed release branch.
 * Responsibilities:
 *   - Preserve existing origins and bind new origins directly to the pushed develop commit
 *   - Lease the exact release head and never write main, develop or tags
 *   - Continue preparation in the same run without relying on token-created events
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {diagnoseCli} from './release-completion-diagnostics.mjs';
import {resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
import {api,command,output} from './release-promotion.mjs';
import {originPath,validateOriginRecord,verifyPredecessor,verifyPredecessorLineage,verifyReleaseOrigin,
    releaseStableMain} from './release-origin.mjs';
import {isAncestor,matchingBranchSha} from './release-reconciliation.mjs';
import {beginReleaseActor} from './begin-release.mjs';

/** Recursive JSON transport values narrowed by the origin and predecessor validators.
 * @typedef {import('./release-promotion.mjs').JsonValue} InitializationJson
 */

/** Initialize a pushed release or reuse its origin for maintainer note continuation.
 * @param {{version:string,selected:string,initialSource?:string,beginRun?:string,beginAttempt?:string}} request Branch/event commit plus optional frozen source and authenticated Begin Release attempt.
 * @param {string} repository Exact owner/repository identity.
 * @param {import('./release-origin.mjs').PredecessorAdapters & {api?:function(string,string=,(InitializationJson|null)=):InitializationJson,context?:Record<string,string|undefined>}} adapters Optional isolated API, literal command, event and fully bound predecessor/archive readers.
 * @returns {{state:string,branch:string,origin_sha:string,candidate_sha:string,selected_develop_sha:string,previous_stable_sha:string}} Immutable origin and current preparation checkout; only authenticated Begin Release dispatch may initialize a new origin.
 */
export function startNewRelease(request,repository,adapters={}) {
    const call=adapters.api ?? api;
    const git=adapters.git ?? command;
    const context=adapters.context ?? process.env;
    const path=originPath(request.version);
    const branch='release/v_'+request.version;
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository) || !/^[a-f0-9]{40}$/.test(request.selected)
        || !['push','workflow_dispatch'].includes(context.GITHUB_EVENT_NAME) || context.GITHUB_REF!=='refs/heads/'+branch
        || context.GITHUB_SHA!==request.selected) throw new Error('BLOCKED exact release push identity required.');
    const beginning=Boolean(request.initialSource || request.beginRun || request.beginAttempt);
    if (beginning && (!/^[a-f0-9]{40}$/.test(request.initialSource ?? '')
        || !request.beginRun || !request.beginAttempt)) throw new Error('BLOCKED incomplete Begin Release source binding.');
    const actor=beginning ? beginReleaseActor({version:request.version,runId:request.beginRun,attempt:request.beginAttempt},repository,call,context)
        : context.GITHUB_ACTOR ?? '';
    const permission=call('repos/'+repository+'/collaborators/'+encodeURIComponent(actor)+'/permission');
    if (!['admin','maintain'].includes(permission?.permission)) throw new Error('BLOCKED release push requires a maintainer.');
    const absent=()=>{
        const tags=call('repos/'+repository+'/git/matching-refs/tags/v_'+request.version);
        if (!Array.isArray(tags)) throw new Error('BLOCKED target tag inventory unavailable.');
        return !tags.some(ref=>ref.ref==='refs/tags/v_'+request.version);
    };
    if (!absent()) throw new Error('BLOCKED immutable target tag already exists.');
    const head=matchingBranchSha(call,repository,branch);
    if (!head) throw new Error('BLOCKED pushed release branch is missing.');
    git('git',['fetch','origin','refs/heads/'+branch]);
    if (git('git',['ls-tree',head,'--',path])) {
        const stored=JSON.parse(git('git',['show',head+':'+path]));
        if (beginning && request.initialSource!==stored.selected_develop_sha) throw new Error('BLOCKED Begin Release source differs from immutable origin.');
        const checked=verifyReleaseOrigin(stored,request.version,head,repository,
            {...adapters,trustDevelop:adapters.trustDevelop===true || process.env.PHP_GALLERY_RELEASE_TRUST_DEVELOP==='1'});
        // A rerun may reuse O/Q after its original event D0; an unrelated writer is stale.
        if (head!==request.selected && request.selected!==stored.selected_develop_sha) {
            throw new Error('BLOCKED release branch advanced beyond this event.');
        }
        return {state:'REUSED_IMMUTABLE_ORIGIN',branch,origin_sha:checked.origin_commit_sha,candidate_sha:head,
            selected_develop_sha:stored.selected_develop_sha,previous_stable_sha:stored.previous_stable_sha};
    }
    if (context.GITHUB_EVENT_NAME!=='push' && !(beginning && request.initialSource===request.selected)) {
        throw new Error('BLOCKED note continuation requires an existing immutable release origin.');
    }
    if (head!==request.selected) throw new Error('BLOCKED release branch advanced before initialization.');
    const main=call('repos/'+repository+'/git/ref/heads/main').object?.sha;
    const develop=call('repos/'+repository+'/git/ref/heads/develop').object?.sha;
    // Select the exact stable identity, never releases/latest or an unverified ancestral git describe.
    const tags=JSON.parse(git('gh',['api','repos/'+repository+'/git/matching-refs/tags/v_','--paginate','--slurp'])).flat();
    const stableTags=tags.filter(ref=>/^refs\/tags\/v_(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*))?$/.test(ref.ref))
        .map(ref=>({tag:ref.ref.slice('refs/tags/'.length),sha:git('git',['rev-parse',ref.ref+'^{commit}'])}));
    const stable=releaseStableMain(request.version,main,repository,{...adapters,stableTags});
    const matching=stableTags.filter(tag=>tag.sha===stable);
    if (matching.length!==1) throw new Error('BLOCKED current main must have one unambiguous stable tag.');
    const predecessor=verifyPredecessor(call,repository,matching[0].tag,adapters);
    if (!isAncestor(call,repository,request.selected,develop)) throw new Error('BLOCKED pushed source is not retained on develop.');
    // New releases trust protected develop; historical readers retain their original reconciliation protocol.
    if (!(adapters.trustDevelop===true || process.env.PHP_GALLERY_RELEASE_TRUST_DEVELOP==='1')) {
        verifyPredecessorLineage(call,repository,predecessor,request.selected,adapters);
    }
    const supplement='.github/release-predecessors/v_'+request.version+'.json';
    if (git('git',['ls-tree',request.selected,'--',path,supplement])) throw new Error('BLOCKED origin paths already exist.');
    const record={schema_version:1,version:request.version,release_branch:branch,selected_develop_sha:request.selected,
        initial_main_sha:main,previous_stable_tag:predecessor.previous_stable_tag,previous_stable_sha:predecessor.previous_stable_sha};
    validateOriginRecord(record,request.version);
    const source=call('repos/'+repository+'/git/commits/'+request.selected);
    if (source.sha!==request.selected || !/^[a-f0-9]{40}$/.test(source.tree?.sha ?? '')) throw new Error('BLOCKED source tree unavailable.');
    const entries=[];
    for (const [file,value] of [[path,record],[supplement,predecessor]]) {
        const blob=call('repos/'+repository+'/git/blobs','POST',{content:JSON.stringify(value,null,2)+'\n',encoding:'utf-8'});
        entries.push({path:file,mode:'100644',type:'blob',sha:blob.sha});
    }
    const tree=call('repos/'+repository+'/git/trees','POST',{base_tree:source.tree.sha,tree:entries});
    const commit=call('repos/'+repository+'/git/commits','POST',{message:'Initialize immutable origin for v_'+request.version,tree:tree.sha,parents:[request.selected]});
    if (!/^[a-f0-9]{40}$/.test(commit.sha ?? '') || commit.parents?.length!==1
        || commit.parents[0].sha!==request.selected) throw new Error('BLOCKED origin lost its exact single parent.');
    if (matchingBranchSha(call,repository,branch)!==head || !absent()
        || call('repos/'+repository+'/git/ref/heads/main').object?.sha!==main
        || call('repos/'+repository+'/git/ref/heads/develop').object?.sha!==develop
        || JSON.stringify(verifyPredecessor(call,repository,predecessor.previous_stable_tag,adapters))!==JSON.stringify(predecessor)) {
        throw new Error('BLOCKED initialization refs raced; created objects remain unattached.');
    }
    git('git',['fetch','origin',commit.sha]);
    // A normal push rejects non-ancestral concurrent writers; no force or protected ref is used.
    git('git',['push','origin',commit.sha+':refs/heads/'+branch]);
    // Successful normal Git push is the publication acknowledgement. A cached REST ref is not a second lease.
    // Preparation's final publisher still rechecks the exact live branch before any later write.
    return {state:'INITIALIZED',branch,origin_sha:commit.sha,candidate_sha:commit.sha,
        selected_develop_sha:request.selected,previous_stable_sha:predecessor.previous_stable_sha};
}

/** Initialize the pushed branch and emit the checkout for the same preparation run.
 * @returns {void} Writes only the release origin commit and workflow output; never dispatches or publishes.
 */
export function main() {
    const version=(process.env.GITHUB_REF_NAME ?? '').slice('release/v_'.length);
    const result=startNewRelease({version,selected:process.env.GITHUB_SHA ?? '',
        initialSource:process.env.BEGIN_SOURCE_SHA || undefined,beginRun:process.env.BEGIN_RELEASE_RUN_ID || undefined,
        beginAttempt:process.env.BEGIN_RELEASE_RUN_ATTEMPT || undefined},process.env.GITHUB_REPOSITORY ?? '');
    command('git',['checkout','--detach',result.candidate_sha]);
    output('GITHUB_OUTPUT','candidate_sha='+result.candidate_sha);
    output('GITHUB_STEP_SUMMARY',JSON.stringify(result,null,2));
}
if (process.argv[1] && import.meta.url===pathToFileURL(resolve(process.argv[1])).href) {
    diagnoseCli('release-initialization');
    try {main();} catch (error) {process.stderr.write(error.message+'\n');process.exitCode=1;}
}
