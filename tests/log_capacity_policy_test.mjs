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
import {deriveRuntimeCapacityImpact,fixtureOnlyBootstrap,isStandaloneDeploymentPage}
    from '../.github/scripts/log-capacity-dependencies.mjs';
import {phpCapacityTokens,runtimeOwnerInventory}
    from '../.github/scripts/log-capacity-dependencies.mjs';
import {createCapacityCallbackProof} from '../.github/scripts/log-capacity-callbacks.mjs';
import {createCapacityMigrationProof} from '../.github/scripts/log-capacity-migration-inputs.mjs';
import {createCapacityParameterProof,createCapacityPropertyProof}
    from '../.github/scripts/log-capacity-parameter-inputs.mjs';
import {validateReachablePhpDispatch}
    from '../.github/scripts/log-capacity-php-dispatch.mjs';
import {readCapacityImpact,qualifyLogCapacity} from '../.github/scripts/develop-log-capacity.mjs';
import {trustedTranslationCatalogInputs} from '../.github/scripts/log-capacity-catalog-inputs.mjs';
import {capacityAuditProjection} from '../.github/scripts/log-capacity-audit-inputs.mjs';
import {capacityPolicyInputs} from '../.github/scripts/log-capacity-inputs.mjs';
import {capacityWorkflowImports,capacityWorkflowProjection}
    from '../.github/scripts/log-capacity-workflow-inputs.mjs';
import {capacityFixtureCopiedRootEntries,capacityFixtureRouterPrefix}
    from '../.github/scripts/log-capacity-fixture-inputs.mjs';
