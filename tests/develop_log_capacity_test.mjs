/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/develop_log_capacity_test.mjs
 * Module Type: Regression Test
 * Purpose: Bind trusted capacity reuse and publication verification to immutable Git evidence.
 * Responsibilities:
 *   - Exercise actual Git name-status parsing for renames, deletions and generated metadata
 *   - Prove unrelated changes never dispatch or call hosted APIs in qualify or verify modes
 *   - Prove owner-specific sibling-tree equivalence, preserved source/attempt provenance and exact revalidation
 *   - Reject unresolved inputs, forged receipts, runtime mismatches and synthetic report identity/digest errors
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {cpSync,mkdtempSync,mkdirSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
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
import {logCapacityPolicy} from '../.github/scripts/log-capacity-policy.mjs';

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

/** Execute one Git command in an isolated immutable sibling-tree fixture.
 * @param {string} root Disposable fixture repository.
 * @param {string[]} args Git command arguments.
 * @returns {string} Complete UTF-8 output from a successful Git command.
 */
function fixtureGit(root,args) {
    const result=spawnSync('git',args,{cwd:root,encoding:'utf8',maxBuffer:32*1024*1024});
    if (result.status!==0) throw new Error(`Fixture Git command failed: ${args.join(' ')}\n${result.stderr}`);
    return result.stdout;
}

/** Path replacements or source transforms for one immutable sibling commit.
 * @typedef {Record<string,string|((prior:string)=>string)>} SiblingEdits
 */
/** Create a sibling candidate with exact file bytes and a direct frozen parent.
 * @param {string} root Disposable fixture repository.
 * @param {string} parent Frozen develop fixture commit.
 * @param {string} label Fixture candidate description.
 * @param {SiblingEdits} edits Files changed from the parent.
 * @returns {string} Full immutable candidate commit SHA.
 */
function siblingCommit(root,parent,label,edits) {
    fixtureGit(root,['reset','--hard',parent]);
    for (const [path,change] of Object.entries(edits)) {
        const target=join(root,path);
        let prior='';
        try { prior=readFileSync(target,'utf8'); } catch { /* An immutable candidate may add a new graph input. */ }
        mkdirSync(join(target,'..'),{recursive:true});
        writeFileSync(target,typeof change==='function'?change(prior):change);
    }
    fixtureGit(root,['add','-A']);
    if (Object.hasOwn(edits,'.gitignore')) fixtureGit(root,['add','-f','--','.gitignore']);
    fixtureGit(root,['-c','user.name=Capacity Fixture','-c','user.email=fixture@example.invalid',
        'commit','-m',label]);
    return fixtureGit(root,['rev-parse','HEAD']).trim();
}

/** Seed a compact immutable Git tree with complete owner and policy inputs.
 * @param {string} root Disposable fixture repository.
 * @returns {void} Creates the reviewed capacity graph and qualification closure.
 */
function seedSiblingFixture(root) {
    const repositoryRoot=fileURLToPath(new URL('../',import.meta.url));
    const write=(path,bytes)=>{
        const target=join(root,path);
        mkdirSync(join(target,'..'),{recursive:true});
        writeFileSync(target,bytes);
    };
    mkdirSync(root,{recursive:true});
    fixtureGit(root,['init','--quiet']);
    cpSync(join(repositoryRoot,'.github','scripts'),join(root,'.github','scripts'),{recursive:true});
    for (const path of ['.github/workflows/gallery-workflows.yml',
        '.github/workflows/develop-integration.yml']) {
        write(path,readFileSync(join(repositoryRoot,path)));
    }
    for (const path of ['scripts/gallery_workflow_ci.php','scripts/audit.php',
        'scripts/audit_php_registry.php']) write(path,'<?php\n');
    for (const path of ['scripts/prepare_candidate.php','scripts/runtime_plan_baseline.json',
        'scripts/runtime_plan_metrics.php','scripts/audit_route_probe_registry.php',
        'scripts/cli_guard.php','scripts/generate_runtime_modules.php',
        'scripts/runtime_dependencies.php','scripts/runtime_dynamic_dependencies.php',
        'scripts/runtime_module_roots.php']) {
        write(path,readFileSync(join(repositoryRoot,path),'utf8'));
    }
    write('scripts/audit_registry.php',`<?php
return [
    'log_capacity_tests' => [
        'log-archive-capacity' => ['test' => 'admin_log_archive_scheduler_database_test.php', 'owner' => 'archive'],
        'log-export-capacity' => ['test' => 'admin_log_export_job_load_test.php', 'owner' => 'export'],
    ],
    'node_tests' => ['gallery_publication_local_time_test.mjs' => []],
    'website_tests' => [],
];
`);

    const archiveInput='app/services/admin_log_archive_retention.php';
    const exportInput='app/services/admin_log_export_jobs.php';
    const sharedRuntime=[
        'app/bootstrap.php','app/early_runtime.php','app/runtime/autoload.php',
        'app/runtime/bridge.php','app/runtime/Kernel.php','app/runtime/ModuleLoader.php',
        'app/runtime/Request.php','app/runtime/RouteDefinition.php',
        'app/runtime/RouteRegistry.php','app/runtime/Router.php',
    ];
    const runtimeFiles=[...sharedRuntime,archiveInput,exportInput];
    const phpPlan=`<?php
declare(strict_types=1);
return array (
  'schema_version' => 2,
  'route_modules' => array (
    'admin_log_archive_maintenance' => 'archive-maintenance-work',
    'admin_log_export' => 'admin-log-export',
  ),
  'file_order' => array (${runtimeFiles.map(path=>`'${path}'`).join(', ')}),
  'modules' => array (
    'archive-maintenance-work' => array ('depends' => array (), 'files' => array ('${archiveInput}')),
    'archive-request-trigger' => array ('depends' => array (), 'files' => array ()),
    'site-maintenance-work' => array ('depends' => array (), 'files' => array ()),
    'request-maintenance' => array ('depends' => array (), 'files' => array ()),
    'domain-admin-logs' => array ('depends' => array ('admin-log-export'), 'files' => array ()),
    'admin-log-export' => array ('depends' => array (), 'files' => array ('${exportInput}')),
  ),
);
`;
    write('app/runtime/modules.php',phpPlan);
    for (const path of sharedRuntime) write(path,'<?php\n');
    write(archiveInput,'<?php\n');
    write(exportInput,'<?php\n');
    write('tests/admin_log_archive_scheduler_database_test.php',
        "<?php\nrequire_once __DIR__ . '/support/archive_capacity_fixture.php';\n");
    write('tests/admin_log_export_job_load_test.php',
        "<?php\nrequire_once __DIR__ . '/support/export_capacity_fixture.php';\n");
    write('tests/support/gallery_workflow_fixture.php',`<?php
final class CapacityIgnoreFixture
{
    private function copyApplication(): void
    {
        foreach (['app', 'public', 'database'] as $subdirectory) {
            unset($subdirectory);
        }
    }
}
`);
    write('tests/support/archive_capacity_fixture.php','<?php\n');
    write('tests/support/export_capacity_fixture.php','<?php\n');
    write('tests/gallery_publication_local_time_test.mjs','// Ordinary registered Node test fixture.\n');
    fixtureGit(root,['add','-A']);
    fixtureGit(root,['-c','user.name=Capacity Fixture','-c','user.email=fixture@example.invalid',
        'commit','-m','small complete capacity input graph']);
}

/** Compute the ZIP checksum for one complete fixture entry.
 * @param {Buffer} bytes Uncompressed entry bytes.
 * @returns {number} Unsigned CRC-32 value.
 */
function fixtureCrc32(bytes) {
    let crc=0xffffffff;
    for (const byte of bytes) {
        crc^=byte;
        for (let bit=0;bit<8;bit++) crc=(crc>>>1)^((crc&1)?0xedb88320:0);
    }
    return (crc^0xffffffff)>>>0;
}

/** Build a minimal stored ZIP with exactly the named report evidence entries.
 * @param {Map<string,Buffer>} entries Complete archive entry map.
 * @returns {Buffer} Complete single-disk ZIP bytes suitable for provider verification.
 */
function fixtureZip(entries) {
    const local=[],central=[];
    let offset=0;
    for (const [name,bytes] of entries) {
        const filename=Buffer.from(name,'utf8'),crc=fixtureCrc32(bytes);
        const header=Buffer.alloc(30);
        header.writeUInt32LE(0x04034b50,0);header.writeUInt16LE(20,4);
        header.writeUInt16LE(0,6);header.writeUInt16LE(0,8);
        header.writeUInt32LE(crc,14);header.writeUInt32LE(bytes.length,18);
        header.writeUInt32LE(bytes.length,22);header.writeUInt16LE(filename.length,26);
        local.push(header,filename,bytes);
        const row=Buffer.alloc(46);
        row.writeUInt32LE(0x02014b50,0);row.writeUInt16LE(20,4);row.writeUInt16LE(20,6);
        row.writeUInt16LE(0,8);row.writeUInt16LE(0,10);row.writeUInt32LE(crc,16);
        row.writeUInt32LE(bytes.length,20);row.writeUInt32LE(bytes.length,24);
        row.writeUInt16LE(filename.length,28);row.writeUInt32LE(offset,42);
        central.push(row,filename);
        offset+=header.length+filename.length+bytes.length;
    }
    const directory=Buffer.concat(central),end=Buffer.alloc(22);
    end.writeUInt32LE(0x06054b50,0);end.writeUInt16LE(entries.size,8);
    end.writeUInt16LE(entries.size,10);end.writeUInt32LE(directory.length,12);
    end.writeUInt32LE(offset,16);
    return Buffer.concat([...local,directory,end]);
}

/** Build the complete three-engine artifact lane for one capacity owner.
 * @param {'archive'|'export'} owner Isolated capacity workload.
 * @param {string} source Exact workflow candidate SHA.
 * @param {string} base Frozen develop parent SHA.
 * @param {number} runId Immutable provider workflow run ID.
 * @param {string} branch Exact source branch name.
 * @returns {{run:Record<string,unknown>,jobs:Record<string,unknown>[],artifacts:Record<string,unknown>[],archives:Map<number,{archive:Buffer,metadata:Record<string,unknown>}>}} Provider run, all engine jobs and independently hashed artifact ZIPs.
 */
function capacityFixtureEvidence(owner,source,base,runId,branch) {
    const policy=logCapacityPolicy();
    const taskId=owner==='archive'?'log-archive-capacity':'log-export-capacity';
    const test=owner==='archive'
        ?'admin_log_archive_scheduler_database_test.php':'admin_log_export_job_load_test.php';
    const run={id:runId,run_attempt:1,path:'.github/workflows/gallery-workflows.yml',
        event:'workflow_dispatch',repository:{full_name:'owner/gallery'},
        head_repository:{full_name:'owner/gallery'},actor:{login:'owner'},triggering_actor:{login:'owner'},
        head_branch:branch,head_sha:source,status:'completed',conclusion:'success',
        display_title:`Log capacity ${owner} ${source}`,
        created_at:'2026-12-10T12:00:00Z'};
    const jobs=policy.engines.map((engine,index)=>({
        id:runId*10+index,run_id:run.id,run_attempt:run.run_attempt,head_sha:source,
        name:`Log capacity ${owner} / ${engine.replaceAll(':','-').replaceAll('.','-')}`,
        workflow_name:run.display_title,status:'completed',conclusion:'success',
        started_at:'2026-12-10T12:01:00Z',completed_at:'2026-12-10T12:05:00Z',
    }));
    const archives=new Map();
    const artifacts=policy.engines.map((engine,index)=>{
        const slug=engine.replaceAll(':','-').replaceAll('.','-');
        const reportObject={status:'PASS',source:{head_sha:source,
            comparison_base:base,requested_base:base,worktree_dirty:false},
        environment:[
            {component:'PHP',status:'PASS',value:'8.5.13 (/usr/bin/php8.5)'},
            {component:'PHP GD',status:'PASS',value:'loaded'},
            {component:'pdo_mysql',status:'PASS',value:'loaded'},
        ],tasks:[{id:taskId,status:'PASS',counts:{
            passed:1,failed:0,skipped:0,blocked:0,total:1,
        },details:{tests:[{name:test,status:'PASS',exit_code:0,timed_out:false,
            metrics:{verified_capacity_rows:200000}}],execution_inventory:[{
                test,classification:'capacity',arguments:['--capacity'],workload:200000,
            }]}}]};
        const report=Buffer.from(JSON.stringify(reportObject));
        const attested=Buffer.from(JSON.stringify({schema_version:2,owner,engine,
            source_sha:source,base_sha:base,workflow_run:String(run.id),
            workflow_attempt:String(run.run_attempt),workflow_sha:source,workload:200000,
            status:'PASS',environment:{image_os:'ubuntu24',image_version:'20261201.1.1',arch:'X64',
                engine_digest:'sha256:'+'a'.repeat(64)},
            report_sha256:createHash('sha256').update(report).digest('hex')}));
        const archive=fixtureZip(new Map([['latest.json',report],
            ['log-capacity-attestation.json',attested]]));
        const id=runId*100+index,digest='sha256:'+createHash('sha256').update(archive).digest('hex');
        const metadata={id,name:`log-capacity-${owner}-${slug}`,expired:false,digest,
            size_in_bytes:archive.length,workflow_run:{id:run.id},
            created_at:'2026-12-10T12:02:00Z'};
        archives.set(id,{archive,metadata});
        return metadata;
    });
    return {run,jobs,artifacts,archives};
}

/** Expose a complete retained or newly dispatched provider run through the hosted transport contract.
 * @param {{run:Record<string,unknown>,jobs:Record<string,unknown>[],artifacts:Record<string,unknown>[],archives:Map<number,{archive:Buffer,metadata:Record<string,unknown>}>}} evidence Complete immutable owner/engine evidence.
 * @param {string} base Frozen develop SHA exposed through the provider refs.
 * @param {string} branch Exact source branch leased before dispatch.
 * @param {boolean} visible Whether the provider lists the run before the POST.
 * @param {string} sourceRef Current source-branch SHA, which may be newer than retained evidence.
 * @returns {{api:function(string):unknown,dispatch:function(string,object):void,download:function(string,number):Buffer,wallTime:function():number,requests:object[],refReads:object[],showRun:function():void}} Hosted transport and captured POSTs.
 */
function capacityFixtureTransport(evidence,base,branch,visible=false,
    sourceRef=evidence.run.head_sha) {
    let runVisible=visible;
    let syntheticClock=0;
    const requests=[],refReads=[];
    const api=path=>{
        if (path.startsWith('repos/owner/gallery/actions/workflows/gallery-workflows.yml/runs?')) {
            const rows=runVisible?[evidence.run]:[];
            return {total_count:rows.length,workflow_runs:rows};
        }
        if (path.endsWith('/git/ref/heads/develop')) {
            refReads.push({path,sha:base});return {object:{sha:base}};
        }
        if (path.includes('/git/ref/heads/')) {
            refReads.push({path,sha:sourceRef});
            return {object:{sha:sourceRef}};
        }
        if (path===`repos/owner/gallery/actions/runs/${evidence.run.id}`
            || path===`repos/owner/gallery/actions/runs/${evidence.run.id}/attempts/1`) {
            return evidence.run;
        }
        if (path.startsWith(`repos/owner/gallery/actions/runs/${evidence.run.id}/attempts/1/jobs?`)) {
            return {total_count:evidence.jobs.length,jobs:evidence.jobs};
        }
        if (path.startsWith(`repos/owner/gallery/actions/runs/${evidence.run.id}/artifacts?`)) {
            return {total_count:evidence.artifacts.length,artifacts:evidence.artifacts};
        }
        const artifact=path.match(/^repos\/owner\/gallery\/actions\/artifacts\/(\d+)$/);
        if (artifact) return evidence.archives.get(Number(artifact[1]))?.metadata;
        throw new Error('Unexpected immutable capacity fixture API read: '+path);
    };
    return {api,
        dispatch:(path,payload)=>{
            requests.push({path,payload});
            runVisible=true;
        },
        download:(_repository,id)=>evidence.archives.get(id).archive,
        wallTime:()=>Date.parse('2026-12-11T00:00:00Z'),
        now:()=>{syntheticClock+=100_000;return syntheticClock;},
        pause:()=>Promise.resolve(),requests,refReads,
        showRun:()=>{runVisible=true;},branch};
}

const repositoryRoot=fileURLToPath(new URL('../',import.meta.url));
const siblingRoot=mkdtempSync(join(tmpdir(),'gallery-capacity-siblings-'));
const originalWorkingDirectory=process.cwd();
try {
    seedSiblingFixture(siblingRoot);
    process.chdir(siblingRoot);
    const siblingBase=fixtureGit(siblingRoot,['rev-parse','HEAD']).trim();
    const harmlessIgnore=siblingCommit(siblingRoot,siblingBase,'unrelated local ignore anchor',{
        '.gitignore':'/unrelated-local-output/\n',
    });
    const ignoreExecute=(program,args)=>fixtureGit(siblingRoot,args);
    assert.deepEqual(readCapacityImpact(siblingBase,harmlessIgnore,ignoreExecute).owners,[],
        'A local ignore anchor outside source, test and policy inventory is unrelated.');
    const testTreeIgnore=siblingCommit(siblingRoot,siblingBase,'hide capacity test discovery',{
        '.gitignore':'/tests/new_capacity_test.php\n',
    });
    assert.deepEqual(readCapacityImpact(siblingBase,testTreeIgnore,ignoreExecute).owners,
        ['archive','export'],
        'A test-tree ignore rule can hide central workload discovery and fails closed.');
    const wildcardIgnore=siblingCommit(siblingRoot,siblingBase,'ambiguous global ignore rule',{
        '.gitignore':'*\n',
    });
    assert.deepEqual(readCapacityImpact(siblingBase,wildcardIgnore,ignoreExecute).owners,
        ['archive','export'],
        'An ambiguous global ignore rule conservatively requires both workload owners.');
    const archiveInput='app/services/admin_log_archive_retention.php';
    const archiveEvidence=prior=>prior+'\n// immutable archive capacity input fixture\n';
    const retainedSource=siblingCommit(siblingRoot,siblingBase,'archive workload candidate',{
        [archiveInput]:archiveEvidence,
    });
    const repairedSource=siblingCommit(siblingRoot,siblingBase,'ordinary regression repair',{
        [archiveInput]:archiveEvidence,
        'tests/gallery_publication_local_time_test.mjs':prior=>prior+'\n// unrelated ordinary test repair\n',
    });
    assert.notEqual(retainedSource,repairedSource,
        'The retained original capacity run SHA and repaired target SHA are distinct sibling commits.');
    for (const sha of [retainedSource,repairedSource]) {
        assert.equal(fixtureGit(siblingRoot,['rev-parse',`${sha}^`]).trim(),siblingBase,
            'Retained evidence source and repaired candidate are direct siblings of the frozen base.');
    }

    const retainedEvidence=capacityFixtureEvidence('archive',retainedSource,siblingBase,
        490001,'feature/490-capacity-reuse-fixture');
    const retainedTransport=capacityFixtureTransport(retainedEvidence,siblingBase,
        retainedEvidence.run.head_branch,true,repairedSource);
    const retainedRun=retainedEvidence.run;
    const reusedReceipt=await qualifyLogCapacity({REPOSITORY:'owner/gallery',
        SOURCE_BRANCH:retainedRun.head_branch,CANDIDATE_SHA:repairedSource,DEVELOP_SHA:siblingBase,
        CAPACITY_RUNTIME_PHP:'8.5.13',ImageOS:'ubuntu24',ImageVersion:'20261201.1.1',RUNNER_ARCH:'X64'},
    retainedTransport);
    assert.deepEqual(reusedReceipt.owners,['archive'],
        'The complete synthetic graph resolves the archive owner independently.');
    assert.equal(reusedReceipt.results[0].decision,'applicable_reused');
    assert.equal(reusedReceipt.results[0].method,'retained');
    assert.equal(reusedReceipt.results[0].origin.candidate_sha,retainedSource,
        'The receipt acknowledges the original tested source SHA instead of rewriting it as the target SHA.');
    assert.equal(reusedReceipt.results[0].origin.workflow_run,'490001');
    assert.equal(reusedReceipt.results[0].origin.workflow_attempt,'1');
    assert.match(reusedReceipt.results[0].equivalence.retained,/^sha256:[a-f0-9]{64}$/);
    assert.equal(reusedReceipt.results[0].equivalence.retained,reusedReceipt.results[0].equivalence.target);
    assert.deepEqual(reusedReceipt.runtime,{php:'8.5.13',image_os:'ubuntu24',
        image_version:'20261201.1.1',arch:'X64'});
    const publishedReceipt=await verifyLogCapacity({REPOSITORY:'owner/gallery',
        SOURCE_BRANCH:retainedRun.head_branch,CANDIDATE_SHA:repairedSource,DEVELOP_SHA:siblingBase,
        LAST_CAPACITY_REPORT:JSON.stringify(reusedReceipt),CAPACITY_RUNTIME_PHP:'8.5.13',
        ImageOS:'ubuntu24',ImageVersion:'20261201.1.1',RUNNER_ARCH:'X64'},retainedTransport);
    assert.deepEqual(publishedReceipt,reusedReceipt,
        'Publication read-only verification reauthenticates original run, attempt, artifacts and target binding.');

    const changedArchive=siblingCommit(siblingRoot,siblingBase,'changed archive workload',{
        [archiveInput]:prior=>prior+'\n// changed archive workload assertion\n',
        'tests/gallery_publication_local_time_test.mjs':prior=>prior+'\n// unrelated ordinary test repair\n',
    });
    assert.equal(fixtureGit(siblingRoot,['rev-parse',`${changedArchive}^`]).trim(),siblingBase,
        'The changed workload control is a direct sibling of the same frozen base.');
    const archiveInvalidation=readEquivalentCapacityInputs(siblingBase,repairedSource,changedArchive);
    assert.equal(archiveInvalidation.archive.equivalent,false,
        'Changing an archive owner input invalidates only the archive fingerprint: '
            +JSON.stringify(archiveInvalidation.archive));
    assert.equal(archiveInvalidation.export.equivalent,true);
    assert.ok(archiveInvalidation.archive.reasons.length>0);

    const freshCandidates={
        archive:siblingCommit(siblingRoot,siblingBase,'fresh archive owner change',{
            'tests/admin_log_archive_scheduler_database_test.php':prior=>prior
                +'\n// immutable archive capacity workload change\n',
        }),
        export:siblingCommit(siblingRoot,siblingBase,'fresh export owner change',{
            'tests/admin_log_export_job_load_test.php':prior=>prior
                +'\n// immutable export capacity workload change\n',
        }),
    };
    for (const [index,owner] of ['archive','export'].entries()) {
        const candidate=freshCandidates[owner],branch=`feature/490-${owner}-dispatch-fixture`;
        const provider=capacityFixtureEvidence(owner,candidate,siblingBase,490010+index,branch);
        const transport=capacityFixtureTransport(provider,siblingBase,branch);
        let freshReceipt;
        try {
            freshReceipt=await qualifyLogCapacity({REPOSITORY:'owner/gallery',
                SOURCE_BRANCH:branch,CANDIDATE_SHA:candidate,DEVELOP_SHA:siblingBase,
                CAPACITY_RUNTIME_PHP:'8.5.13',ImageOS:'ubuntu24',ImageVersion:'20261201.1.1',
                RUNNER_ARCH:'X64'},transport);
        } catch (error) {
            throw new Error(String(error?.message ?? error)+'; refs '+JSON.stringify(transport.refReads));
        }
        assert.deepEqual(freshReceipt.owners,[owner],
            `The immutable ${owner} workload change selects only its owner.`);
        assert.equal(freshReceipt.results[0].decision,'applicable_fresh');
        assert.equal(freshReceipt.results[0].method,'dispatched');
        assert.equal(provider.jobs.length,logCapacityPolicy().engines.length,
            `The ${owner} workflow authenticates all three engine lanes.`);
        assert.equal(provider.artifacts.length,logCapacityPolicy().engines.length,
            `The ${owner} workflow authenticates one PASS artifact per engine.`);
        assert.equal(transport.requests.length,1,
            `The ${owner} workload produces exactly one hosted workflow dispatch.`);
        assert.deepEqual(transport.requests[0],{
            path:'repos/owner/gallery/actions/workflows/gallery-workflows.yml/dispatches',
            payload:{ref:branch,inputs:{log_capacity:owner,checkout_ref:candidate,
                source_base:siblingBase}},
        },`The ${owner} dispatch body binds its exact owner, candidate and frozen base.`);
    }

    assert.throws(()=>readEquivalentCapacityInputs('d'.repeat(40),retainedSource,repairedSource),/frozen develop/);
} finally {
    process.chdir(originalWorkingDirectory);
    rmSync(siblingRoot,{recursive:true,force:true});
}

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
registerBlob('scripts/audit_registry.php',readFileSync(new URL('../scripts/audit_registry.php',import.meta.url),'utf8'));
const immutableGit=(delta)=>(program,args)=>{
    if (args[0]==='diff') return delta;
    if (args[0]==='ls-tree') {
        if (args.includes('-r')) return [...immutableEntries.entries()]
            .map(([path,digest])=>`100644 blob ${digest}\t${path}\0`).join('');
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
assert.equal(qualified.runtime,null,'An unrelated receipt has no asserted runner environment.');
assert.deepEqual(qualified.owners,[]);
assert.deepEqual(qualified.impact.decisions,{archive:'not_applicable',export:'not_applicable'});
assert.equal(qualified.impact.capacity_jobs_dispatched,0);
assert.equal(qualified.impact.schema_version,2,'The v2 receipt binds owner input fingerprints.');
assert.match(qualified.impact.sha256,/^sha256:[a-f0-9]{64}$/,
    'The v2 receipt exposes a canonical SHA-256 impact seal.');
const verifiedUnrelated=await verifyLogCapacity({
    ...env,
    LAST_CAPACITY_REPORT:JSON.stringify(qualified),
},adapters);
assert.deepEqual(verifiedUnrelated,qualified);
await assert.rejects(verifyLogCapacity({...env,CAPACITY_EVIDENCE_RUN:'490001',
    LAST_CAPACITY_REPORT:JSON.stringify(qualified)},adapters),/BLOCKED capacity evidence was selected for an unrelated candidate/);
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
await expectVerifyBlocked(JSON.stringify({...qualified,impact:{...qualified.impact,
    sha256:'sha256:'+'0'.repeat(64)}}),
    'Forged owner-input impact seal must block publication verification.');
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
    environment:[
        {component:'PHP',status:'PASS',value:'8.5.13 (/usr/bin/php8.5)'},
        {component:'PHP GD',status:'PASS',value:'loaded'},
        {component:'pdo_mysql',status:'PASS',value:'loaded'},
    ],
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
    schema_version:2,owner:'archive',engine:'mysql:8.4',source_sha:candidate,base_sha:base,
    workflow_run:'490001',workflow_attempt:'1',workflow_sha:workflowSha,workload:200000,
    status:'PASS',environment:{image_os:'ubuntu24',image_version:'20261201.1.1',arch:'X64',
        engine_digest:'sha256:'+'a'.repeat(64)},
    report_sha256:createHash('sha256').update(reportBytes).digest('hex'),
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
const wrongRuntimeReport=Buffer.from(JSON.stringify({...reportObject,environment:[
    {component:'PHP',status:'PASS',value:'8.4.99 (/usr/bin/php)'},
    {component:'PHP GD',status:'PASS',value:'loaded'},
    {component:'pdo_mysql',status:'PASS',value:'loaded'},
]}));
assert.throws(()=>validateCapacityArtifact(new Map([
    ['latest.json',wrongRuntimeReport],
    ['log-capacity-attestation.json',Buffer.from(JSON.stringify({
        ...attestation,report_sha256:createHash('sha256').update(wrongRuntimeReport).digest('hex'),
    }))],
]),expected),/BLOCKED/,
'Authentically hashed reports still fail when their observed PHP runtime is outside the owner contract.');
const wrongRunnerAttestation=Buffer.from(JSON.stringify({...attestation,
    environment:{...attestation.environment,image_os:'ubuntu22'},
}));
assert.throws(()=>validateCapacityArtifact(new Map([
    ['latest.json',reportBytes],['log-capacity-attestation.json',wrongRunnerAttestation],
]),expected),/BLOCKED/,
'A self-consistent artifact cannot attest a different runner image for capacity evidence.');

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
