/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/log_capacity_policy_test.mjs
 * Module Type: Regression Test
 * Purpose: Keep protected archive/export capacity evidence selection fail closed.
 * Responsibilities:
 *   - Cover conservative immutable-path classification and trusted dependency additions
 *   - Require exact complete per-owner/per-engine 200000-row PASS evidence
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {mkdtempSync,mkdirSync,readFileSync,rmSync,writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {spawnSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {deriveRequiredCapacityOwners,verifyCapacityReports,logCapacityPolicy}
    from '../.github/scripts/log-capacity-policy.mjs';
import {deriveRuntimeCapacityImpact}
    from '../.github/scripts/log-capacity-dependencies.mjs';
import {readCapacityImpact,qualifyLogCapacity} from '../.github/scripts/develop-log-capacity.mjs';

const policy=logCapacityPolicy();
assert.deepEqual(policy.owners,['archive','export']);
assert.deepEqual(policy.engines,['mariadb:10.11','mariadb:11.4','mysql:8.4']);
assert.equal(policy.workload,200000);

assert.deepEqual(deriveRequiredCapacityOwners([
    'app/services/admin_log_archive_retention.php',
]).owners,['archive']);
assert.deepEqual(deriveRequiredCapacityOwners([
    'app/models/admin_log_export_jobs.php',
]).owners,['export']);
assert.deepEqual(deriveRequiredCapacityOwners([
    'app/services/admin_log_archives.php',
]).owners,['archive']);
assert.deepEqual(deriveRequiredCapacityOwners([
    'app/controllers/admin_logs.php',
]).owners,['archive','export']);

for (const path of [
    'app/runtime/modules.php',
    'app/services/unclassified_shared_service.php',
    'tests/admin_log_archive_retention_test.php',
    'database/migrations/202612090001_policy_change.php',
    '.github/workflows/develop-integration.yml',
    'scripts/audit.php',
]) {
    const selection=deriveRequiredCapacityOwners([path]);
    assert.deepEqual(selection.owners,['archive','export'],path);
}
assert.equal(deriveRequiredCapacityOwners([
    'app/services/unclassified_shared_service.php',
]).classification,'unknown');

assert.deepEqual(deriveRequiredCapacityOwners([
    {status:'R100',oldPath:'app/services/admin_log_archive_retention.php',
        newPath:'app/services/admin_log_export_jobs.php'},
]).owners,['archive','export']);
assert.deepEqual(deriveRequiredCapacityOwners([
    {status:'D',oldPath:'app/services/admin_log_export_jobs.php'},
]).owners,['export']);
assert.deepEqual(deriveRequiredCapacityOwners([
    {status:'A',newPath:'app/services/admin_log_archive_scheduler.php'},
]).owners,['archive']);

for (const path of [
    'docs/PRODUCTION_RELIABILITY.md',
    'PATCH_NOTES.md',
    'app/lang/cs.json',
    'app/lang/en.json',
    'public/assets/styles/site.css',
    'public/assets/js/gallery.mjs',
]) {
    const selection=deriveRequiredCapacityOwners([path]);
    assert.deepEqual(selection.owners,[],path);
    assert.equal(selection.classification,'unrelated',path);
}
assert.deepEqual(deriveRequiredCapacityOwners(['docs/readme.md'],{}).owners,['archive','export']);
assert.deepEqual(deriveRequiredCapacityOwners(['app/services/unknown.php'],new Map([
    ['app/services/unknown.php',['unexpected']],
])).owners,['archive','export']);
assert.equal(deriveRequiredCapacityOwners(['../outside.php']).classification,'unknown');
assert.deepEqual(deriveRequiredCapacityOwners([]).owners,['archive','export']);

const sourceSha='a'.repeat(40),baseSha='b'.repeat(40),workflowSha='c'.repeat(40),workflowRun=490001;
const changedPaths=['app/controllers/admin_logs.php'];
const reports=policy.owners.flatMap(owner=>policy.engines.map(engine=>({
    owner,engine,source_sha:sourceSha,base_sha:baseSha,workflow_run:workflowRun,
    workflow_sha:workflowSha,workload:200000,status:'PASS',
})));
const verify=overrides=>verifyCapacityReports({changedPaths,reports,sourceSha,baseSha,
    workflowRun,workflowSha,...overrides});
assert.deepEqual(verify(),{
    status:'verified',ok:true,requiredOwners:['archive','export'],missing:[],invalid:[],
});

const docsEvidence={changedPaths:['docs/PRODUCTION_RELIABILITY.md'],reports:[],
    sourceSha,baseSha,workflowRun,workflowSha,notApplicable:false};
assert.equal(verifyCapacityReports(docsEvidence).status,'not_applicable');
assert.equal(verifyCapacityReports({...docsEvidence,notApplicable:true}).status,'not_applicable',
    'No caller-supplied not-applicable assertion may determine selection.');
assert.equal(verifyCapacityReports({...docsEvidence,reports:[reports[0]]}).status,'invalid');
assert.equal(verifyCapacityReports({changedPaths:['app/services/admin_log_archive_jobs.php'],
    reports:[],sourceSha,baseSha,workflowRun,workflowSha,notApplicable:true}).status,'incomplete');

assert.equal(verify({reports:reports.slice(1)}).status,'incomplete');
assert.equal(verify({reports:[...reports,reports[0]]}).status,'invalid');
assert.equal(verify({reports:reports.map((row,index)=>index===0
    ? {...row,workflow_run:workflowRun+1} : row)}).status,'identity_mismatch');
assert.equal(verify({reports:reports.map((row,index)=>index===0
    ? {...row,workload:199999} : row)}).status,'invalid');
assert.equal(verify({reports:reports.map((row,index)=>index===0
    ? {...row,status:'FAIL'} : row)}).status,'failed');
assert.equal(verify({reports:reports.map((row,index)=>index===0
    ? {...row,status:'SKIP'} : row)}).status,'invalid');
assert.equal(verify({reports:[...reports,{...reports[0],engine:'mysql:8.0'}]}).status,'invalid');
assert.equal(verify({reports:reports.map((row,index)=>index===0
    ? {...row,source_sha:'not-a-sha'} : row)}).status,'identity_mismatch');
assert.equal(verify({reports:[{...reports[0],extra:'untrusted'},...reports.slice(1)]}).status,'invalid');
assert.equal(verify({workflowRun:0}).status,'malformed');
assert.equal(verify({sourceSha:'HEAD'}).status,'malformed');

/** Serialize small synthetic plans as the generated PHP var_export literal grammar.
 * @param {unknown} value Supported scalar, sequence or keyed record from a fixture.
 * @returns {string} PHP literal expression.
 */
function phpLiteral(value) {
    if (typeof value==='string') return "'"+value.replaceAll('\\','\\\\').replaceAll("'","\\'")+"'";
    if (typeof value==='number') return String(value);
    if (Array.isArray(value)) return 'array (\n'+value.map((item,index)=>`  ${index} => ${phpLiteral(item)},`).join('\n')+'\n)';
    if (value && typeof value==='object') return 'array (\n'+Object.entries(value)
        .map(([key,item])=>`  ${phpLiteral(key)} => ${phpLiteral(item)},`).join('\n')+'\n)';
    throw new TypeError('Unsupported synthetic PHP literal.');
}
const planSource=plan=>`<?php\n/** fixture plan */\ndeclare(strict_types=1);\nreturn ${phpLiteral(plan)};\n`;
const synthetic={schema_version:2,modules:{
    'shared-runtime':{depends:[],files:['app/services/shared_capacity.php','docs/plan.md','public/assets/site.css']},
    'archive-maintenance-work':{depends:['archive-only','shared-runtime'],files:['app/services/admin_log_archive_jobs.php']},
    'archive-request-trigger':{depends:[],files:['app/services/archive_admission.php']},
    'request-maintenance':{depends:[],files:[]},
    'site-maintenance-work':{depends:[],files:[]},
    'export-maintenance-work':{depends:['export-only','shared-runtime'],files:[]},
    'domain-admin-logs':{depends:['export-only','shared-runtime'],files:['app/controllers/admin_logs.php']},
    'domain-isolated':{depends:[],files:['app/views/isolated.php','app/views/now_shared.php']},
    'archive-only':{depends:[],files:['app/services/archive_capacity_policy.php']},
    'export-only':{depends:[],files:['app/services/admin_log_export_jobs.php']},
}};
const beforePlan=planSource(synthetic);
const afterPlan=planSource({...synthetic,modules:{...synthetic.modules,
    'archive-maintenance-work':{...synthetic.modules['archive-maintenance-work'],
        depends:['archive-only','shared-runtime','new-shared']},
    'domain-admin-logs':{...synthetic.modules['domain-admin-logs'],depends:['export-only','shared-runtime','new-shared']},
    'export-maintenance-work':{...synthetic.modules['export-maintenance-work'],
        depends:['export-only','shared-runtime','new-shared']},
    'new-shared':{depends:[],files:['app/services/new_shared_capacity.php','app/views/now_shared.php']},
}});
const graphOwners=(paths,modified=paths,prior=beforePlan,candidatePlan=afterPlan)=>
    deriveRequiredCapacityOwners(paths,deriveRuntimeCapacityImpact(prior,candidatePlan,paths,new Set(modified))).owners;
assert.deepEqual(graphOwners([
    'app/services/archive_capacity_policy.php',
]),['archive'],'Old archive closure keeps the reviewed isolated owner scope.');
const archiveAddedInput='app/services/new_archive_capacity_input.php';
const archiveReachablePlan=planSource({...synthetic,modules:{...synthetic.modules,
    'archive-request-trigger':{...synthetic.modules['archive-request-trigger'],
        files:[...synthetic.modules['archive-request-trigger'].files,archiveAddedInput]},
}});
assert.deepEqual(graphOwners([archiveAddedInput],[archiveAddedInput],beforePlan,archiveReachablePlan),
    ['archive'],'A newly reachable archive runtime input adds only the archive obligation.');
assert.deepEqual(graphOwners(['app/services/archive_admission.php']),['archive']);
assert.deepEqual(graphOwners([
    'app/services/admin_log_export_jobs.php',
]),['export'],'Export implementation remains on its isolated owner scope.');
assert.deepEqual(graphOwners([
    'app/services/shared_capacity.php','app/services/new_shared_capacity.php',
]),['archive','export'],'Shared operational dependencies in both closures require both owners.');
assert.deepEqual(graphOwners([
    'app/controllers/admin_logs.php',
]),['archive','export']);
assert.deepEqual(graphOwners([
    'docs/plan.md','public/assets/site.css','app/lang/cs.json',
]),['archive','export'],
    'A trusted workload dependency overrides inert extensions and requires each owner that reaches it.');
assert.deepEqual(deriveRequiredCapacityOwners([
    'docs/plan.md','public/assets/site.css','app/lang/cs.json',
]).owners,[],'Unreachable documentary and static paths retain the unrelated fallback.');
const archiveDocumentPlan=planSource({...synthetic,modules:{...synthetic.modules,
    'archive-only':{...synthetic.modules['archive-only'],files:[
        ...synthetic.modules['archive-only'].files,'docs/archive-capacity-fixture.md',
    ]},
}});
assert.deepEqual(graphOwners(['docs/archive-capacity-fixture.md'],
    ['docs/archive-capacity-fixture.md'],beforePlan,archiveDocumentPlan),['archive'],
    'A trusted archive fixture document is a workload input despite its inert extension.');
assert.deepEqual(graphOwners([
    'app/services/archive_capacity_policy.php','app/services/admin_log_export_jobs.php',
]),['archive','export'],'Rename callers provide both immutable old and new names.');
assert.deepEqual(graphOwners([
    'app/services/unknown_runtime.php',
]),['archive','export'],'Unknown runtime paths fail closed.');
assert.deepEqual(graphOwners(['app/views/isolated.php']),[]);
assert.deepEqual(graphOwners(['app/views/isolated.php'],[]),['archive','export']);
assert.deepEqual(graphOwners(['app/views/unregistered.php']),['archive','export']);
assert.deepEqual(graphOwners(['app/views/now_shared.php']),['archive','export']);
assert.throws(()=>deriveRuntimeCapacityImpact(beforePlan,planSource({
    schema_version:2,modules:{'archive-maintenance-work':{depends:[],files:[]}},
}),[],new Set()),/required runtime module is missing/);
assert.throws(()=>deriveRuntimeCapacityImpact(beforePlan+'file_put_contents("/tmp/should-not-run", "x");',afterPlan,[],new Set()),/malformed|unsupported|trailing/);
assert.throws(()=>deriveRuntimeCapacityImpact(beforePlan,afterPlan,['../escape.php'],new Set()),/paths are missing or malformed/);

/** Execute one Git command in a disposable, content-addressed fixture repository.
 * @param {string} root Temporary repository root.
 * @param {string} file Executable name.
 * @param {string[]} args Git command arguments.
 * @returns {string} UTF-8 output from a successful Git command.
 */
function fixtureGit(root,file,args) {
    const result=spawnSync(file,args,{cwd:root,encoding:'utf8',maxBuffer:16*1024*1024});
    if (result.status!==0) throw new Error(`Fixture Git command failed: ${args.join(' ')}\n${result.stderr}`);
    return result.stdout;
}

/** Read an immutable source file from the repository HEAD used by this test run.
 * @param {string} path Canonical repository-relative path.
 * @returns {string} Complete source blob from HEAD.
 */
function fixtureHeadBlob(path) {
    const repositoryRoot=fileURLToPath(new URL('../',import.meta.url));
    return fixtureGit(repositoryRoot,'git',['show',`HEAD:${path}`]);
}

/** Write one tracked fixture file, creating its parent directories.
 * @param {string} root Temporary repository root.
 * @param {string} path Canonical fixture path.
 * @param {string} bytes File contents.
 * @returns {void} The immutable tree input is staged by the caller.
 */
function fixtureWrite(root,path,bytes) {
    const target=join(root,path);
    mkdirSync(join(target,'..'),{recursive:true});
    writeFileSync(target,bytes);
}

/** File replacements and source transformations for one fixture commit.
 * @typedef {Record<string,string|function(string):string>} FixtureEdits
 */

/** Create one immutable child commit from the common fixture base.
 * @param {string} root Temporary Git repository.
 * @param {string} base Common immutable parent commit.
 * @param {string} label Scenario identity in the local fixture commit message.
 * @param {FixtureEdits} edits Path-to-content or content transform.
 * @param {string[]} deletions Paths removed by the scenario.
 * @returns {string} Full immutable child commit SHA.
 */
function fixtureCommit(root,base,label,edits={},deletions=[]) {
    fixtureGit(root,'git',['reset','--hard',base]);
    for (const [path,change] of Object.entries(edits)) {
        let prior='';
        try { prior=readFileSync(join(root,path),'utf8'); } catch { /* New path in an immutable addition or rename. */ }
        fixtureWrite(root,path,typeof change==='function' ? change(prior) : change);
    }
    for (const path of deletions) fixtureGit(root,'git',['rm','--',path]);
    fixtureGit(root,'git',['add','-A']);
    fixtureGit(root,'git',['-c','user.name=Capacity Fixture','-c','user.email=fixture@example.invalid',
        'commit','-m',label]);
    return fixtureGit(root,'git',['rev-parse','HEAD']).trim();
}

const impactRoot=mkdtempSync(join(tmpdir(),'gallery-capacity-impact-'));
try {
    fixtureGit(impactRoot,'git',['init','-q']);
    const fixturePaths=[
        'app/runtime/modules.php','app/bootstrap.php','app/bootstrap_full.php',
        'app/early_runtime.php','app/bootstrap/configuration.php','app/bootstrap/dispatch.php',
        'app/bootstrap/maintenance.php','app/bootstrap/request.php','app/bootstrap/routing.php',
        'app/bootstrap/session.php','app/bootstrap/viewer_identity_context.php','app/helpers_request.php',
        'app/release_file_policy.php','app/services/updates_path_safety.php',
        'app/services/updates_request.php','app/services/request_scheduler.php',
        'app/controllers/admin_cron.php','app/services/admin_log_archive_retention.php',
        'app/models/admin_log_export_jobs.php','app/services/admin_log_export_jobs.php','app/core-manifest.json',
        'tests/request_scheduler_test.php','tests/gallery_publication_local_time_test.mjs',
        'tests/admin_log_archive_scheduler_database_test.php','tests/admin_log_export_job_load_test.php',
        'tests/support/gallery_workflow_safety.php','tests/support/gallery_workflow_fixture.php',
        'scripts/audit_registry.php','app/views/picture_game.php','app/lang/en.php','app/lang/en.json',
        'public/assets/styles.css','docs/PRODUCTION_RELIABILITY.md',
    ];
    for (const path of fixturePaths) {
        let bytes=fixtureHeadBlob(path);
        if (path==='app/controllers/admin_cron.php') {
            // The immutable PR base predates #493; later checked-out candidates may already contain its arm.
            bytes=bytes.replace(/^\s*'log_exports' => url_for\('admin_logs'\),\r?\n/m,'');
        }
        fixtureWrite(impactRoot,path,bytes);
    }
    fixtureGit(impactRoot,'git',['add','-A']);
    fixtureGit(impactRoot,'git',['-c','user.name=Capacity Fixture','-c','user.email=fixture@example.invalid',
        'commit','-m','immutable capacity matrix base']);
    const fixtureBase=fixtureGit(impactRoot,'git',['rev-parse','HEAD']).trim();
    const fixtureExecute=(file,args)=>fixtureGit(impactRoot,file,args);
    const scenario=(label,edits={},deletions=[])=>{
        const candidate=fixtureCommit(impactRoot,fixtureBase,label,edits,deletions);
        const result=readCapacityImpact(fixtureBase,candidate,fixtureExecute);
        assert.equal(result.impact.base_sha,fixtureBase,label+' reports its immutable base');
        assert.equal(result.impact.candidate_sha,candidate,label+' reports its immutable candidate');
        assert.equal(result.impact.schema_version,2,label+' reports the impact schema version');
        assert.deepEqual(result.impact.required_owners,result.owners,label+' owner summary matches decision report');
        assert.deepEqual(result.impact.decisions,{
            archive:result.owners.includes('archive')?'required':'not_applicable',
            export:result.owners.includes('export')?'required':'not_applicable',
        },label+' explains the outcome independently for both owners');
        assert.ok(result.impact.changes.every(change=>typeof change.path==='string'
            && Array.isArray(change.statuses) && typeof change.classification==='string'
            && typeof change.reason==='string' && Array.isArray(change.evidence)),
        label+' records each changed path, classification, reason and dependency evidence');
        return result;
    };
    const bumpVersion=source=>source.replace(/const CMS_VERSION = '(\d+)\.(\d+)\.(\d+)';/,
        (_match,major,minor,patch)=>`const CMS_VERSION = '${major}.${minor}.${Number(patch)+1}';`);
    const bumpManifestVersion=source=>source.replace(/"version": "(\d+)\.(\d+)\.(\d+)"/,
        (_match,major,minor,patch)=>`"version": "${major}.${minor}.${Number(patch)+1}"`);
    const emptyCases=[
        ['CSS',{'public/assets/styles.css':prior=>prior+'\n/* harmless visual token */\n'}],
        ['JSON translation',{'app/lang/en.json':prior=>prior.replace(
            'WinApp can change gallery titles, descriptions, NSFW Guard and listing settings on this site.',
            'WinApp can change gallery titles, descriptions, NSFW Guard and site listing settings.')}],
        ['PHP catalog comment',{'app/lang/en.php':prior=>prior+'\n// Harmless translation catalog comment.\n'}],
        ['documentation',{'docs/PRODUCTION_RELIABILITY.md':prior=>prior+'\nCapacity selection documentation fixture.\n'}],
        ['CMS version only',{'app/bootstrap.php':bumpVersion}],
        ['verified release metadata',{'app/core-manifest.json':bumpManifestVersion}],
        ['isolated UI',{'app/views/picture_game.php':prior=>prior+'\n// isolated display assertion\n'}],
        ['ordinary regression assertion',{'tests/request_scheduler_test.php':prior=>prior+'\n// unrelated assertion\n'}],
        ['ordinary Node regression',{'tests/gallery_publication_local_time_test.mjs':prior=>prior+'\n// unrelated assertion\n'}],
        ['PR 493 navigation mapping',{'app/controllers/admin_cron.php':prior=>prior.replace(
            "        'attachments' => url_for('admin_maintenance_center'),\n",
            "        'attachments' => url_for('admin_maintenance_center'),\n        'log_exports' => url_for('admin_logs'),\n")}],
    ];
    for (const [label,edits] of emptyCases) {
        const result=scenario(label,edits);
        assert.deepEqual(result.owners,[],label+' does not require capacity work: '
            +JSON.stringify(result.impact.changes));
    }
    const dynamicArchiveBase=fixtureCommit(impactRoot,fixtureBase,
        'trusted base with unresolved archive include',{
            'tests/admin_log_archive_scheduler_database_test.php':prior=>prior
                +'\nrequire_once $dynamicCapacityFixture;\n',
        });
    const exportOnlyCandidate=fixtureCommit(impactRoot,dynamicArchiveBase,
        'only known export entrypoint changes',{
            'tests/admin_log_export_job_load_test.php':prior=>prior+'\n// export regression change\n',
        });
    const dynamicOwnerImpact=readCapacityImpact(dynamicArchiveBase,exportOnlyCandidate,fixtureExecute);
    assert.deepEqual(dynamicOwnerImpact.changedPaths,['tests/admin_log_export_job_load_test.php']);
    assert.deepEqual(dynamicOwnerImpact.owners,['archive','export'],
        'An unresolved dynamic dependency in archive ownership makes the other changed test ambiguous.');
    assert.ok(dynamicOwnerImpact.impact.unresolved_paths.length>0,
        'The report discloses the unresolved archive test dependency.');
    assert.deepEqual(scenario('registered view with executable statement',{
        'app/views/picture_game.php':prior=>prior+'\ncapacity_unreviewed_statement();\n',
    }).owners,['archive','export'],
    'A registered view with unmatched executable tokens is no longer treated as isolated presentation.');
    assert.deepEqual(scenario('PHP translation with executable statement',{
        'app/lang/en.php':prior=>prior+'\ntranslation_catalog_unreviewed_statement();\n',
    }).owners,['archive','export'],
    'Executable PHP added to a translation catalog is not treated as a text-only translation.');
    const navigationEdit=emptyCases.find(([label])=>label==='PR 493 navigation mapping')[1];
    const versionEdit=emptyCases.find(([label])=>label==='CMS version only')[1];
    const regressionEdit=emptyCases.find(([label])=>label==='ordinary regression assertion')[1];
    const docsEdit=emptyCases.find(([label])=>label==='documentation')[1];
    const metadataEdit=emptyCases.find(([label])=>label==='verified release metadata')[1];
    const fullUnrelatedDiff=scenario('complete PR 493 shape',{
        ...versionEdit,...navigationEdit,...regressionEdit,...docsEdit,...metadataEdit,
    });
    assert.deepEqual(fullUnrelatedDiff.owners,[],
        'The complete five-file PR 493 release, controller, regression, docs and metadata diff is unrelated.');
    assert.deepEqual(fullUnrelatedDiff.impact.decisions,
        {archive:'not_applicable',export:'not_applicable'});
    let unrelatedApiCalls=0,unrelatedDispatchCalls=0,fullImpactReport=null;
    const fullUnrelatedCandidate=fixtureGit(impactRoot,'git',['rev-parse','HEAD']).trim();
    const fullUnrelatedQualification=await qualifyLogCapacity({
        REPOSITORY:'owner/gallery',SOURCE_BRANCH:'feature/immutable-capacity-fixture',
        CANDIDATE_SHA:fullUnrelatedCandidate,DEVELOP_SHA:fixtureBase,
    },{
        execute:fixtureExecute,
        api:()=>{unrelatedApiCalls++;throw new Error('unrelated impact must not read hosted APIs');},
        dispatch:()=>{unrelatedDispatchCalls++;throw new Error('unrelated impact must not dispatch capacity workflows');},
        reportImpact:report=>{fullImpactReport=report;},
    });
    assert.equal(fullUnrelatedQualification.decision,'not_applicable');
    assert.equal(fullUnrelatedQualification.impact.capacity_jobs_dispatched,0);
    assert.equal(unrelatedApiCalls,0);
    assert.equal(unrelatedDispatchCalls,0);
    assert.deepEqual(fullImpactReport.analysis.decisions,
        {archive:'not_applicable',export:'not_applicable'});
    assert.ok(fullImpactReport.analysis.changes.length>=5,
        'The impact report explains each class in the composite diff.');
    assert.deepEqual(scenario('navigation plus routing change',{
        'app/controllers/admin_cron.php':prior=>navigationEdit['app/controllers/admin_cron.php'](prior)
            .replace("'updates' => url_for('admin_update'),",
                "'updates' => url_for('admin_logs'),"),
    }).owners,['archive','export'],
    'The navigation proof does not hide a second routing change in the controller.');
    assert.deepEqual(scenario('navigation plus authorization change',{
        'app/controllers/admin_cron.php':prior=>navigationEdit['app/controllers/admin_cron.php'](prior)
            .replace('    require_admin();\n    cms_runtime_kernel()',
                '    require_admin();\n    require_csrf_token();\n    cms_runtime_kernel()'),
    }).owners,['archive','export'],
    'The navigation proof does not hide an authorization change in the controller.');
    assert.deepEqual(scenario('different navigation target',{
        'app/controllers/admin_cron.php':prior=>navigationEdit['app/controllers/admin_cron.php'](prior)
            .replace("'log_exports' => url_for('admin_logs'),",
                "'log_exports' => url_for('admin_log_exports'),"),
    }).owners,[],
    'A single literal Admin navigation target remains a narrow presentation-only change.');
    assert.deepEqual(scenario('non-Admin navigation target',{
        'app/controllers/admin_cron.php':prior=>navigationEdit['app/controllers/admin_cron.php'](prior)
            .replace("'log_exports' => url_for('admin_logs'),",
                "'log_exports' => url_for('log_exports'),"),
    }).owners,['archive','export'],
    'A non-Admin route target does not inherit the safe navigation proof.');
    const archiveTestImpact=scenario('archive test owner',{
        'tests/admin_log_archive_scheduler_database_test.php':prior=>prior+'\n// relevant workload assertion\n',
    });
    assert.deepEqual(archiveTestImpact.owners,['archive']);
    let relevantApiCalls=0,relevantDispatchCalls=0,relevantDispatchPayload=null;
    await assert.rejects(qualifyLogCapacity({
        REPOSITORY:'owner/gallery',SOURCE_BRANCH:'feature/immutable-capacity-fixture',
        CANDIDATE_SHA:archiveTestImpact.impact.candidate_sha,DEVELOP_SHA:fixtureBase,
    },{
        execute:fixtureExecute,
        api:path=>{
            relevantApiCalls++;
            if (path.includes('/actions/workflows/gallery-workflows.yml/runs?')) {
                return {total_count:0,workflow_runs:[]};
            }
            if (path.endsWith('/git/ref/heads/develop')) {
                return {object:{sha:fixtureBase}};
            }
            if (path.includes('/git/ref/heads/feature/')) {
                return {object:{sha:archiveTestImpact.impact.candidate_sha}};
            }
            throw new Error('Unexpected API read before fixture dispatch.');
        },
        dispatch:(_path,payload)=>{
            relevantDispatchCalls++;
            relevantDispatchPayload=payload;
            throw new Error('Fixture stopped at dispatch boundary.');
        },
    }),/Fixture stopped at dispatch boundary/);
    assert.equal(relevantApiCalls,3);
    assert.equal(relevantDispatchCalls,1);
    assert.equal(relevantDispatchPayload.inputs.log_capacity,'archive');
    assert.deepEqual(scenario('export test owner',{
        'tests/admin_log_export_job_load_test.php':prior=>prior+'\n// relevant workload assertion\n',
    }).owners,['export']);
    assert.deepEqual(scenario('shared registered fixture',{
        'tests/support/gallery_workflow_safety.php':prior=>prior+'\n// shared fixture assertion\n',
    }).owners,['archive','export']);
    assert.deepEqual(scenario('archive worker',{
        'app/services/admin_log_archive_retention.php':prior=>prior+'\n// archive behavior\n',
    }).owners,['archive']);
    const archiveWorkerCandidate=fixtureGit(impactRoot,'git',['rev-parse','HEAD']).trim();
    assert.throws(()=>readCapacityImpact(fixtureBase,archiveWorkerCandidate,(file,args)=>{
        const bytes=fixtureExecute(file,args);
        return file==='git' && args[0]==='cat-file' && args[1]==='blob'
            ? bytes+'\nforged dependency evidence\n' : bytes;
    }),/capacity dependency blob hash differs/,
    'Forged dependency blob bytes cannot override the immutable tree object identity.');
    assert.deepEqual(scenario('export test owner',{
        'tests/admin_log_export_job_load_test.php':prior=>prior+'\n// export workload assertion\n',
    }).owners,['export'],'An export-only capacity assertion keeps archive evidence independent.');
    assert.deepEqual(scenario('shared export worker exercised by archive scheduler',{
        'app/models/admin_log_export_jobs.php':prior=>prior+'\n// export behavior\n',
    }).owners,['archive','export'],
    'The archive scheduler fixture invokes this production export worker for concurrency coverage.');
    assert.deepEqual(scenario('both workload owners',{
        'tests/admin_log_archive_scheduler_database_test.php':prior=>prior+'\n// archive workload\n',
        'tests/admin_log_export_job_load_test.php':prior=>prior+'\n// export workload\n',
    }).owners,['archive','export']);
    assert.deepEqual(scenario('version plus archive behavior',{
        'app/bootstrap.php':bumpVersion,
        'app/services/admin_log_archive_retention.php':prior=>prior+'\n// relevant behavior change\n',
    }).owners,['archive'],'Version exemption cannot mask a relevant adjacent change.');
    assert.deepEqual(scenario('version plus bootstrap initialization',{
        'app/bootstrap.php':prior=>bumpVersion(prior)+'\n\nbootstrap_initialize_capacity_runtime();\n',
    }).owners,['archive','export'],
    'A second semantic bootstrap edit invalidates the version-only proof.');
    assert.deepEqual(scenario('deleted export workload dependency',{},[
        'app/models/admin_log_export_jobs.php',
    ]).owners,['archive','export'],
    'Deleting a production export worker reached by the archive scheduler keeps both obligations.');
    assert.deepEqual(scenario('deleted export test entrypoint',{},[
        'tests/admin_log_export_job_load_test.php',
    ]).owners,['export'],'Deletion of the centrally registered export qualification entrypoint stays owner-specific.');
    assert.deepEqual(scenario('renamed export workload dependency',{
        'app/models/admin_log_export_jobs_renamed.php':fixtureHeadBlob(
            'app/models/admin_log_export_jobs.php'),
    },['app/models/admin_log_export_jobs.php']).owners,['archive','export'],
    'Rename evidence retains the export worker shared by the archive scheduler.');
    assert.deepEqual(scenario('relevant schema',{
        'database/migrations/202612090001_policy_change.php':'<?php return ["capacity" => true];\n',
    }).owners,['archive','export'],'Relevant schema additions remain fail closed.');
    assert.deepEqual(scenario('unknown semantic source',{
        'app/controllers/new_unclassified_controller.php':'<?php function new_controller() {}\n',
    }).owners,['archive','export'],'Unknown semantic source changes remain fail closed.');
} finally {
    rmSync(impactRoot,{recursive:true,force:true});
}

const actualPlan=readFileSync(new URL('../app/runtime/modules.php',import.meta.url),'utf8');
assert.deepEqual(graphOwners(['app/services/admin_log_archives.php'],[],actualPlan,actualPlan),
    ['archive'],'The checked-in generated PHP literal plan retains archive-only ownership.');
assert.deepEqual(graphOwners(['app/views/picture_game.php'],['app/views/picture_game.php'],actualPlan,actualPlan),[]);

process.stdout.write('PASS fail-closed archive/export impact selection and exact complete capacity evidence\n');