import {checkoutRootPhpObservation} from '../.github/scripts/log-capacity-php-load-inputs.mjs';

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
    'public/assets/styles/site.css',
    'public/assets/js/gallery.mjs',
]) {
    const selection=deriveRequiredCapacityOwners([path]);
    assert.deepEqual(selection.owners,[],path);
    assert.equal(selection.classification,'unrelated',path);
}
for (const path of ['app/lang/cs.json','app/lang/en.json','app/lang/en.php']) {
    const selection=deriveRequiredCapacityOwners([path]);
    assert.deepEqual(selection.owners,['archive','export'],path);
    assert.equal(selection.classification,'unknown',path,
        'Translation files need immutable source-to-lookup proof before being disjoint.');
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
    'docs/plan.md','public/assets/site.css',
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

/** Build a small immutable runtime inventory for source projection assertions.
 * @param {string} sourceBytes PHP source stored in the loaded module.
 * @param {string} workloadBytes PHP source stored in the registered test child.
 * @param {string} sourcePath Canonical source path, including a view path when selected.
 * @param {Map<string,string>} extraSources Additional loaded PHP owner files.
 * @param {Map<string,string>} presentationSources Separately registered files reached only through literal loading.
 * @param {boolean} isolatedStartup Whether the fixture starts in a closed disposable PHP environment.
 * @returns {{archive:{unresolvedReasons:string[],projections:Map<string,{source:string,evidence:string[]}>,reachableSymbols:Map<string,Set<string>>}}} Archive closure and reachable declarations.
 */
function phpRuntimeFixture(sourceBytes,workloadBytes="<?php owner_entry();\n",
    sourcePath='app/services/owner_projection_fixture.php',extraSources=new Map(),
    presentationSources=new Map(),isolatedStartup=true) {
    const workloadPath='tests/owner_projection_capacity_test.php';
    const fixturePlan={...synthetic,modules:{...synthetic.modules,
        'archive-maintenance-work':{...synthetic.modules['archive-maintenance-work'],
            files:[...synthetic.modules['archive-maintenance-work'].files,
                sourcePath,...extraSources.keys()]},
    }};
    fixturePlan.route_modules={'admin_log_archive_maintenance':'archive-maintenance-work',
        'admin_log_export':'admin-log-export'};
    fixturePlan.modules['admin-log-export']=fixturePlan.modules['export-only'];
    fixturePlan.modules['domain-presentation']={depends:[],files:[...presentationSources.keys()]};
    const runtimeSharedPaths=['app/bootstrap.php','app/early_runtime.php',
        'app/runtime/autoload.php','app/runtime/bridge.php','app/runtime/Kernel.php',
        'app/runtime/ModuleLoader.php','app/runtime/Request.php',
        'app/runtime/RouteDefinition.php','app/runtime/RouteRegistry.php',
        'app/runtime/Router.php'];
    const moduleFiles=Object.values(fixturePlan.modules).flatMap(module=>module.files);
    const paths=new Set([...runtimeSharedPaths,...moduleFiles,sourcePath,
        ...extraSources.keys(),workloadPath]);
    fixturePlan.file_order=[...paths];
    const planBytes=planSource(fixturePlan);
    const blobs=new Map([[sourcePath,sourceBytes],...extraSources,...presentationSources,[workloadPath,workloadBytes]]);
    return runtimeOwnerInventory(planBytes,(_side,path)=>blobs.get(path)??'<?php\n',
        'before',()=>paths,new Map([['capacity:archive',[workloadPath]]]),undefined,undefined,
        {mode:()=> '100644',isolatedStartup});
}

const viewLoader='app/views.php';
const rendererFile='app/views/independent_panel.php';
const renderer="<?php declare(strict_types=1); namespace Gallery\\Views;\n"
    +"function independent_panel(): string { return '<p>Panel</p>'; }\n";
const requireRenderer="require_once __DIR__ . '/views/independent_panel.php';\n";
const unloadedViews=phpRuntimeFixture("<?php\n","<?php\n",viewLoader).archive;
const loadedViews=phpRuntimeFixture("<?php\n"+requireRenderer,"<?php\n",
    viewLoader,new Map(),new Map([[rendererFile,renderer]])).archive;
assert.deepEqual(loadedViews.unresolvedReasons,[]);
assert.deepEqual(loadedViews.omittedLoads.get(rendererFile),[viewLoader]);
assert.deepEqual(loadedViews.modulePlan,unloadedViews.modulePlan);
assert.equal(loadedViews.projections.get(viewLoader).identity,
    unloadedViews.projections.get(viewLoader).identity);
const splitViews=phpRuntimeFixture("<?php\nrequire_once __DIR__ . '/views/panel_loader.php';\n","<?php\n",
    viewLoader,new Map(),new Map([[rendererFile,renderer],
        ['app/views/panel_loader.php',"<?php\nrequire_once __DIR__ . '/independent_panel.php';\n"]])).archive;
assert.deepEqual(splitViews.modulePlan,unloadedViews.modulePlan,
    'Splitting or relocating harmless declarations across literal loaders leaves the workload graph equal.');
for (const [label,loadStatement,viewBytes,workloadBytes] of [
    ['included file inventory',requireRenderer,renderer,'<?php count(get_included_files());'],
    ['aliased inventory',requireRenderer,renderer,'<?php use function get_required_files as files; files();'],
    ['function existence',requireRenderer,renderer,"<?php function_exists('Gallery\\\\Views\\\\independent_panel');"],
    ['direct call',requireRenderer,renderer,'<?php \\Gallery\\Views\\independent_panel();'],
    ['literal source read',requireRenderer,renderer,"<?php is_file(__DIR__ . '/../app/views/independent_panel.php');"],
    ['top-level effect',requireRenderer,renderer+"echo 'observable';\n",'<?php'],
    ['repeatable include',requireRenderer.replace('require_once','require'),renderer,'<?php'],
    ['mixed once and repeatable include',requireRenderer+requireRenderer.replace('require_once','require'),renderer,'<?php'],
    ['syntax outside PHP',requireRenderer,renderer+'?>observable','<?php'],
    ['unresolved load',requireRenderer+'require_once $additionalDependency;',renderer,'<?php'],
]) {
    const protectedViews=phpRuntimeFixture("<?php\n"+loadStatement,workloadBytes,viewLoader,new Map(),
        new Map([[rendererFile,viewBytes]])).archive;
    assert.equal(protectedViews.omittedLoads?.has(rendererFile),false,label+' keeps the loaded source binding.');
    assert.ok(protectedViews.paths.has(rendererFile),label+' remains in the archive input inventory.');
}
const guardFixture="<?php namespace Gallery\\Views;\nrequire_once __DIR__ . '/views/independent_panel.php';\n"
    +"function capture_loads(): void { if (!isset($GLOBALS['traceFixture'])) { return; } get_included_files(); }\n";
for (const [slot,initialization,isolatedStartup,omitted] of [
    ['gallery_trace_fixture','',true,true],
    ['gallery_trace_fixture',"$GLOBALS['gallery_trace_fixture'] = [];\n",true,false],
    ['gallery_trace_fixture','',false,false],
    ['_SERVER','',true,false],
]) {
    const guardedViews=phpRuntimeFixture(guardFixture.replace('traceFixture',slot),
        "<?php\n"+initialization+"\\Gallery\\Views\\capture_loads();",
        viewLoader,new Map(),new Map([[rendererFile,renderer]]),isolatedStartup).archive;
    assert.equal(guardedViews.omittedLoads?.has(rendererFile),omitted,
        'A reached include observer can be projected only for absent application state in an isolated startup.');
}

/** Extract one actual named PHP function while preserving its complete source bytes.
 * @param {string} source Complete PHP source containing the owner declaration.
 * @param {string} name Exact function name to extract.
 * @returns {string} The named declaration and its balanced body.
 * @throws {Error} When the function body is missing or unbalanced.
 */
function phpFunctionSource(source,name) {
    const start=source.indexOf(`function ${name}(`);
    if (start<0) throw new Error('Production translation function is missing.');
    const open=source.indexOf('{',start);
    if (open<0) throw new Error('Production translation function body is missing.');
    let depth=0,quote='',lineComment=false,blockComment=false;
    for (let index=open;index<source.length;index++) {
        const char=source[index],next=source[index+1];
        if (lineComment) { if (char==='\n') lineComment=false;continue; }
        if (blockComment) {
            if (char==='*' && next==='/') { blockComment=false;index++; }
            continue;
        }
        if (quote) {
            if (char==='\\') index++;
            else if (char===quote) quote='';
            continue;
        }
        if (char==='/' && next==='/') { lineComment=true;index++;continue; }
        if (char==='#') { lineComment=true;continue; }
        if (char==='/' && next==='*') { blockComment=true;index++;continue; }
        if (char==='\'' || char==='"') { quote=char;continue; }
        if (char==='{') depth++;
        else if (char==='}' && --depth===0) return source.slice(start,index+1);
    }
    throw new Error('Production translation function body is unbalanced.');
}

/** Build conservative named function token ranges for a callback proof fixture.
 * @param {string} source Immutable PHP source bytes.
 * @returns {{tokens:string[],units:Array<{tokenStart:number,tokenEnd:number,bodyTokenStart:number,symbol:string,kind:string}>}} Token stream and named function scopes.
 */
function callbackFixtureUnits(source) {
    const tokens=phpCapacityTokens(source)?.map(token=>token.value);
    if (!tokens) throw new Error('Callback fixture source failed bounded tokenization.');
    const namespace=source.includes('namespace Gallery\\Core;')
        ?'gallery\\core\\':'gallery\\services\\';
    const units=[];
    for (let index=0;index<tokens.length;index++) {
        if (tokens[index]!=='function') continue;
        let nameIndex=index+1;
        if (tokens[nameIndex]==='&') nameIndex++;
        if (!/^[A-Za-z_]\w*$/.test(tokens[nameIndex]??'') || tokens[nameIndex+1]!=='(') continue;
        let parens=0,close=-1;
        for (let cursor=nameIndex+1;cursor<tokens.length;cursor++) {
            if (tokens[cursor]==='(') parens++;
            else if (tokens[cursor]===')' && --parens===0) { close=cursor;break; }
        }
        let open=-1;
        for (let cursor=close+1;close>=0 && cursor<tokens.length;cursor++) {
            if (tokens[cursor]==='{') { open=cursor;break; }
            if (tokens[cursor]===';') break;
        }
        if (open<0) continue;
        let depth=0,end=-1;
        for (let cursor=open;cursor<tokens.length;cursor++) {
            if (tokens[cursor]==='{') depth++;
            else if (tokens[cursor]==='}' && --depth===0) { end=cursor;break; }
        }
        if (end>=0) units.push({tokenStart:index,tokenEnd:end,bodyTokenStart:open,
            symbol:namespace+tokens[nameIndex].toLowerCase(),kind:'function'});
        index=Math.max(index,end);
    }
    return {tokens,units};
}

const databaseObserverPath='app/database.php';
const schemaCallbacksPath='app/services/schema_inspection.php';
const databaseObserverSource=readFileSync(new URL('../'+databaseObserverPath,import.meta.url),'utf8');
const schemaCallbacksSource=readFileSync(new URL('../'+schemaCallbacksPath,import.meta.url),'utf8');
const databaseObserverUnits=callbackFixtureUnits(databaseObserverSource);
const schemaCallbacksUnits=callbackFixtureUnits(schemaCallbacksSource);
const databaseObserverSymbol='gallery\\core\\database_dispatch_telemetry_query_observation';
const schemaQuerySymbol='gallery\\services\\schema_inspection_execute_query';
const schemaGetterSymbol='gallery\\services\\schema_inspection_query_executor_override';
const schemaSetterSymbol='gallery\\services\\schema_inspection_set_query_executor_for_tests';
const callbackEntries=new Map([
    [databaseObserverPath,{content:databaseObserverSource,owned:{units:databaseObserverUnits.units,supported:true}}],
    [schemaCallbacksPath,{content:schemaCallbacksSource,owned:{units:schemaCallbacksUnits.units,supported:true}}],
]);
const callbackTokenReader=source=>phpCapacityTokens(source)?.map(token=>token.value)??null;
const observerCallIndex=databaseObserverUnits.tokens.findIndex((token,index)=>token==='$'
    && databaseObserverUnits.tokens[index+1]==='passiveSqlObserver'
    && databaseObserverUnits.tokens[index+2]==='(');
const observerScope=databaseObserverUnits.units.find(unit=>unit.symbol===databaseObserverSymbol);
assert.ok(createCapacityCallbackProof(callbackEntries,new Map([
    [databaseObserverPath,new Set([databaseObserverSymbol])],
]),callbackTokenReader)(
    databaseObserverPath,{name:'passiveSqlObserver',tokenIndex:observerCallIndex},observerScope),
'The literal SQL observer origin is proven when the unrelated schema setter is unreachable.');
const observerEscapeSource=databaseObserverSource.replace(
    '    $passiveSqlObserver($elapsedMs, $ok);',
    "    $passiveSqlObserver($elapsedMs, $ok);\n    $GLOBALS['app_linking_passive_sql_observer'] = $unexpected;");
const observerEscapeUnits=callbackFixtureUnits(observerEscapeSource);
const observerEscapeEntries=new Map(callbackEntries);
observerEscapeEntries.set(databaseObserverPath,{content:observerEscapeSource,
    owned:{units:observerEscapeUnits.units,supported:true}});
assert.equal(createCapacityCallbackProof(observerEscapeEntries,new Map([
    [databaseObserverPath,new Set([databaseObserverSymbol])],
]),callbackTokenReader)(
    databaseObserverPath,{name:'passiveSqlObserver',tokenIndex:observerEscapeUnits.tokens.findIndex(
        (token,index)=>token==='$'&&observerEscapeUnits.tokens[index+1]==='passiveSqlObserver'
            && observerEscapeUnits.tokens[index+2]==='(')},
    observerEscapeUnits.units.find(unit=>unit.symbol===databaseObserverSymbol)),false,
'An escaped observer reference outside the exact literal origin blocks callback proof.');
const computedWriterSource=databaseObserverSource.replace(
    '    $passiveSqlObserver($elapsedMs, $ok);',
    "    $passiveSqlObserver($elapsedMs, $ok);\n    $GLOBALS[$computedObserver] = static function () {}; ");
const computedWriterUnits=callbackFixtureUnits(computedWriterSource);
const computedWriterEntries=new Map(callbackEntries);
computedWriterEntries.set(databaseObserverPath,{content:computedWriterSource,
    owned:{units:computedWriterUnits.units,supported:true}});
assert.equal(createCapacityCallbackProof(computedWriterEntries,new Map([
    [databaseObserverPath,new Set([databaseObserverSymbol])],
]),callbackTokenReader)(
    databaseObserverPath,{name:'passiveSqlObserver',tokenIndex:computedWriterUnits.tokens.findIndex(
        (token,index)=>token==='$'&&computedWriterUnits.tokens[index+1]==='passiveSqlObserver'
            && computedWriterUnits.tokens[index+2]==='(')},
    computedWriterUnits.units.find(unit=>unit.symbol===databaseObserverSymbol)),false,
'A computed global writer cannot create a trusted SQL observer callback.');
const schemaCallbackIndex=schemaCallbacksUnits.tokens.findIndex((token,index)=>token==='$'
    && schemaCallbacksUnits.tokens[index+1]==='override'
    && schemaCallbacksUnits.tokens[index+2]==='(');
const schemaCallbackScope=schemaCallbacksUnits.units.find(unit=>unit.symbol===schemaQuerySymbol);
const schemaCallbackProof=(reachable)=>createCapacityCallbackProof(callbackEntries,
    new Map([[schemaCallbacksPath,new Set(reachable)]]),
    callbackTokenReader)(
    schemaCallbacksPath,{name:'override',tokenIndex:schemaCallbackIndex},schemaCallbackScope);
assert.ok(schemaCallbackProof([schemaQuerySymbol,schemaGetterSymbol]),
'The schema override remains proven null when the setter is outside the reachable workload.');
assert.equal(schemaCallbackProof([schemaQuerySymbol,schemaGetterSymbol,schemaSetterSymbol]),false,
'Making the schema test setter reachable activates a writer and blocks callback proof.');

const migrationRepairPath='app/migration_repairs.php';
const migrationRepairSource=readFileSync(new URL('../'+migrationRepairPath,import.meta.url),'utf8');
const migrationDefinitions=new Map([
    'database/migrations/202607120002_harden_gallery_public_paths.php',
    'database/migrations/202607250001_database_maintenance_schema_repair.php',
].map(path=>[path,{content:readFileSync(new URL('../'+path,import.meta.url),'utf8')}]));
for (const [source,verified] of [
    [migrationRepairSource,true],
    [migrationRepairSource.replace('    if ($legacyPdo !== null) {',
        "    if ($injected) return ['after' => $injected];\n    if ($legacyPdo !== null) {"),false],
]) {
    const {tokens,units}=callbackFixtureUnits(source);
    const entries=new Map(migrationDefinitions);
    entries.set(migrationRepairPath,{content:source});
    const proveRepair=createCapacityMigrationProof(entries,[],phpCapacityTokens);
    const callSites=tokens.flatMap((token,index)=>token==='$' && tokens[index+1]==='repair'
        && tokens[index+2]==='(' ? [index] : []);
    assert.equal(callSites.length,2,'Both legacy repair factory call sites are exercised.');
    for (const tokenIndex of callSites) {
        const unit=units.find(candidate=>candidate.tokenStart<tokenIndex && tokenIndex<candidate.tokenEnd);
        assert.equal(Boolean(proveRepair(migrationRepairPath,{name:'repair',tokenIndex},unit)),verified,
            'Legacy repair callbacks require a literal local binding and exact return paths.');
    }
}

const migrationRunner='app/migrations.php';
const migrationLoader='app/migration_definitions.php';
const migrationRunnerSource=readFileSync(new URL('../'+migrationRunner,import.meta.url),'utf8');
const migrationLoaderSource=readFileSync(new URL('../'+migrationLoader,import.meta.url),'utf8');
const loaderNames=['discover_migration_files','load_migration_definitions','load_migration_definition']
    .map(name=>'gallery\\core\\'+name);
const boundedRunner='gallery\\core\\run_migrations_bounded';
const loaderEdges=[...loaderNames.slice(0,2).map(toSymbol=>({from:migrationRunner,
    fromSymbol:boundedRunner,to:migrationLoader,toSymbol})),{from:migrationLoader,
    fromSymbol:loaderNames[1],to:migrationLoader,toSymbol:loaderNames[2]}];
for (const [source,verified] of [[migrationRunnerSource,true],[migrationRunnerSource.replaceAll(
    '$definition = $definitionsByFile[$file];',
    "$definition = $definitionsByFile[$file];\n        $definition = ['after' => $opaque];",
),false]]) {
    const runner=callbackFixtureUnits(source);
    const unit=runner.units.find(candidate=>candidate.symbol===boundedRunner);
    const tokenIndex=runner.tokens.findIndex((token,index)=>index>unit.tokenStart && index<unit.tokenEnd
        && token===']' && runner.tokens[index-1]==="'after'" && runner.tokens[index+1]==='(');
    const entries=new Map(migrationDefinitions);
    entries.set(migrationRepairPath,{content:migrationRepairSource});
    entries.set(migrationRunner,{content:source,owned:{units:runner.units}});
    entries.set(migrationLoader,{content:migrationLoaderSource,owned:callbackFixtureUnits(migrationLoaderSource)});
    const result=createCapacityMigrationProof(entries,loaderEdges,phpCapacityTokens)(
        migrationRunner,{name:'definition',tokenIndex},unit);
    assert.equal(Boolean(result),verified,'A computed migration call remains bound to the proven loader and definition.');
}

const knownParameterPath='tests/support/capacity_callback_fixture.php';
for (const [caller,callee,verified] of [
    ['receiver(null);',"if ($callback !== null) { $callback(); } require_once 'fixture.php';",true],
    ['receiver(null);',"require_once 'fixture.php'; if ($callback !== null) { $callback(); }",false],
    ['$run=static function(callable $inner) { receiver($inner); }; $run(static fn()=>true);','$callback();',true],
    ['$run=static function(callable $inner) { receiver($inner); }; $run($opaque);','$callback();',false],
]) {
    const source='<?php namespace Gallery\\Services; function receiver(?callable $callback) { '+callee
        +' } function caller() { '+caller+' }';
    const {tokens,units}=callbackFixtureUnits(source);
    const [target,origin]=units;
    const tokenIndex=tokens.findIndex((token,index)=>token==='receiver' && index>origin.bodyTokenStart);
    const entries=new Map([[knownParameterPath,{content:source,owned:{units}}]]);
    const edges=[{from:knownParameterPath,fromSymbol:origin.symbol,to:knownParameterPath,
        toSymbol:target.symbol,tokenIndex,kind:'function'}];
    const dynamicIndex=tokens.findIndex((token,index)=>token==='$' && tokens[index+1]==='callback'
        && tokens[index+2]==='(');
    assert.equal(Boolean(createCapacityParameterProof(entries,edges,phpCapacityTokens)(
        knownParameterPath,{name:'callback',tokenIndex:dynamicIndex},target)),verified,
    'Only proven literal and local by-value origins can enter callback execution.');
}

for (const [modifier,callback,proven] of [
    ['final','static fn(): bool => true',true],
    ['final','$unbound',false],
    ['','static fn(): bool => true',false],
]) {
    const source='<?php namespace Gallery\\Services; use Closure; '+modifier
        +' class TestIncident { public function __construct(private readonly Closure $handler) {}'
        +' public function run(): bool { return ($this->handler)(); } }'
        +' new TestIncident('+callback+');';
    const path='app/services/test_incident.php',classSymbol='gallery\\services\\testincident';
    const {tokens,units}=callbackFixtureUnits(source);
    const owned={units:[
        {symbol:classSymbol,kind:'class',tokenStart:tokens.indexOf('class')},
        ...units.map(unit=>({...unit,kind:'method',classSymbol,
            symbol:classSymbol+'::'+unit.symbol.split('\\').at(-1)})),
    ]};
    const entries=new Map([[path,{content:source,owned,parsed:{aliases:new Map([['closure','closure']])}}]]);
    const edges=[{from:path,fromSymbol:null,to:path,toSymbol:classSymbol,
        tokenIndex:tokens.indexOf('new'),kind:'class'}];
    const computed= tokens.indexOf('->')+2;
    assert.equal(Boolean(createCapacityPropertyProof(entries,edges,phpCapacityTokens)(path,computed)),proven,
        'A computed property callback requires a final class and proven readonly closure constructor arguments.');
}

/** Inspect one compact PHP source using the exact bounded lexer and dispatch validator.
 * @param {string} source Synthetic immutable PHP source bytes.
 * @param {Map<string,Set<string>>} [symbols] Optional immutable declaration index.
 * @returns {{tokens:Array<{value:string,start:number,end:number}>,findings:Array<{reason:string,index:number}>,targets:object[],evidence:object[],provenVariableCalls:Set<number>}} Exact tokens and dispatch findings.
 */
const dispatchFixture=(source,symbols=new Map())=>{
    const tokens=phpCapacityTokens(source);
    const result=validateReachablePhpDispatch(source,
        'tests/support/php_dispatch_fixture.php',[{start:0,end:source.length,symbol:'fixture::entry'}],
        tokens,symbols);
    return {tokens,findings:result.unresolved,targets:result.targets,evidence:result.evidence,
        provenVariableCalls:result.provenVariableCalls};
};
assert.deepEqual(dispatchFixture("<?php array_map(static fn($row) => $row + 1, $rows);\n").findings,[],
    'Inline static arrow callbacks remain directly inspectable.');
assert.deepEqual(dispatchFixture("<?php array_filter($rows, static fn (mixed $row): bool => is_int($row),\n    );\n").findings,[],
    'A typed arrow return and trailing multiline argument comma remain a statically visible callback.');
assert.deepEqual(dispatchFixture("<?php (static function (): void { helper(); })();\n").findings,[],
    'An exact immediately invoked inline closure remains statically visible.');
assert.deepEqual(dispatchFixture("<?php array_filter($rows, null);\n").findings,[],
    'Native array filtering with a null default callback remains safe.');
const literalBuiltins=dispatchFixture("<?php array_map('intval', $rows); array_filter($rows, 'is_string');");
assert.deepEqual(literalBuiltins.findings,[]);
assert.deepEqual(literalBuiltins.evidence.map(entry=>entry.name),['intval','is_string']);
assert.match(dispatchFixture("<?php array_map('unknown_callback', $rows);").findings[0]?.reason??'',
    /unindexed literal callback/,'Unknown literal callbacks cannot be treated as native.');
assert.match(dispatchFixture("<?php array_map('intval', $rows);",
    new Map([['app\\intval',new Set(['app/helpers.php'])]])).findings[0]?.reason??'',
    /possible or ambiguous repository declaration/,'A possibly shadowed builtin retains its dispatch boundary.');
assert.deepEqual(dispatchFixture("<?php function_exists('array_map');\n").findings,[],
    'A function_exists probe does not imply callable dispatch.');
const finiteCallbackMap="<?php namespace Gallery\\Services; function apply_callbacks() {"
    +" foreach (['reset' => __NAMESPACE__ . '\\\\reset_cache'] as $name => $callback) {"
    +" if (!function_exists($callback)) { continue; } $callback(); } }";
const finiteCallbackSymbols=new Map([['gallery\\services\\reset_cache',new Set(['app/services/cache.php'])]]);
const literalLoop=dispatchFixture(finiteCallbackMap,finiteCallbackSymbols);
assert.equal(literalLoop.provenVariableCalls.size,1,'A guarded literal callback map proves the local value invocation.');
assert.deepEqual(literalLoop.targets.map(target=>target.name),['gallery\\services\\reset_cache']);
assert.equal(dispatchFixture(finiteCallbackMap.replace('$callback();','$callback=$unproved; $callback();'),
    finiteCallbackSymbols).provenVariableCalls.size,0,'A replacement value makes the foreach callback unresolved.');
assert.equal(dispatchFixture(finiteCallbackMap.replace('function apply_callbacks()',
    'use function Gallery\\Services\\other_guard as function_exists; function apply_callbacks()'),
    finiteCallbackSymbols).provenVariableCalls.size,0,'An imported function cannot act as the builtin existence guard.');
const callbackVariableSource="<?php array_map($callback, $rows);\n";
const callbackVariable=dispatchFixture(callbackVariableSource);
const callbackVariableIndex=callbackVariable.tokens.findIndex((token,index)=>token.value==='$'
    && callbackVariable.tokens[index+1]?.value==='callback');
assert.equal(callbackVariable.findings[0]?.index,callbackVariableIndex,
    'Unresolved callback findings retain their exact original token index.');
assert.match(callbackVariable.findings[0]?.reason??'',/callback origin is not an exact inline closure/);
assert.match(dispatchFixture("<?php call_user_func($unknown, 'value');\n").findings[0]?.reason??'',
    /callback origin is not an exact inline closure/);
assert.match(dispatchFixture("<?php use function array_map as mapRows; mapRows($callback, $rows);\n")
    .findings[0]?.reason??'',/callback origin is not an exact inline closure/,
'An imported alias of a callback-taking builtin retains its dispatch boundary.');
assert.match(dispatchFixture("<?php Foo\\array_map('helper', $rows);\n").findings[0]?.reason??'',
    /callback-like function resolution is not proven native/,
'Qualified callback-taking functions are not assumed to be harmless native builtins.');
assert.match(dispatchFixture("<?php class_alias('OldName', 'NewName');\n").findings[0]?.reason??'',
    /class_alias/);
const namespaceCallback=dispatchFixture(
    "<?php namespace Gallery\\Services; register_shutdown_function(__NAMESPACE__ . '\\\\telemetry_flush_db_query_buffer');\n",
    new Map([['Gallery\\Services\\telemetry_flush_db_query_buffer',new Set(['app/services/database_observer.php'])]]));
assert.deepEqual(namespaceCallback.findings,[],
    'An exact namespace plus one literal callback suffix resolves against the current namespace.');
assert.equal(namespaceCallback.targets[0]?.name,'Gallery\\Services\\telemetry_flush_db_query_buffer');
assert.match(dispatchFixture("<?php namespace Gallery\\Services; register_shutdown_function(__NAMESPACE__ . $suffix);\n")
    .findings[0]?.reason??'',/callback origin is not an exact inline closure/,
'Computed namespace callback suffixes remain unresolved.');
const localInstanceCallback=dispatchFixture("<?php function install($buffer) { register_shutdown_function([$buffer, 'checkpoint']); }\n");
assert.deepEqual(localInstanceCallback.findings,[],
    'An exact local-variable method callback is handed to typed receiver resolution.');
assert.deepEqual(localInstanceCallback.targets[0],{
    name:'checkpoint',kind:'instance-method',receiver:'buffer',index:localInstanceCallback.tokens.findIndex(token=>token.value==="'checkpoint'"),paths:[],
});
assert.match(dispatchFixture("<?php register_shutdown_function([$receiverFactory(), 'checkpoint']);\n")
    .findings[0]?.reason??'',/callback origin is not an exact inline closure/,
'Computed callback receivers stay unresolved.');
assert.match(dispatchFixture("<?php eval($source);\n").findings[0]?.reason??'',/eval execution/);
assert.match(dispatchFixture("<?php new ReflectionFunction($name);\n").findings[0]?.reason??'',
    /reflection-based dispatch/);
assert.match(dispatchFixture("<?php ($factory())($value);\n").findings[0]?.reason??'',
    /(?:computed callable invocation|variable callable origin)/);
assert.match(dispatchFixture("<?php $callbacks[0]($value);\n").findings[0]?.reason??'',
    /(?:computed callable invocation|variable callable origin)/);
assert.deepEqual(dispatchFixture('<?php $rows=(array) ($value ?? []);').findings,[],
    'A cast followed by a grouped operand does not invoke a callable.');
assert.match(dispatchFixture('<?php echo "{$rows[choose_row()]}";').findings[0]?.reason??'',
    /executable PHP string interpolation/,
    'Executable interpolation remains fail-closed when the lexer preserves the string opaquely.');
const localCallbackSymbols=new Map([
    ['gallery_callback',new Set(['app/services/gallery_callback.php'])],
    ['Gallery\\Services\\GalleryWorker::mapRow',new Set(['app/services/gallery_worker.php'])],
]);
const indexedLiteralCallback=dispatchFixture("<?php array_map('gallery_callback', $rows);\n",
    localCallbackSymbols);
assert.deepEqual(indexedLiteralCallback.findings,[]);
assert.deepEqual(indexedLiteralCallback.targets[0],{name:'gallery_callback',kind:'function',
    index:indexedLiteralCallback.tokens.findIndex(token=>token.value==="'gallery_callback'"),
    paths:['app/services/gallery_callback.php']},
'An indexed literal callback retains its exact source token and declaration path.');
const namespacedCallbackSymbols=new Map([
    ['Gallery\\Services\\gallery_callback',new Set(['app/services/gallery_callback.php'])],
]);
const namespacedLiteralCallback=dispatchFixture(
    "<?php array_map('Gallery\\\\Services\\\\gallery_callback', $rows);\n",
    namespacedCallbackSymbols);
assert.deepEqual(namespacedLiteralCallback.findings,[]);
assert.equal(namespacedLiteralCallback.targets[0]?.name,'Gallery\\Services\\gallery_callback',
'An exact namespaced literal callback resolves only through its complete symbol name.');
const indexedMethodCallback=dispatchFixture(
    "<?php array_map(['Gallery\\Services\\GalleryWorker', 'mapRow'], $rows);\n",
    localCallbackSymbols);
assert.deepEqual(indexedMethodCallback.findings,[]);
assert.equal(indexedMethodCallback.targets[0]?.name,'Gallery\\Services\\GalleryWorker::mapRow',
'A literal namespaced class-method callback resolves through the application symbol index.');

const unusedBodyBase=phpRuntimeFixture(`<?php
function owner_entry(): void { reachable_helper(); }
function reachable_helper(): void { echo 'reachable'; }
function unused_helper(): void { echo 'old'; }
`);
const unusedBodyChange=phpRuntimeFixture(`<?php
function owner_entry(): void { reachable_helper(); }
function reachable_helper(): void { echo 'reachable'; }
function unused_helper(): void { echo 'changed and longer'; }
`);
assert.equal(unusedBodyBase.archive.projections.get('app/services/owner_projection_fixture.php').identity,
    unusedBodyChange.archive.projections.get('app/services/owner_projection_fixture.php').identity,
    'Changing an unreferenced function body leaves its loaded-file projection unchanged.');
assert.ok(unusedBodyBase.archive.reachableSymbols.has('reachable_helper'),
    'A static call reaches the target declaration transitively from the registered workload.');
const reachableBodyChange=phpRuntimeFixture(`<?php
function owner_entry(): void { reachable_helper(); }
function reachable_helper(): void { echo 'changed reachable body'; }
function unused_helper(): void { echo 'old'; }
`);
assert.notEqual(unusedBodyBase.archive.projections.get('app/services/owner_projection_fixture.php').identity,
    reachableBodyChange.archive.projections.get('app/services/owner_projection_fixture.php').identity,
    'A reachable target function body remains in the effective owner input.');
const dynamicOwnerSource=phpRuntimeFixture(`<?php
function owner_entry(): void { $dynamic(); }
function reachable_helper(): void { echo 'reachable'; }
`);
assert.ok(dynamicOwnerSource.archive.unresolvedReasons.length>0,
    'A dynamic call in a reachable function blocks source projection.');
const unreachableCallback=phpRuntimeFixture(`<?php
function owner_entry(): void {}
function unused_helper(): void { $unknown(); }
`);
assert.deepEqual(unreachableCallback.archive.unresolvedReasons,[],
    'An opaque callback inside an unreachable declaration does not enter the workload.');
const reachedLiteralCallback=phpRuntimeFixture(`<?php
function owner_entry(): void { array_map('render_archive_row', []); }
function render_archive_row(): string { return 'archive'; }
`);
assert.ok(reachedLiteralCallback.archive.reachableSymbols.has('render_archive_row'),
    'A known literal native callback reaches its exact repository target.');
const reachedReflection=phpRuntimeFixture(`<?php
function owner_entry(): void { (new \\ReflectionFunction('render_archive_row'))->invoke(); }
function render_archive_row(): string { return 'archive'; }
`);
assert.ok(reachedReflection.archive.unresolvedReasons.some(reason=>reason.includes('reflection')),
    'A reachable reflective invocation remains an unresolved boundary.');
const prepareReceiverFixture=`<?php
function open_fixture_connection(): PDO { throw new RuntimeException(); }
function owner_entry(?PDO $connection=null): void {
    $statement=($connection ?? open_fixture_connection())->prepare('SELECT 1');
    $statement->execute();
}
`;
assert.deepEqual(phpRuntimeFixture(prepareReceiverFixture).archive.unresolvedReasons,[],
    'Both grouped PDO alternatives prove the statement receiver.');
const unknownStatement=phpRuntimeFixture(prepareReceiverFixture.replace("prepare('SELECT 1');",
    "prepare('SELECT 1')[0];"));
assert.ok(unknownStatement.archive.unresolvedReasons.some(reason=>reason.includes('$statement->execute')),
    'Unknown offset access cannot inherit the original statement class.');
const nullableConnectionFixture=prepareReceiverFixture.replace(
    "$statement=($connection ?? open_fixture_connection())->prepare('SELECT 1');",
    "$connection ??= open_fixture_connection();\n    $statement=$connection->prepare('SELECT 1');",
);
assert.deepEqual(phpRuntimeFixture(nullableConnectionFixture).archive.unresolvedReasons,[],
    'The first exact null-coalescing initialization proves the later PDO connection and statement.');
assert.ok(phpRuntimeFixture(nullableConnectionFixture.replace('$connection ??= open_fixture_connection();',
    "if (getenv('INIT')) { $connection ??= open_fixture_connection(); }",
)).archive.unresolvedReasons.some(reason=>reason.includes('$statement->execute')),
'A conditional initialization cannot prove the connection nonnull outside its block.');
const pdoAndIndependentPrepare=nullableConnectionFixture+`class IndependentHandler {
    public function prepare(): void { independent_prepare_effect(); }
}
function independent_prepare_effect(): void {}
`;
assert.equal(phpRuntimeFixture(pdoAndIndependentPrepare).archive.reachableSymbols.has('independent_prepare_effect'),
    false,'A native PDO method cannot reach an unrelated same-named handler on another class.');
const typedPropertyFixture=`<?php
namespace CapacityFixture;
final class Owner {
    private ?\\PDO $server = null;
    public function run(): void { $this->server->exec('SELECT 1'); }
    public function unrelated(\\PDO $server): void {}
}
function owner_entry(): void { (new Owner())->run(); }
`;
const propertyGraph=source=>phpRuntimeFixture(source,'<?php \\CapacityFixture\\owner_entry();').archive;
assert.deepEqual(propertyGraph(typedPropertyFixture).unresolvedReasons,[],
    'A nullable fully qualified property preserves the native PDO namespace.');
assert.ok(propertyGraph(typedPropertyFixture.replace('private ?\\PDO $server = null;',
    'private $server;')).unresolvedReasons.some(reason=>reason.includes('$this->server->exec')),
'An unrelated typed parameter cannot prove an untyped property receiver.');
assert.ok(propertyGraph(typedPropertyFixture.replace('private ?\\PDO $server = null;',
    'private ?PDO $server = null;')).unresolvedReasons.some(reason=>reason.includes('capacityfixture\\pdo::exec')),
'An unqualified class in a namespace cannot resolve to global native PDO.');
const dateChainFixture=phpRuntimeFixture(`<?php
function owner_entry(): string {
    return (new \\DateTimeImmutable('today'))->modify('+1 day')->setTime(0, 0)->format('Y-m-d');
}
`);
assert.deepEqual(dateChainFixture.archive.unresolvedReasons,[],
    'A grouped constructor followed by multiple typed method calls keeps its full receiver scope.');
const virtualReceiverFixture=`<?php
class CapacityTestBase {
    public function visitOwner(): void { $this->run(); }
    public function run(): void { base_effect(); }
}
class CapacityTestChild extends CapacityTestBase {
    public function run(): void { override_effect(); }
}
class OtherFixtureOwner {
    public function run(): void { independent_effect(); }
}
function owner_entry(): void { select_receiver(new CapacityTestChild()); }
function select_receiver(CapacityTestBase $receiver): void { $receiver->visitOwner(); }
function base_effect(): void {}
function override_effect(): void {}
function independent_effect(): void {}
`;
for (const source of [virtualReceiverFixture,virtualReceiverFixture.replace('$receiver->visitOwner()','$receiver->run()')]) {
    const graph=phpRuntimeFixture(source).archive;
    assert.ok(graph.reachableSymbols.has('override_effect'),
        'Virtual dispatch includes an in-tree override and its transitive executable effects.');
    assert.equal(graph.reachableSymbols.has('independent_effect'),false,
        'An unrelated class with the same method name stays outside a proven virtual receiver.');
}
const directoryIteratorFixture=`<?php
function owner_entry(): void {
    $directory=new RecursiveDirectoryIterator('/fixture', RecursiveDirectoryIterator::SKIP_DOTS);
    $iterator=new RecursiveIteratorIterator($directory);
    foreach ($iterator as $entry) { $entry->getPathname(); }
}
`;
assert.deepEqual(phpRuntimeFixture(directoryIteratorFixture).archive.unresolvedReasons,[],
    'A recursive wrapper over a proven native directory iterator yields filesystem objects.');
assert.deepEqual(phpRuntimeFixture(directoryIteratorFixture.replace(
    '$iterator=new RecursiveIteratorIterator($directory);',
    "if (getenv('EARLY')) { $iterator=new FilesystemIterator('/earlier'); $iterator->valid(); }"
        +' $iterator=new RecursiveIteratorIterator($directory);',
)).archive.unresolvedReasons,[],
'An earlier iterator in another branch does not obscure the dominating native wrapper.');
assert.ok(phpRuntimeFixture(directoryIteratorFixture.replace(
    "new RecursiveDirectoryIterator('/fixture', RecursiveDirectoryIterator::SKIP_DOTS)",
    'new RecursiveArrayIterator([])',
)).archive.unresolvedReasons.some(reason=>reason.includes('$entry->getPathname')),
'A generic recursive wrapper does not certify its elements as filesystem objects.');
const topLevelChange=phpRuntimeFixture(`<?php
owner_top_level_effect();
function owner_entry(): void { reachable_helper(); }
function reachable_helper(): void { echo 'reachable'; }
function unused_helper(): void { echo 'old'; }
`);
assert.notEqual(unusedBodyBase.archive.projections.get('app/services/owner_projection_fixture.php').identity,
    topLevelChange.archive.projections.get('app/services/owner_projection_fixture.php').identity,
    'Loaded-file top-level behavior remains bound even when a sibling body is unreachable.');
const layoutDownloadBase=phpRuntimeFixture(`<?php
function owner_entry(): void { layout_shell(); }
function layout_shell(): void { echo 'Archive details'; }
function download_button(): void { echo 'Download'; }
`,"<?php owner_entry();\n",'app/views/layout.php');
const downloadOnlyChange=phpRuntimeFixture(`<?php
function owner_entry(): void { layout_shell(); }
function layout_shell(): void { echo 'Archive details'; }
function download_button(): void { echo 'Download complete archive'; }
`,"<?php owner_entry();\n",'app/views/layout.php');
assert.equal(layoutDownloadBase.archive.projections.get('app/views/layout.php').identity,
    downloadOnlyChange.archive.projections.get('app/views/layout.php').identity,
    'An unreachable download control edit in a loaded layout remains disjoint.');
const reachableLayoutChange=phpRuntimeFixture(`<?php
function owner_entry(): void { layout_shell(); }
function layout_shell(): void { echo 'Updated archive details'; }
function download_button(): void { echo 'Download'; }
`,"<?php owner_entry();\n",'app/views/layout.php');
assert.notEqual(layoutDownloadBase.archive.projections.get('app/views/layout.php').identity,
    reachableLayoutChange.archive.projections.get('app/views/layout.php').identity,
    'A capacity-reachable layout declaration change remains a genuine workload input.');
const manifestSource=[
    '<?php',
    'function owner_entry(): void { cleanup_zip_cache(); }',
    "function cleanup_zip_cache(): void { echo 'Expired ZIP removed'; }",
    'function build_download_manifest(string $item): string { return $item; }',
    '',
].join('\n');
const manifestChange=manifestSource.replace('function owner_entry()',
    "use function Gallery\\Core\\is_dng_image_path;\nfunction owner_entry()")
    .replace('return $item;', "return is_dng_image_path($item) ? '' : $item;");
const manifestPath='app/services/downloads.php';
const originalManifest=phpRuntimeFixture(manifestSource,"<?php owner_entry();\n",manifestPath);
const proposedManifest=phpRuntimeFixture(manifestChange,"<?php owner_entry();\n",manifestPath);
assert.equal(originalManifest.archive.projections.get(manifestPath).identity,
    proposedManifest.archive.projections.get(manifestPath).identity,
    'A manifest-only alias and body change preserve the selected ZIP cleanup identity.');
const appendedViewFunction="function extra_download_control(): void { echo 'Download'; }\n";
const extendedManifest=phpRuntimeFixture(manifestSource+'\n'+appendedViewFunction,
    "<?php owner_entry();\n",manifestPath);
assert.equal(extendedManifest.archive.projections.get(manifestPath).identity,
    originalManifest.archive.projections.get(manifestPath).identity,
    'A closed graph can prove an appended function declaration unobserved by the workload.');
const observedManifest=manifestSource.replace('cleanup_zip_cache();',
    "cleanup_zip_cache(); function_exists('extra_download_control');");
const identityWithObservedName=source=>phpRuntimeFixture(source,"<?php owner_entry();\n",manifestPath)
    .archive.projections.get(manifestPath).identity;
assert.notEqual(identityWithObservedName(observedManifest),
    identityWithObservedName(observedManifest+'\n'+appendedViewFunction),
    'A reachable existence probe makes the declaration binding significant.');
const schemaObserverFixture=`<?php
namespace Gallery\\Services;
function &schema_inspection_query_executor_override(): mixed {
    static $executor = null;
    return $executor;
}
function schema_inspection_probe(): bool {
    $override = &schema_inspection_query_executor_override();
    return is_callable($override);
}
function schema_inspection_install_override(?callable $executor): void {
    $override = &schema_inspection_query_executor_override();
    $override = $executor;
}
`;
const schemaObserverWorkload='<?php \\Gallery\\Services\\schema_inspection_probe();';
const schemaObservedDeclaration='function independent_renderer(): void {}\n';
const schemaObserverIdentity=(source,workload)=>phpRuntimeFixture(source,workload,schemaCallbacksPath)
    .archive.projections.get(schemaCallbacksPath).identity;
assert.equal(schemaObserverIdentity(schemaObserverFixture,schemaObserverWorkload),
    schemaObserverIdentity(schemaObserverFixture+schemaObservedDeclaration,schemaObserverWorkload),
    'An observation-only call whose selected holder has no writer cannot see added declarations.');
const schemaWriterWorkload="<?php \\Gallery\\Services\\schema_inspection_install_override('Gallery\\Services\\independent_renderer');"
    +' \\Gallery\\Services\\schema_inspection_probe();';
assert.notEqual(schemaObserverIdentity(schemaObserverFixture,schemaWriterWorkload),
    schemaObserverIdentity(schemaObserverFixture+schemaObservedDeclaration,schemaWriterWorkload),
    'A reached writer of a callable string restores the declaration-observer boundary.');
assert.notEqual(originalManifest.archive.projections.get(manifestPath).identity,
    identityWithObservedName(manifestSource+"\nif (getenv('ACTIVATE')) { "+appendedViewFunction+"}\n"),
    'A conditional declaration keeps its executable installation effect.');
assert.notEqual(originalManifest.archive.projections.get(manifestPath).identity,
    identityWithObservedName(manifestSource+"\nif (getenv('ACTIVATE')) "+appendedViewFunction),
    'A declaration whose preceding condition is unbraced cannot prove unconditional load effects.');
const lineSensitiveSources=phpRuntimeFixture(manifestSource.replace("echo 'Expired ZIP removed';",'echo __LINE__;'),
    "<?php owner_entry();\n",manifestPath);
assert.equal(lineSensitiveSources.archive.projections.get(manifestPath).identity,
    manifestSource.replace("echo 'Expired ZIP removed';",'echo __LINE__;'),
    'Reachable __LINE__ retains the original source identity.');

const translationSources=new Map([['app/services/admin_log_archive_retention.php',{
    source:"<?php $label=t('archive.done'); $fallback=t('archive.done.one');\n",
    evidence:['literal translation lookup'],
}]]);
const jsonTranslations=bytes=>trustedTranslationCatalogInputs({sources:translationSources,
    catalogPaths:['app/lang/en.json'],read:path=>path==='app/lang/en.json'?bytes:null});
const translationBase=jsonTranslations(JSON.stringify({
    'archive.done':'Done','archive.done.one':'One item','archive.done.few':'Few items',
    'unrelated.label':'Unrelated',
}));
const translationChange=jsonTranslations(JSON.stringify({
    'archive.done':'Complete','archive.done.one':'One item','archive.done.few':'Few items',
    'unrelated.label':'Unrelated',
}));
const translationDisjoint=jsonTranslations(JSON.stringify({
    'archive.done':'Done','archive.done.one':'One item','archive.done.few':'Few items',
    'unrelated.label':'A longer unrelated translation',
}));
assert.notEqual(translationBase.byPath['app/lang/en.json'].effective_digest,
    translationChange.byPath['app/lang/en.json'].effective_digest,
    'A changed statically referenced translation changes the effective owner fingerprint.');
assert.equal(translationBase.byPath['app/lang/en.json'].effective_digest,
    translationDisjoint.byPath['app/lang/en.json'].effective_digest,
    'An unused translation edit does not alter a proven fixed-key workload identity.');
assert.equal(translationBase.byPath['app/lang/en.json'].cost.mode,'json-native-fallback',
    'Non-maintained JSON formatting records the production native fallback loader.');
assert.deepEqual(translationBase.unresolved,[]);
const lookupProjection=source=>trustedTranslationCatalogInputs({
    sources:new Map([['app/services/aliased_translation_lookup.php',{source,evidence:[]}]]),
    catalogPaths:['app/lang/en.json'],
    read:path=>path==='app/lang/en.json'?JSON.stringify({
        'archive.done':'Done','archive.other':'Other',
    }):null,
}).byPath['app/lang/en.json'];
const aliasProjection=lookupProjection("<?php\nuse function Gallery\\Translation\\t as tr;\ntr('archive.done');\n");
assert.match(aliasProjection.reason,/source-proven lookup values/,
    'An aliased imported t() call retains its literal catalog key proof.');
const directValueProjection=lookupProjection("<?php translation_catalog_value('en', 'archive.done');\n");
assert.match(directValueProjection.reason,/source-proven lookup values/,
    'Direct literal translation_catalog_value calls bind the selected catalog entry.');
const loadedKeyProjection=lookupProjection("<?php\n$key='archive.done';\n$catalog=translation_load_language('en');\necho $catalog[$key];\n");
assert.match(loadedKeyProjection.reason,/source-proven lookup values/,
    'A source-proven local key into a loaded language dictionary binds that entry.');
const iteratedDictionaryProjection=lookupProjection("<?php\nforeach (translation_load_language('en') as $entry) { echo $entry; }\n");
assert.match(iteratedDictionaryProjection.reason,/full catalog bytes bound/,
    'Returning or iterating an entire loaded language dictionary binds all catalog bytes.');
const dynamicTranslations=trustedTranslationCatalogInputs({
    sources:new Map([['app/services/admin_log_archive_retention.php',{
        source:'<?php $label=t($translationKey);',evidence:[],
    }]]),catalogPaths:['app/lang/en.json'],
    read:path=>path==='app/lang/en.json'?JSON.stringify({'archive.done':'Done'}):null,
});
assert.match(dynamicTranslations.byPath['app/lang/en.json'].reason,
    /admin_log_archive_retention\.php:1.*dynamic .* key expression.*full catalog bytes/,
    'Computed translation lookup reports its source location and binds complete catalog bytes.');
const dynamicAssignmentSources=new Map([['app/services/admin_log_archive_retention.php',{
    source:"<?php $key = $_GET['key']; $label = t($key);",evidence:[],
}]]);
const dynamicAssignment=trustedTranslationCatalogInputs({sources:dynamicAssignmentSources,
    catalogPaths:['app/lang/en.json'],read:path=>path==='app/lang/en.json'
        ?JSON.stringify({'archive.done':'Done'}):null});
const changedDynamicAssignment=trustedTranslationCatalogInputs({sources:dynamicAssignmentSources,
    catalogPaths:['app/lang/en.json'],read:path=>path==='app/lang/en.json'
        ?JSON.stringify({'archive.done':'A changed full source fallback'}):null});
assert.match(dynamicAssignment.byPath['app/lang/en.json'].reason,/dynamic .*key expression/,
    'A local request-derived key stays unresolved with a path-and-line diagnostic.');
assert.notEqual(dynamicAssignment.byPath['app/lang/en.json'].effective_digest,
    changedDynamicAssignment.byPath['app/lang/en.json'].effective_digest,
    'An unproven dynamic lookup binds complete catalog bytes.');
const wrapperExpression=trustedTranslationCatalogInputs({
    sources:new Map([['app/services/admin_log_archive_retention.php',{
        source:"<?php function archiveLabel($key): string { return t($key); }\n"
            +"$label = archiveLabel($_GET['key']);",evidence:[],
    }]]),catalogPaths:['app/lang/en.json'],
    read:path=>path==='app/lang/en.json'?JSON.stringify({'archive.done':'Done'}):null,
});
assert.match(wrapperExpression.byPath['app/lang/en.json'].reason,/dynamic .* key expression/,
    'A dynamic caller expression cannot inherit the wrapper’s narrow key proof.');
const ternaryTranslations=trustedTranslationCatalogInputs({
    sources:new Map([['app/services/admin_log_archive_retention.php',{
        source:"<?php function archiveLabel($plural): string {\n"
            +"$key = $plural ? 'archive.done.one' : 'archive.done'; return t($key);\n}",
        evidence:[],
    }]]),catalogPaths:['app/lang/en.json'],
    read:path=>path==='app/lang/en.json'?JSON.stringify({
        'archive.done':'Done','archive.done.one':'One item','archive.done.few':'Few items',
    }):null,
});
assert.match(ternaryTranslations.byPath['app/lang/en.json'].reason,/source-proven lookup values/,
    'A finite local literal branch projects its exact translation keys.');
const phpTranslationInputs=trustedTranslationCatalogInputs({
    sources:translationSources,catalogPaths:['app/lang/en.php'],
    read:path=>path==='app/lang/en.php'?"<?php return ['archive.done' => 'Done'];\n":null,
});
assert.equal(phpTranslationInputs.byPath['app/lang/en.php'].cost.mode,'php-literal');
assert.match(phpTranslationInputs.byPath['app/lang/en.php'].reason,/source-proven lookup values/);
const invalidTranslationInputs=trustedTranslationCatalogInputs({
    sources:translationSources,catalogPaths:['app/lang/en.json'],
    read:path=>path==='app/lang/en.json'?'<?php unexpected();':null,
});
assert.match(invalidTranslationInputs.byPath['app/lang/en.json'].reason,/not proven inert/,
    'Unparseable catalog bytes remain bound rather than being evaluated or projected.');
const archiveRendererPath='app/services/admin_log_archives.php';
const translationLoaderPath='app/services/translations.php';
const productionTranslationLoader=readFileSync(new URL('../'+translationLoaderPath,import.meta.url),'utf8');
const productionTranslationSources=new Map([
    [archiveRendererPath,{source:readFileSync(new URL('../'+archiveRendererPath,import.meta.url),'utf8'),evidence:[]}],
    [translationLoaderPath,{source:'<?php\n'+phpFunctionSource(productionTranslationLoader,'t'),evidence:[]}],
    ['tests/archive_translation_lookup.php',{
        source:"<?php t('admin.logs.archive.html.log_id');\n",evidence:[],
    }],
]);
const productionCatalogPath='app/lang/en.json';
const productionCatalogBytes=readFileSync(new URL('../'+productionCatalogPath,import.meta.url),'utf8');
const productionCatalogValues=JSON.parse(productionCatalogBytes);
const productionTranslationSourceText=[...productionTranslationSources.values()]
    .map(projection=>projection.source).join('\n');
const productionUsedKey='admin.logs.archive.html.log_id';
const productionUnusedKey='app_linking.start.title';
assert.ok(Object.hasOwn(productionCatalogValues,productionUnusedKey)
    && !productionTranslationSourceText.includes(productionUnusedKey),
    'Actual archive loader fixture has an unused translation control.');
const productionCatalogFingerprint=bytes=>trustedTranslationCatalogInputs({
    sources:productionTranslationSources,catalogPaths:[productionCatalogPath],
    read:path=>path===productionCatalogPath?bytes:null,
}).byPath[productionCatalogPath].effective_digest;
const editCatalogValue=(key,value)=>productionCatalogBytes.replace(
    `${JSON.stringify(key)}: ${JSON.stringify(productionCatalogValues[key])}`,
    `${JSON.stringify(key)}: ${JSON.stringify(value)}`);
assert.ok(productionTranslationSources.get(archiveRendererPath).source.includes(productionUsedKey),
    'The chosen key is present in the real archive HTML renderer.');
assert.equal(productionCatalogFingerprint(productionCatalogBytes),
    productionCatalogFingerprint(editCatalogValue(productionUnusedKey,
        productionCatalogValues[productionUnusedKey].replace(/^./,'X'))),
    'Real archive translation inputs ignore a same-envelope edit to an unused catalog value.');
assert.notEqual(productionCatalogFingerprint(productionCatalogBytes),
    productionCatalogFingerprint(editCatalogValue(productionUsedKey,'X'.repeat(
        productionCatalogValues[productionUsedKey].length))),
    'Real archive renderer keys bind catalog values consumed by the workload.');
const boundaryTranslations=trustedTranslationCatalogInputs({sources:translationSources,
    catalogPaths:['app/lang/en.json'],read:path=>path==='app/lang/en.json'
        ?JSON.stringify(Object.fromEntries(Array.from({length:1025},(_item,index)=>[
            index===0?'archive.done':`unused.${index}`,index===0?'Done':'x',
        ]))):null});
assert.notEqual(translationBase.byPath['app/lang/en.json'].effective_digest,
    boundaryTranslations.byPath['app/lang/en.json'].effective_digest,
    'Crossing a real 1024-entry loader chunk boundary changes the projected cost.');

const auditInputs={
    'scripts/audit_registry.php':readFileSync(new URL('../scripts/audit_registry.php',import.meta.url),'utf8'),
    'scripts/audit.php':readFileSync(new URL('../scripts/audit.php',import.meta.url),'utf8'),
    'scripts/audit_php_registry.php':readFileSync(new URL('../scripts/audit_php_registry.php',import.meta.url),'utf8'),
    'scripts/audit_winapp.php':readFileSync(new URL('../scripts/audit_winapp.php',import.meta.url),'utf8'),
    'scripts/audit_route_performance.php':readFileSync(new URL('../scripts/audit_route_performance.php',import.meta.url),'utf8'),
    'scripts/audit_performance_registry.php':readFileSync(new URL('../scripts/audit_performance_registry.php',import.meta.url),'utf8'),
    'scripts/audit_route_probe_registry.php':readFileSync(new URL('../scripts/audit_route_probe_registry.php',import.meta.url),'utf8'),
};
const auditRead=overrides=>path=>overrides[path]??auditInputs[path]??null;
const archiveAudit=capacityAuditProjection(auditRead({}),'archive');
const exportAudit=capacityAuditProjection(auditRead({}),'export');
const auditIdentity=projection=>JSON.stringify([...projection]);
const releaseHelper='scripts/release_qualification_lib.php';
const launcherPath='scripts/audit.php';
const registryPath='scripts/audit_registry.php';
const registryBytes=auditInputs[registryPath];
const spread='...$sourcePreflight,';
assert.ok(registryBytes.includes(spread),'Current source exercises the standalone preflight list binding.');
for (const [owner,projection] of [['archive',archiveAudit],['export',exportAudit]]) {
    assert.equal(projection.get(registryPath).identity.row.owner,owner);
    assert.ok(projection.get(launcherPath).imports.includes(releaseHelper),
        'The current diagnostic profile rewrite conservatively retains the release import.');
    assert.equal(projection.get(launcherPath).imports.filter(path=>
        path==='scripts/audit_local_progress.php').length,1,
    'Repeated canonical require_once sites retain one dependency edge.');
}

// The last authored historical fixture revision retains the automatic gate,
// its disposable launcher, and the original positive release-guard proof.
const historicalAuditSha='6a659cc52fbe2c2dc0e9586655139a340737bb17';
const historicalAuditInputs=Object.fromEntries(Object.keys(auditInputs)
    .map(path=>[path,historicalFixtureBlob(path)]));
const readHistoricalAudit=overrides=>path=>overrides[path]??historicalAuditInputs[path]??null;
for (const owner of policy.owners) {
    const projection=capacityAuditProjection(readHistoricalAudit({}),owner);
    assert.equal(projection.get(launcherPath).imports.includes(releaseHelper),false,
        'The historical authority proves release-only qualification unreachable for explicit capacity suites.');
}
const broadenedReleaseGuard=historicalAuditInputs[launcherPath].replace(
    "$profileLabel === 'release'","$profileLabel !== 'release'");
const broadenedAudit=capacityAuditProjection(readHistoricalAudit({
    'scripts/audit.php':broadenedReleaseGuard,
}),'archive');
assert.ok(broadenedAudit.get('scripts/audit.php').imports.includes(
    'scripts/release_qualification_lib.php'),
'Broadening the release-only guard makes its imported source a capacity policy input.');
const suiteLabelOutsideBranch=historicalAuditInputs[launcherPath]
    .replace("    $profileLabel = 'suite:' . $options['suite'];\n",'')
    .replace("} else {\n    if (!isset($profiles[$profile])",
        "} else {\n    $profileLabel = 'suite:' . $options['suite'];\n    if (!isset($profiles[$profile])");
assert.ok(capacityAuditProjection(readHistoricalAudit({'scripts/audit.php':suiteLabelOutsideBranch}),
    'archive').get('scripts/audit.php').imports.includes('scripts/release_qualification_lib.php'),
    'A suite label moved outside its nonnull suite branch cannot prove release code unreachable.');
const extraAuditInclude=auditInputs['scripts/audit.php'].replace(
    "require_once __DIR__ . '/audit_lib.php';",
    "require_once __DIR__ . '/audit_lib.php';\ninclude_once __DIR__ . '/audit_capacity_extra.php';",
);
assert.ok(capacityAuditProjection(auditRead({'scripts/audit.php':extraAuditInclude}),
    'archive').get('scripts/audit.php').imports.includes('scripts/audit_capacity_extra.php'),
    'A literal include_once is a binding audit runner input.');
assert.throws(()=>capacityAuditProjection(auditRead({'scripts/audit.php':extraAuditInclude.replace(
    "'/audit_capacity_extra.php';","'/audit_capacity_extra.php' . $suffix;",
)}),'archive'),/BLOCKED audit runner contains a dynamic direct include/,
'A literal prefix cannot hide a computed import suffix.');
assert.throws(()=>capacityAuditProjection(auditRead({'scripts/audit.php':extraAuditInclude.replace(
    "'/audit_capacity_extra.php';","'/release_qualification_lib.php';",
)}),'archive'),/BLOCKED audit runner repeats a direct include/,
'The proven release guard cannot hide a second reachable include of the same file.');
assert.throws(()=>capacityAuditProjection(auditRead({'scripts/audit.php':extraAuditInclude.replace(
    '$registry = require $registryPath;',"$registryPath = getenv('REGISTRY_OVERRIDE');\n$registry = require $registryPath;",
)}),'archive'),/BLOCKED audit runner contains a dynamic direct include/,
'A competing registry path binding cannot inherit proof from the original literal assignment.');
const mixedProgressInclude=auditInputs[launcherPath].replace(
    "require_once __DIR__ . '/audit_local_progress.php';",
    "require __DIR__ . '/audit_local_progress.php';",
);
assert.throws(()=>capacityAuditProjection(auditRead({[launcherPath]:mixedProgressInclude}),'archive'),
    /BLOCKED audit runner repeats a direct include/,'A non-once site cannot inherit require_once semantics.');
const literalConcatenation=registryBytes.replace(spread,`${spread} 'unit' . '-suffix',`);
assert.notEqual(literalConcatenation,registryBytes);
assert.equal(auditIdentity(capacityAuditProjection(auditRead({[registryPath]:literalConcatenation}),
    'archive')),auditIdentity(archiveAudit),'String-literal concatenation remains valid in an ordinary profile.');
const invalidSpreads=[
    [registryBytes.replace(spread,'...$computed,'),/unsupported array spread/],
    [registryBytes.replace(spread,'...$sourcePreflight(),'),/unsupported array spread/],
    [registryBytes.replace(spread,'').replace("'log-archive-capacity' => [",
        "'log-archive-capacity' => [ ...$sourcePreflight,"),/unsupported array spread/],
    [registryBytes.replace("'source-documentation-changed',","'hidden' => 'source-documentation-changed',"),
        /unkeyed literal list/],
    [registryBytes.replace("'source-documentation-changed',",'build_preflight(),'),/only literal strings/],
    [registryBytes.replace("'source-documentation-changed',",'"$dynamicSuite",'),/only literal strings/],
    [registryBytes.replace(spread,`${spread} 'unit' . $suffix,`),/concatenation is not string-literal-only/],
];
for (const [bytes,diagnostic] of invalidSpreads) {
    assert.notEqual(bytes,registryBytes,'The unsupported registry syntax is present in the input override.');
    assert.throws(()=>capacityAuditProjection(auditRead({[registryPath]:bytes}),'archive'),diagnostic);
}
const unsupportedRegistryRead=auditRead({[registryPath]:invalidSpreads[0][0]});
for (const owner of policy.owners) {
    const inputs=capacityPolicyInputs(unsupportedRegistryRead,Object.keys(auditInputs),owner);
    assert.equal(inputs.projections.has(registryPath),false);
    assert.match(inputs.fallbacks.get(registryPath),/unsupported array spread/,
        'An unsupported registry keeps its full-source fallback and diagnostic.');
}
const ordinaryRegistry=registryBytes
    .replace("'website_tests' => [\n", "'website_tests' => [\n        'new_ordinary_website_test.mjs' => ['browser' => true],\n")
    .replace("        'project_website_test.mjs' => ['browser' => true, 'timeout' => 180],\n",'')
    .replace("'timeout' => 240, 'serial' => true,", "'timeout' => 241, 'serial' => true,")
    .replace("'gallery_visit_progress_test.mjs' => [],",
        "'gallery_visit_progress_renamed_test.mjs' => [], 'new_ordinary_browser_test.mjs' => [],")
    .replace("'runtime_module_plan_test.php',",
        "'runtime_module_plan_renamed_test.php', 'new_ordinary_test.php',")
    .replace("'winapp',\n        ],\n        // Runtime compatibility", "'winapp',\n            'winapp-new-suite',\n        ],\n        // Runtime compatibility");
assert.notEqual(ordinaryRegistry,registryBytes,
    'The ordinary suite matrix fixture applies additions, removals, renames and timeout edits.');
assert.match(ordinaryRegistry,/winapp-new-suite/);
assert.match(ordinaryRegistry,/gallery_visit_progress_renamed_test\.mjs/);
assert.match(ordinaryRegistry,/new_ordinary_browser_test\.mjs/);
assert.match(ordinaryRegistry,/runtime_module_plan_renamed_test\.php/);
assert.match(ordinaryRegistry,/new_ordinary_test\.php/);
const ordinaryWebsiteSection=ordinaryRegistry.split("'website_tests' => [")[1].split("'node_tests' => [")[0];
const ordinaryRequiredPhpSection=ordinaryRegistry.split("'hosted_full_required_php_tests' => [")[1]
    .split("'hosted_full_required_database_php_tests' => [")[0];
assert.doesNotMatch(ordinaryWebsiteSection,/project_website_test\.mjs/);
assert.doesNotMatch(ordinaryRequiredPhpSection,/runtime_module_plan_test\.php/);
assert.equal(auditIdentity(capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':ordinaryRegistry,
    'scripts/audit.php':auditInputs['scripts/audit.php'].replace(
        'function audit_run_php_regression(', '// harmless launcher comment\nfunction audit_run_php_regression('),
}),'archive')),auditIdentity(archiveAudit),
'Ordinary WinApp, PHP, browser and Node registry edits remain disjoint from capacity admission.');
const changedArchiveRegistry=registryBytes
    .replace("'routine_workload' => 1502,","'routine_workload' => 1503,")
    .replace("'timeout' => 1200,","'timeout' => 1201,");
