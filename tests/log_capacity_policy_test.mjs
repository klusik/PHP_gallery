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
import {readFileSync} from 'node:fs';
import {deriveRequiredCapacityOwners,verifyCapacityReports,logCapacityPolicy}
    from '../.github/scripts/log-capacity-policy.mjs';
import {deriveRuntimeCapacityImpact}
    from '../.github/scripts/log-capacity-dependencies.mjs';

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
]).owners,['archive','export']);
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
    'app/lang/en.php',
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
    'new-shared':{depends:[],files:['app/services/new_shared_capacity.php','app/views/now_shared.php']},
}});
const graphOwners=(paths,modified=paths,prior=beforePlan,candidatePlan=afterPlan)=>
    deriveRequiredCapacityOwners(paths,deriveRuntimeCapacityImpact(prior,candidatePlan,paths,new Set(modified))).owners;
assert.deepEqual(graphOwners([
    'app/services/archive_capacity_policy.php',
]),['archive'],'Old archive closure keeps the reviewed isolated owner scope.');
assert.deepEqual(graphOwners(['app/services/archive_admission.php']),['archive']);
assert.deepEqual(graphOwners([
    'app/services/admin_log_export_jobs.php',
]),['export'],'Export implementation remains on its isolated owner scope.');
assert.deepEqual(graphOwners([
    'app/services/shared_capacity.php','app/services/new_shared_capacity.php',
]),['archive','export'],'Shared operational dependencies in either P/A closure require both owners.');
assert.deepEqual(graphOwners([
    'app/controllers/admin_logs.php',
]),['archive','export']);
assert.deepEqual(graphOwners([
    'docs/plan.md','public/assets/site.css','app/lang/cs.json',
]),[],'Static and documentary paths stay unrelated even if listed in a fixture closure.');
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

const actualPlan=readFileSync(new URL('../app/runtime/modules.php',import.meta.url),'utf8');
assert.deepEqual(graphOwners(['app/services/admin_log_archives.php'],[],actualPlan,actualPlan),
    ['archive','export'],'The checked-in generated PHP literal plan parses without PHP execution.');
assert.deepEqual(graphOwners(['app/views/picture_game.php'],['app/views/picture_game.php'],actualPlan,actualPlan),[]);

process.stdout.write('PASS fail-closed archive/export impact selection and exact complete capacity evidence\n');