const archiveWorkloadEdit=capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':changedArchiveRegistry,
}),'archive');
assert.notEqual(auditIdentity(archiveWorkloadEdit),auditIdentity(archiveAudit),
'Selected owner workload changes are part of the central audit fingerprint.');
assert.equal(auditIdentity(capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':changedArchiveRegistry,
}),'export')),auditIdentity(exportAudit),
    'An archive workload edit does not alter export-owned audit input identity.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':auditInputs['scripts/audit_registry.php']
        .replace("'workload' => 200000,","'workload' => workload_for_archive(),"),
}),'archive'),/BLOCKED/,'Dynamic selected workload rows fail closed.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':auditInputs['scripts/audit_registry.php'].replace(
        "        'log-archive-capacity' => [", "        'log-archive-capacity' => [\n            'owner' => 'archive',"),
}),'archive'),/BLOCKED/,'Duplicate selected owner rows fail closed.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':registryBytes.replace("'log-export-capacity' => [",
        "'log-archive-capacity' => null,\n        'log-export-capacity' => ["),
}),'archive'),/BLOCKED/,'A duplicate selected capacity key with a scalar override fails closed.');
const nullSelectedRequirement=registryBytes.replace(
    /        'admin_log_archive_scheduler_database_test\.php' => \[\n[\s\S]*?        \],\n/,
    "        'admin_log_archive_scheduler_database_test.php' => null,\n");
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':nullSelectedRequirement,
}),'archive'),/BLOCKED/,'A selected PHP requirements key with a null value fails closed.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':registryBytes.replace("        'admin_log_export_job_load_test.php' => [",
        "        'admin_log_archive_scheduler_database_test.php' => null,\n"
            +"        'admin_log_export_job_load_test.php' => ["),
}),'archive'),/BLOCKED/,'A duplicate selected PHP requirements key with a scalar override fails closed.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':registryBytes.replace("    'node_tests' => [",
        "    'log_capacity_tests' => null,\n    'node_tests' => ["),
}),'archive'),/BLOCKED/,'A duplicate selected registry section with a scalar override fails closed.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':registryBytes.replace(
        "'extensions' => ['pdo_mysql', 'zip'],",
        "'extensions' => ['pdo_mysql', \"{$dynamicExtension}\"],"),
}),'archive'),/BLOCKED/,'Interpolated PHP requirement strings fail closed.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':registryBytes.replace("'extensions' => ['pdo_mysql', 'zip'],",
        "'extensions' => ['pdo_mysql', <<<EXTENSION\n{$dynamicExtension}\nEXTENSION\n],"),
}),'archive'),/BLOCKED central PHP registry array contains an interpolated string/,
'An interpolating heredoc does not create an inert selected requirement.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':auditInputs['scripts/audit_registry.php']
        .replace("'log-archive-capacity' =>", "'log-archive-capacity-renamed' =>"),
}),'archive'),/BLOCKED/,'Renaming the selected capacity registry key blocks projection.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':auditInputs['scripts/audit_registry.php']
        .replace("'log-archive-capacity' => [", "'unused-suite' => ["),
}),'archive'),/BLOCKED/,'Deleting the selected capacity suite blocks projection.');
assert.throws(()=>capacityAuditProjection(auditRead({
    'scripts/audit_registry.php':registryBytes.replace("'gallery_visit_progress_test.mjs' => [],",
        "'gallery_visit_progress_test.mjs' => [], 'new_ordinary_browser_test.mjs' => [],"),
    'scripts/audit.php':auditInputs['scripts/audit.php'].replace(
        "'--capacity'],","'--capacity-unreviewed'],"),
}),'archive'),/BLOCKED/,
'A harmless ordinary registry change cannot mask a relevant capacity admission mutation.');

const producerWorkflow=historicalFixtureBlob('.github/workflows/gallery-workflows.yml');
const integrationWorkflow=historicalFixtureBlob('.github/workflows/develop-integration.yml');
assert.equal(capacityWorkflowProjection('.github/workflows/gallery-workflows.yml',
    producerWorkflow.replace('Positive production package','Updated production package')),
capacityWorkflowProjection('.github/workflows/gallery-workflows.yml',producerWorkflow),
'An independent release-package job edit leaves producer capacity inputs unchanged.');
const capacityConditionedPackage=producerWorkflow.replace('  production-package:\n    needs: preflight',
    "  production-package:\n    needs: preflight\n    if: ${{ success() || inputs.log_capacity == 'archive' }}");
assert.notEqual(capacityWorkflowProjection('.github/workflows/gallery-workflows.yml',capacityConditionedPackage),
    capacityWorkflowProjection('.github/workflows/gallery-workflows.yml',
        capacityConditionedPackage.replace('Positive production package','Updated production package')),
    'An explicit disjunction that can run after a skipped dependency binds the complete job.');
for (const command of [
    'node "$CAPACITY_HELPER" plan',
    'exec node "$CAPACITY_HELPER" scripts/gallery_workflow_ci.php',
    'node --input-type=module "$CAPACITY_HELPER"',
]) {
    const computedLaunch=producerWorkflow.replace('run: php scripts/gallery_workflow_ci.php "--log-capacity=${CAPACITY_OWNER}"',
        'run: '+command);
    assert.notEqual(computedLaunch,producerWorkflow);
    assert.throws(()=>capacityWorkflowImports('.github/workflows/gallery-workflows.yml',computedLaunch),
        /BLOCKED computed repository executable path/,'A computed capacity entrypoint blocks closure proof.');
}
const changedProducerCapacity=producerWorkflow.replace(
    /(^  log-capacity:\n[\s\S]*?^  real-database-browser:)/m,
    block=>block.replace('timeout-minutes: 25','timeout-minutes: 26'));
assert.notEqual(capacityWorkflowProjection('.github/workflows/gallery-workflows.yml',
    changedProducerCapacity),
capacityWorkflowProjection('.github/workflows/gallery-workflows.yml',producerWorkflow),
'A relevant capacity job timeout change invalidates its workflow fingerprint.');
assert.equal(capacityWorkflowProjection('.github/workflows/develop-integration.yml',
    integrationWorkflow.replace('Retry integrated source cleanup',
        'Updated source cleanup display label')),
capacityWorkflowProjection('.github/workflows/develop-integration.yml',integrationWorkflow),
'An independent cleanup display edit leaves protected capacity authority unchanged.');
assert.notEqual(capacityWorkflowProjection('.github/workflows/develop-integration.yml',
    integrationWorkflow.replace('timeout-minutes: 30','timeout-minutes: 31')),
capacityWorkflowProjection('.github/workflows/develop-integration.yml',integrationWorkflow),
'A relevant protected capacity verification timeout changes its workflow fingerprint.');
const capacityJobWithInlineImport=integrationWorkflow.replace(
    "          import {appendFileSync} from 'node:fs';",
    "          import './scripts/inline-capacity-helper.mjs';\n"
        +"          import {appendFileSync} from 'node:fs';");
assert.ok(capacityWorkflowImports('.github/workflows/develop-integration.yml',
    capacityJobWithInlineImport).includes('scripts/inline-capacity-helper.mjs'),
'Static side-effect imports in a selected capacity job remain dependency inputs.');
const integrationPath='.github/workflows/develop-integration.yml';
const legacyPlanTest='tests/runtime_plan_ratchet_test.php';
const installedPlanSource=path=>path==='.github/scripts/runtime-plan-admission.mjs';
assert.ok(capacityWorkflowImports(integrationPath,integrationWorkflow).includes(legacyPlanTest),
    'Without immutable installed authority evidence, the legacy plan test remains a dependency.');
assert.equal(capacityWorkflowImports(integrationPath,integrationWorkflow,installedPlanSource)
    .includes(legacyPlanTest),false,'The installed comparator proves the legacy bootstrap invocation unreachable.');
assert.ok(capacityWorkflowImports(integrationPath,integrationWorkflow.replace(
    'git archive "${DEVELOP_SHA}" | tar -x -C "${authority}"',
    'git archive "${GITHUB_SHA}" | tar -x -C "${authority}"',
),installedPlanSource).includes(legacyPlanTest),
'Changing the archived authority revision invalidates the branch exclusion proof.');
assert.throws(()=>capacityWorkflowImports('.github/workflows/develop-integration.yml',
    integrationWorkflow.replace("          import {appendFileSync} from 'node:fs';",
        "          import '../outside.mjs';\n          import {appendFileSync} from 'node:fs';")),
/BLOCKED workflow import escapes/,
'A selected capacity job import escaping the repository root blocks projection.');
const capacityFixtureSources=new Map([
    'scripts/gallery_workflow_run.php',
    'tests/support/gallery_workflow_fixture.php',
    'tests/support/gallery_workflow_router.php',
    'tests/support/gallery_workflow_seed.php',
    'tests/support/gallery_workflow_safety.php',
].map(path=>[path,historicalFixtureBlob(path)]));
const capacityFixtureRead=overrides=>path=>overrides?.get(path)??capacityFixtureSources.get(path)??null;
const smallCapacityRoot='<?php\nfunction capacity_fixture_root(): void {}\n';
const healthPrefix=capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?smallCapacityRoot:capacityFixtureRead()(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens);
assert.ok(healthPrefix && healthPrefix.source.length
    < capacityFixtureSources.get('tests/support/gallery_workflow_router.php').length,
'The healthy startup request proves a bounded executable prefix before application dispatch.');
const currentFixtureSource=capacityFixtureSources.get('tests/support/gallery_workflow_fixture.php');
const deploymentEntry='deployment-sample.php';
const deploymentPage=[
    '<?php declare(strict_types=1);',
    "$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';",
    '?><!doctype html><html><body><main>Setup</main></body></html>',
].join('\n');
const deploymentPresentation=deploymentPage.replace('<main>', '<main class="ui-surface">');
assert.ok(isStandaloneDeploymentPage(deploymentPage,deploymentEntry)
    && isStandaloneDeploymentPage(deploymentPresentation,deploymentEntry),
'Both sides independently prove an HTTP deployment page even when its presentation changes.');
assert.equal(isStandaloneDeploymentPage(deploymentPage.replace('?>','require $unknownSource; ?>'),deploymentEntry),
    false,'A deployment page with unresolved PHP loading remains outside the proof.');
assert.equal(isStandaloneDeploymentPage('<?php return ["key" => "value"];',deploymentEntry),false,
    'A root configuration/data file is not a standalone deployment request.');
const deploymentCopy=capacityFixtureCopiedRootEntries(capacityFixtureRead(),phpCapacityTokens);
assert.deepEqual(deploymentCopy,new Set(['index.php']),
    'Fixture excludes other root entries through its proved directory-copy boundary.');
const extraRootCopy=currentFixtureSource.replace(
    "        copy($this->source . '/index.php', $this->directory . '/index.php');",
    "        copy($this->source . '/index.php', $this->directory . '/index.php');\n"
        +`        copy($this->source . '/${deploymentEntry}', $this->directory . '/${deploymentEntry}');`,
);
assert.ok(capacityFixtureCopiedRootEntries(capacityFixtureRead(new Map([
    ['tests/support/gallery_workflow_fixture.php',extraRootCopy],
])),phpCapacityTokens)?.has(deploymentEntry),
'An additional literal root copy is reported as an observable fixture input.');
const safetyPath='tests/support/gallery_workflow_safety.php';
const renamedVerifier=capacityFixtureSources.get(safetyPath).replace('function validateFixture(', 'function otherVerifier(');
assert.equal(capacityFixtureCopiedRootEntries(capacityFixtureRead(new Map([[safetyPath,renamedVerifier]])),
    phpCapacityTokens),null,'The expected ownership guard has to belong to its actual verifier.');
const unverifiedCopy=currentFixtureSource.replace(
    '        validateFixture($this->directory, $this->token);\n        $this->copyApplication();',
    '        if (false) { validateFixture($this->directory, $this->token); $this->copyApplication(); }',
);
assert.equal(capacityFixtureCopiedRootEntries(capacityFixtureRead(new Map([
    ['tests/support/gallery_workflow_fixture.php',unverifiedCopy],
])),phpCapacityTokens),null,'A verifier and copy inside an incompatible conditional do not prove startup.');
const dynamicRootCopy=extraRootCopy.replace(`$this->source . '/${deploymentEntry}'`,"$this->source . '/' . $selectedEntry");
assert.equal(capacityFixtureCopiedRootEntries(capacityFixtureRead(new Map([
    ['tests/support/gallery_workflow_fixture.php',dynamicRootCopy],
])),phpCapacityTokens),null,'A computed source copy leaves the fixture boundary unresolved.');
const deploymentReader='tests/support/deployment_observer.php';
const checkoutFixtureSeed=capacityFixtureSources.get('tests/support/gallery_workflow_seed.php');
assert.equal(fixtureOnlyBootstrap(checkoutFixtureSeed),true,'The seed loads only the validated disposable bootstrap.');
assert.equal(fixtureOnlyBootstrap(checkoutFixtureSeed.replace(
    "require $directory . '/app/bootstrap_full.php';","require dirname(__DIR__, 2) . '/app/bootstrap_full.php';",
)),false,'A direct checkout bootstrap retains the checkout origin.');
assert.match(checkoutRootPhpObservation(deploymentEntry,new Map([[deploymentReader,
    `<?php $source = dirname(__DIR__, 2) . '/${deploymentEntry}'; file_get_contents($source);`,
]]),phpCapacityTokens),/Checkout scope refers to the root entry/,
'A literal checkout observation is retained even when the file reader takes a variable.');
assert.match(checkoutRootPhpObservation(deploymentEntry,new Map([[deploymentReader,
    "<?php file_get_contents(dirname(__DIR__, 2) . '/' . $observed);",
]]),phpCapacityTokens),/Unresolved checkout path/,
'A computed checkout observation keeps the deployment scope unresolved.');
assert.match(checkoutRootPhpObservation(deploymentEntry,new Map([[deploymentReader,
    "<?php $checkout = dirname(__DIR__, 2); $selected = $checkout . '/' . $observed; file_get_contents($selected);",
]]),phpCapacityTokens),/Unresolved checkout path/,
'A computed checkout scope stays observable when bound to local path variables.');
assert.match(checkoutRootPhpObservation(deploymentEntry,new Map([[deploymentReader,
    `<?php require_once dirname(__DIR__, 2) . '/${deploymentEntry}';`,
]]),phpCapacityTokens),/PHP source loads the root entry/,
'A literal checkout load is retained even without an explicit file observation.');
assert.match(checkoutRootPhpObservation(deploymentEntry,new Map([[deploymentReader,
    "<?php include dirname(__DIR__, 2) . '/' . $selectedEntry;",
]]),phpCapacityTokens),/Unresolved PHP loads/,
'A computed checkout include prevents proving the standalone page disjoint.');
assert.equal(checkoutRootPhpObservation(deploymentEntry,new Map([[deploymentReader,
    "<?php file_get_contents(dirname(__DIR__, 2) . '/cache/fixture.json');",
]]),phpCapacityTokens),null,'A literal child file read is independent of the root page.');
const routerSetupStart=currentFixtureSource.indexOf('        $selectedRouter = $routerSource ?? (');
const routerCopyLine="        copy($resolvedRouter, $this->directory . '/router.php');";
const routerSetupEnd=currentFixtureSource.indexOf(routerCopyLine,routerSetupStart)+routerCopyLine.length;
assert.ok(routerSetupStart>=0 && routerSetupEnd>=routerCopyLine.length,
    'The current fixture has one bounded router-source selection and copy.');
const priorFixtureSource=currentFixtureSource.slice(0,routerSetupStart)
    +"        copy(\n            $this->source . '/tests/support/gallery_workflow_router.php',\n"
    +"            $this->directory . '/router.php',\n        );"
    +currentFixtureSource.slice(routerSetupEnd);
const startSignature=priorFixtureSource.indexOf('    public function start(');
const signatureEnd=priorFixtureSource.indexOf('): void',startSignature)+'): void'.length;
assert.ok(startSignature>=0 && signatureEnd>startSignature,
    'The fixture start declaration is present for the historical shape transformation.');
const historicalFixtureSource=priorFixtureSource.slice(0,startSignature)
    +'    public function start(array $phpOptions = []): void'
    +priorFixtureSource.slice(signatureEnd);
assert.notEqual(historicalFixtureSource,priorFixtureSource,
    'The immutable fixture transformation restores the earlier direct-copy signature.');
const historicalPrefix=capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?smallCapacityRoot:capacityFixtureRead(new Map([
        ['tests/support/gallery_workflow_fixture.php',historicalFixtureSource],
    ]))(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens);
assert.equal(historicalPrefix?.source,healthPrefix.source,
    'The exact earlier fixture signature and fixed router copy prove the same bounded health prefix.');
const changedHistoricalDestination=historicalFixtureSource.replace(
    "copy(\n            $this->source . '/tests/support/gallery_workflow_router.php',\n"
        +"            $this->directory . '/router.php',\n        );",
    "copy(\n            $this->source . '/tests/support/gallery_workflow_router.php',\n"
        +"            $this->directory . '/alternate-router.php',\n        );",
);
assert.notEqual(changedHistoricalDestination,historicalFixtureSource,
    'The historical destination negative control changes the exact fixed-copy statement.');
assert.equal(capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?smallCapacityRoot:capacityFixtureRead(new Map([
        ['tests/support/gallery_workflow_fixture.php',changedHistoricalDestination],
    ]))(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens),null,
'Changing the historical router destination prevents the prefix proof.');
const historicalExtraCopy=historicalFixtureSource.replace(
    "        copy(\n            $this->source . '/tests/support/gallery_workflow_router.php',\n"
        +"            $this->directory . '/router.php',\n        );",
    "        copy(\n            $this->source . '/tests/support/gallery_workflow_router.php',\n"
        +"            $this->directory . '/router.php',\n        );\n"
        +"        copy($this->source . '/tests/support/gallery_workflow_router.php', "
        +"$this->directory . '/secondary-router.php');",
);
assert.notEqual(historicalExtraCopy,historicalFixtureSource,
    'The historical extra-copy negative control adds an unproved fixture side effect.');
assert.equal(capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?smallCapacityRoot:capacityFixtureRead(new Map([
        ['tests/support/gallery_workflow_fixture.php',historicalExtraCopy],
    ]))(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens),null,
'An extra historical router copy prevents the fixed-router proof.');
const historicalExtraRequest=historicalFixtureSource.replace(
    '        $identity = curl_exec($probe);',
    "        curl_exec(curl_init($this->url . '/unverified'));\n"
        +'        $identity = curl_exec($probe);',
);
assert.notEqual(historicalExtraRequest,historicalFixtureSource,
    'The historical extra-request negative control adds a second HTTP operation.');
assert.equal(capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?smallCapacityRoot:capacityFixtureRead(new Map([
        ['tests/support/gallery_workflow_fixture.php',historicalExtraRequest],
    ]))(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens),null,
'An extra historical fixture request prevents the fixed-router proof.');
const postHealthEdit=capacityFixtureSources.get('tests/support/gallery_workflow_router.php')
    +'\n// application route after the verified startup return\n';
const postHealthPrefix=capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?smallCapacityRoot:capacityFixtureRead(new Map([
        ['tests/support/gallery_workflow_router.php',postHealthEdit],
    ]))(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens);
assert.equal(postHealthPrefix?.source,healthPrefix.source,
'A route after the health-prefix return stays outside the small startup identity.');
const extraFixtureRequest=capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?"<?php\nfunction capacity_fixture_root(): void { curl_init('https://outside.invalid/'); }\n"
        :capacityFixtureRead()(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens);
assert.equal(extraFixtureRequest,null,
'An additional selected workload request prevents the health-prefix proof.');
const changedHealthPath=capacityFixtureSources.get('tests/support/gallery_workflow_router.php')
    .replace("/__workflow_' . $token . '/health", "/__workflow_' . $token . '/other");
assert.equal(capacityFixtureRouterPrefix(path=>path==='tests/capacity_fixture_root.php'
    ?smallCapacityRoot:capacityFixtureRead(new Map([
        ['tests/support/gallery_workflow_router.php',changedHealthPath],
    ]))(path),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens),null,
'Changing the startup health destination blocks the health-prefix proof.');
const alteredLauncher=capacityFixtureSources.get('scripts/gallery_workflow_run.php').replace(
    "$routeProbeLabel = '';","$mode = '--route-probes';\n    $routeProbeLabel = '';");
const socketRequest=capacityFixtureSources.get('tests/support/gallery_workflow_fixture.php').replace(
    'fclose($socket);','fwrite($socket, $request); fclose($socket);');
for (const [path,source] of [
    ['scripts/gallery_workflow_run.php',alteredLauncher],
    ['tests/support/gallery_workflow_fixture.php',socketRequest],
]) {
    const read=capacityFixtureRead(new Map([[path,source]]));
    assert.equal(capacityFixtureRouterPrefix(name=>name==='tests/capacity_fixture_root.php'
        ?smallCapacityRoot:read(name),new Set(['tests/capacity_fixture_root.php']),phpCapacityTokens),null,
    'A changed launcher selector or startup socket operation blocks the health-prefix proof.');
}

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

/** Read an immutable source file from the archived capacity fixture revision.
 * @param {string} path Canonical repository-relative path.
 * @returns {string} Complete source blob from the pinned fixture revision.
 */
function historicalFixtureBlob(path) {
    const repositoryRoot=fileURLToPath(new URL('../',import.meta.url));
    return fixtureGit(repositoryRoot,'git',['show',`${historicalAuditSha}:${path}`]);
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
        deploymentEntry,
    ];
    const compactImpactBlobs=new Map([
        ['app/bootstrap/configuration.php','<?php\n'],['app/bootstrap/dispatch.php','<?php\n'],
        ['app/bootstrap/maintenance.php','<?php\n'],['app/bootstrap/request.php','<?php\n'],
        ['app/bootstrap/routing.php','<?php\n'],['app/bootstrap/session.php','<?php\n'],
        ['app/bootstrap/viewer_identity_context.php','<?php\n'],['app/helpers_request.php','<?php\n'],
        ['app/release_file_policy.php','<?php\n'],['app/services/updates_path_safety.php','<?php\n'],
        ['app/services/updates_request.php','<?php\n'],
        ['tests/request_scheduler_test.php','<?php\n'],
        ['tests/gallery_publication_local_time_test.mjs','// registered ordinary Node regression fixture\n'],
        // The real registry selects these paths. The compact blobs keep the
        // exact shared fixture edge and let this matrix test path admissions.
        ['tests/admin_log_archive_scheduler_database_test.php',
            "<?php require_once __DIR__ . '/support/gallery_workflow_fixture.php';\n"],
        ['tests/admin_log_export_job_load_test.php',
            "<?php require_once __DIR__ . '/support/gallery_workflow_fixture.php';\n"],
        ['tests/support/gallery_workflow_fixture.php',
            "<?php require_once __DIR__ . '/gallery_workflow_safety.php';\n"],
        ['tests/support/gallery_workflow_safety.php','<?php\n'],
        ['app/lang/en.php',"<?php return ['fixture.key' => 'Fixture'];\n"],
        ['app/lang/en.json','{"fixture.key":"Fixture"}\n'],
        ['public/assets/styles.css','/* immutable style fixture */\n'],
        ['docs/PRODUCTION_RELIABILITY.md','Capacity impact fixture documentation.\n'],
        ['app/core-manifest.json','{"version": "1.0.0"}\n'],
        [deploymentEntry,deploymentPage],
    ]);
    for (const path of fixturePaths) {
        let bytes=compactImpactBlobs.get(path)??historicalFixtureBlob(path);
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
    const immutableGitReads=new Map();
    const fixtureExecute=(file,args)=>{
        // Every classifier argument here names immutable commits or objects.
        // Read shared blobs and the common base once across this matrix.
        const key=JSON.stringify([file,args]);
        if (!immutableGitReads.has(key)) immutableGitReads.set(key,fixtureGit(impactRoot,file,args));
        return immutableGitReads.get(key);
    };
    const scenario=(label,edits={},deletions=[])=>{
        const scenarioStarted=performance.now();
        const candidate=fixtureCommit(impactRoot,fixtureBase,label,edits,deletions);
        const result=readCapacityImpact(fixtureBase,candidate,fixtureExecute);
        if (process.env.DEBUG_CAPACITY_SCENARIOS==='1') {
            process.stderr.write(`SCENARIO ${label} ${Math.round(performance.now()-scenarioStarted)}ms\n`);
        }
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
    const navigationEdit=emptyCases.find(([label])=>label==='PR 493 navigation mapping')[1];
    const assertPathOwners=(result,path,owners,label)=>{
        const change=result.impact.changes.find(row=>row.path===path);
        assert.ok(change,label+' retains its exact changed-path row: '+path);
        assert.deepEqual(change.owners,owners,label+' preserves the original owner decision for '+path);
    };
    const rootWithoutStartup=scenario('root deployment presentation with unproved startup',{
        [deploymentEntry]:deploymentPresentation,
    });
    assertPathOwners(rootWithoutStartup,deploymentEntry,['archive','export'],'missing fixture boundary');
    assert.deepEqual(rootWithoutStartup.impact.unresolved_paths,[deploymentEntry],
        'The standalone view shape alone cannot discharge an unproved owner graph.');
    const rootWithArchiveInclude=scenario('archive directly loads the root deployment entry',{
        [deploymentEntry]:deploymentPresentation,
        'tests/admin_log_archive_scheduler_database_test.php':prior=>prior
            +`\nrequire_once dirname(__DIR__) . '/${deploymentEntry}';\n`,
    });
    assertPathOwners(rootWithArchiveInclude,deploymentEntry,['archive'],'archive checkout include');
    const harmlessMatrix=scenario('independent harmless regression matrix',
        Object.assign({},...emptyCases.map(([_label,edits])=>edits)));
    assert.deepEqual(harmlessMatrix.owners,[],
        'The combined harmless controls retain not-applicable behavior.');
    for (const [path,label] of [
        ['public/assets/styles.css','CSS'],['app/lang/en.php','PHP catalog comment'],
        ['docs/PRODUCTION_RELIABILITY.md','documentation'],['app/bootstrap.php','CMS version'],
        ['app/core-manifest.json','verified release metadata'],
        ['app/views/picture_game.php','isolated UI'],
        ['tests/request_scheduler_test.php','ordinary PHP regression'],
        ['tests/gallery_publication_local_time_test.mjs','ordinary Node regression'],
        ['app/controllers/admin_cron.php','safe Admin navigation'],
    ]) assertPathOwners(harmlessMatrix,path,[],label);
    const fullUnrelatedDiff=harmlessMatrix;
    assert.deepEqual(fullUnrelatedDiff.impact.decisions,
        {archive:'not_applicable',export:'not_applicable'});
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
    let unrelatedApiCalls=0,unrelatedDispatchCalls=0,fullImpactReport=null;
    const fullUnrelatedCandidate=fullUnrelatedDiff.impact.candidate_sha;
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
    const archiveWorkerAndVersion=scenario('archive worker plus version control',{
        'app/services/admin_log_archive_retention.php':prior=>prior
            +'\narchive_capacity_fixture_behavior();'
                +'\nfunction archive_capacity_fixture_behavior(): bool { return true; }\n',
        'app/bootstrap.php':bumpVersion,
    });
    assert.deepEqual(archiveWorkerAndVersion.owners,['archive'],
        'A version bump cannot hide an adjacent archive worker change.');
    assertPathOwners(archiveWorkerAndVersion,'app/services/admin_log_archive_retention.php',
        ['archive'],'Archive worker change');
    const archiveWorkerCandidate=fixtureGit(impactRoot,'git',['rev-parse','HEAD']).trim();
    assert.throws(()=>readCapacityImpact(fixtureBase,archiveWorkerCandidate,(file,args)=>{
        const bytes=fixtureExecute(file,args);
        return file==='git' && args[0]==='cat-file' && args[1]==='blob'
            ? bytes+'\nforged dependency evidence\n' : bytes;
    }),/capacity dependency blob hash differs/,
    'Forged dependency blob bytes cannot override the immutable tree object identity.');
    const sharedOwnerMatrix=scenario('shared fixtures, owners and dependency lifecycle matrix',{
        'tests/support/gallery_workflow_safety.php':prior=>prior+'\n// shared fixture assertion\n',
        'app/models/admin_log_export_jobs.php':prior=>prior+'\n// export worker behavior\n',
        'tests/admin_log_archive_scheduler_database_test.php':prior=>prior+'\n// archive workload\n',
        'tests/admin_log_export_job_load_test.php':prior=>prior+'\n// export workload\n',
        'app/bootstrap.php':prior=>bumpVersion(prior)+'\n\nbootstrap_initialize_capacity_runtime();\n',
        'database/migrations/202612090001_policy_change.php':'<?php return ["capacity" => true];\n',
        'app/controllers/new_unclassified_controller.php':'<?php function new_controller() {}\n',
    });
    assert.deepEqual(sharedOwnerMatrix.owners,['archive','export'],
        'Shared fixtures, both workload tests, bootstrap effects, schema and unknown source edits retain both owners.');
    for (const [path,owners,label] of [
        ['tests/support/gallery_workflow_safety.php',['archive','export'],'shared fixture'],
        ['app/models/admin_log_export_jobs.php',['archive','export'],'shared export worker'],
        ['tests/admin_log_archive_scheduler_database_test.php',['archive'],'archive workload'],
        ['tests/admin_log_export_job_load_test.php',['export'],'export workload'],
        ['app/bootstrap.php',['archive','export'],'version plus bootstrap effects'],
        ['database/migrations/202612090001_policy_change.php',['archive','export'],'schema'],
        ['app/controllers/new_unclassified_controller.php',['archive','export'],'unknown source'],
    ]) assertPathOwners(sharedOwnerMatrix,path,owners,label);
    assert.deepEqual(scenario('deleted export workload dependency',{},[
        'app/models/admin_log_export_jobs.php',
    ]).owners,['archive','export'],
    'Deleting a production export worker reached by the archive scheduler keeps both obligations.');
    assert.deepEqual(scenario('renamed export workload dependency',{
        'app/models/admin_log_export_jobs_renamed.php':historicalFixtureBlob('app/models/admin_log_export_jobs.php'),
    },['app/models/admin_log_export_jobs.php']).owners,['archive','export'],
    'Rename evidence retains the export worker shared by the archive scheduler.');
    assert.deepEqual(scenario('deleted export test entrypoint',{},[
        'tests/admin_log_export_job_load_test.php',
    ]).owners,['export'],'Deletion of the centrally registered export qualification entrypoint stays owner-specific.');
} finally {
    rmSync(impactRoot,{recursive:true,force:true});
}

const actualPlan=readFileSync(new URL('../app/runtime/modules.php',import.meta.url),'utf8');
assert.deepEqual(graphOwners(['app/services/admin_log_archives.php'],[],actualPlan,actualPlan),
    ['archive'],'The checked-in generated PHP literal plan retains archive-only ownership.');
assert.deepEqual(graphOwners(['app/views/picture_game.php'],['app/views/picture_game.php'],actualPlan,actualPlan),[]);

process.stdout.write('PASS fail-closed archive/export impact selection and exact complete capacity evidence\n');
