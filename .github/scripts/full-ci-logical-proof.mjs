/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/full-ci-logical-proof.mjs
 * Module Type: FULL Logical Coverage Aggregator
 * Purpose: Verify shared database reports and retain the complete logical FULL owner proof.
 * Responsibilities:
 *   - Bind three complete database reports to the exact candidate, base and workflow
 *   - Verify their raw PHP/runtime outcomes and derived modulo 4 assignments
 *   - Preserve all 27 logical result rows without treating derived rows as native jobs
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {createHash} from 'node:crypto';
import {execFileSync} from 'node:child_process';
import {appendFileSync,lstatSync,readdirSync,readFileSync,writeFileSync,mkdirSync,mkdtempSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname,join,resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
import {FULL_CI_DATABASE_LOGICAL_SHARD_COUNT,fullMatrixLogicalOwners,fullMatrixOwners} from './ci-owner-contract.mjs';

/**
 * Validate one first and three warm request observations per fixture route.
 * Type: number. Units: requests. Scope: one route on one immutable source tree.
 * Consumers: verifyRuntimeRouteEvidence.
 * Rationale: match the bounded fixture contract without relying on candidate-selected sample counts.
 */
const RUNTIME_ROUTE_HTTP_SAMPLE_COUNT=4;

/**
 * Bound a local immutable-object read or literal registry decode.
 * Type: number. Units: milliseconds. Scope: trusted route-budget registry resolution.
 * Consumers: trustedRouteRegistry.
 * Rationale: these small local operations have no service startup or network wait.
 */
const RUNTIME_ROUTE_REGISTRY_TIMEOUT_MS=5000;

/** Require one verified aggregation condition with a stable failure label.
 * @param {boolean} condition Whether the evidence satisfies its exact contract.
 * @param {string} message Safe diagnostic shown when that evidence is invalid.
 * @returns {void} Returns only for a valid condition.
 */
function requireEvidence(condition,message) {
    if (!condition) throw new Error('BLOCKED '+message);
}

/** Walk one downloaded artifact without following links and locate one named evidence file.
 * @param {string} root Artifact directory extracted by actions/download-artifact.
 * @param {string} filename Exact evidence basename.
 * @returns {string} One regular file path; missing or duplicate matches throw.
 */
function findArtifactFile(root,filename) {
    const matches=[];
    const visit=directory=>{
        for (const entry of readdirSync(directory,{withFileTypes:true})) {
            const path=join(directory,entry.name);
            const info=lstatSync(path);
            if (info.isSymbolicLink()) throw new Error('BLOCKED database artifact contains a linked path.');
            if (info.isDirectory()) visit(path);
            else if (info.isFile() && entry.name===filename) matches.push(path);
        }
    };
    visit(root);
    requireEvidence(matches.length===1,'database artifact must contain exactly one '+filename+'.');
    return matches[0];
}

/** Parse one exact JSON file using fatal UTF-8 decoding.
 * @param {string} path Retained artifact path.
 * @returns {Record<string,unknown>} Parsed JSON object.
 */
function readObject(path) {
    const value=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(readFileSync(path)));
    requireEvidence(value!==null && typeof value==='object' && !Array.isArray(value),
        'database evidence JSON must be an object.');
    return value;
}

/** Compare two string lists after sorting, preserving duplicates as a failure.
 * @param {unknown[]} actual Observed values.
 * @param {string[]} expected Canonical values.
 * @param {string} label Safe evidence description.
 * @returns {void} Returns only for exact, unique equality.
 */
function requireStringSet(actual,expected,label) {
    requireEvidence(actual.every(value=>typeof value==='string')
        && new Set(actual).size===actual.length
        && JSON.stringify(actual.slice().sort())===JSON.stringify(expected.slice().sort()),
    label+' identities are missing, duplicated or unexpected.');
}

/** Load the request ceilings and expected outcomes from the immutable comparison base.
 * @param {string} base Frozen develop commit, validated before the command is constructed.
 * @returns {Record<string,{expected_outcome:string,auth_mode:string,max_peak_memory_bytes:number}>} Original trusted probe definitions.
 */
function trustedRouteRegistry(base) {
    requireEvidence(/^[a-f0-9]{40}$/.test(base),'trusted runtime route base must be an exact SHA.');
    const bytes=execFileSync('git',['show',base+':scripts/audit_route_probe_registry.php'],
        {timeout:RUNTIME_ROUTE_REGISTRY_TIMEOUT_MS});
    const directory=mkdtempSync(join(tmpdir(),'gallery-route-registry-'));
    try {
        const path=join(directory,'registry.php');
        writeFileSync(path,bytes);
        const registry=execFileSync('php',['-r',
            'echo json_encode(require $argv[1], JSON_THROW_ON_ERROR);',path],
        {encoding:'utf8',timeout:RUNTIME_ROUTE_REGISTRY_TIMEOUT_MS});
        return JSON.parse(registry);
    } finally {
        rmSync(directory,{recursive:true});
    }
}

/** Recheck paired measured resources against P's immutable route budgets.
 * @param {Record<string,unknown>} report Paired HTTP and isolated CLI observations from the raw DB audit.
 * @param {{candidate:string,base:string,database:string,registry:Record<string,{expected_outcome:string,auth_mode:string,max_peak_memory_bytes:number}>}} identity Exact source pair, native DB service and trusted registry.
 * @returns {{database:string,php_version:string,database_version:string,route_count:number,samples_per_route:number,report_sha256:string,routes:Record<string,{base:Record<string,number|number[]>,candidate:Record<string,number|number[]>}>}} Source-bound summary of the verified measurements.
 */
function verifyRuntimeRouteEvidence(report,identity) {
    const {candidate,base,database,registry}=identity;
    const [,engineVersion]=database.split(':');
    const version=report?.database?.version;
    requireEvidence(report?.schema_version===2
        && report.scope==='disposable-mysql-cms-run-route-lifecycle'
        && report.status==='PASS' && report.observed_sha===candidate
        && report.candidate_sha===candidate && report.base_sha===base && report.baseline_observed_sha===base
        && typeof report.php_version==='string' && report.php_version.startsWith('8.5.')
        && report.database?.driver==='mysql' && typeof version==='string'
        && version.startsWith(engineVersion+'.') && /mariadb/i.test(version)===database.startsWith('mariadb:')
        && report.baseline_database?.driver===report.database.driver
        && report.baseline_database.version===version
        && report.fixture?.kind==='generated-migrated-disposable-mysql-application'
        && Number.isSafeInteger(report.fixture.gallery_count) && report.fixture.gallery_count>0
        && Number.isSafeInteger(report.fixture.image_count) && report.fixture.image_count>0
        && report.baseline_fixture?.gallery_count===report.fixture.gallery_count
        && report.baseline_fixture.image_count===report.fixture.image_count
        && typeof report.fixture.cache_state==='string'
        && report.baseline_fixture.cache_state===report.fixture.cache_state
        && Array.isArray(report.problems) && report.problems.length===0,
    'runtime route report is missing, malformed, or bound to other sources or runtime.');
    const routeIds=Object.keys(report.routes ?? {});
    const required=Object.keys(registry ?? {});
    requireEvidence(required.length>0 && required.every(id=>Object.hasOwn(report.routes ?? {},id))
        && routeIds.every(id=>/^[a-z][a-z0-9_]*$/.test(id)),
        'runtime route report omitted a trusted probe.');
    requireStringSet(Object.keys(report.baseline_routes ?? {}),routeIds,'runtime baseline route');
    const routeSummary=Object.create(null);
    const nonces=new Set();
    const measuredPaths=paths=>Array.isArray(paths) && paths.length>0
        && new Set(paths).size===paths.length && paths.every(path=>typeof path==='string'
            && /^(?:app\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_-]+\.php|public\/index\.php|index\.php)$/.test(path));
    const duration=value=>Number.isFinite(value) && value>=0;
    for (const [side,routes,cli] of [
        ['base',report.baseline_routes,report.baseline_cli_reference],
        ['candidate',report.routes,report.cli_reference],
    ]) {
        requireEvidence(Array.isArray(cli),'runtime isolated CLI report is missing.');
        requireStringSet(cli.map(metric=>metric?.probe),routeIds,'runtime isolated CLI probe');
        const reference=new Map(cli.map(metric=>[metric.probe,metric]));
        for (const id of routeIds) {
            const route=routes[id],metric=reference.get(id);
            const definition=Object.hasOwn(registry,id)?registry[id]:undefined;
            const expected=definition?.expected_outcome ?? report.routes[id]?.expected_outcome;
            const memoryLimit=definition?.max_peak_memory_bytes;
            const measuredMemory=value=>Number.isSafeInteger(value) && value>0
                && (definition===undefined || value<=memoryLimit);
            const statusMatches=status=>Number.isSafeInteger(status) && (expected==='success'
                ? status>=200 && status<300 : [302,401,403,404].includes(status));
            requireEvidence((definition===undefined || Number.isSafeInteger(memoryLimit) && memoryLimit>0)
                && ['success','denied'].includes(expected) && route?.expected_outcome===expected
                && metric?.actual_outcome===expected && statusMatches(metric.http_status)
                && (definition===undefined || metric.auth_mode===definition.auth_mode)
                && metric.php_version===report.php_version && metric.fatal_error===false
                && metric.response_contract_matches===true && measuredPaths(metric.included_paths)
                && metric.included_paths.length===metric.included_php_files,
            'runtime route identity or isolated request outcome differs for '+id+'.');
            requireEvidence(measuredMemory(metric.peak_memory_bytes),
                'runtime isolated memory budget exceeded or missing for '+id+'.');
            const samples=route.samples;
            requireEvidence(Array.isArray(samples) && samples.length===RUNTIME_ROUTE_HTTP_SAMPLE_COUNT
                && route.wall_ms?.summary_sample_count===samples.length-1
                && duration(route.wall_ms?.median) && duration(route.wall_ms?.mad),
            'runtime HTTP sample set or timing summary is incomplete for '+id+'.');
            for (const [index,sample] of samples.entries()) {
                const io=sample?.filesystem_activity;
                requireEvidence(sample?.sample_index===index && sample.temperature===(index===0?'first':'warm')
                    && /^[a-f0-9]{32}$/.test(sample.nonce ?? '') && !nonces.has(sample.nonce)
                    && sample.php_version===report.php_version && sample.sapi==='cli-server'
                    && sample.outcome===expected && statusMatches(sample.http_status)
                    && sample.response_contract_matches===true && measuredPaths(sample.included_paths)
                    && duration(sample.wall_ms) && duration(sample.curl_total_time_ms)
                    && duration(sample.bootstrap_ms)
                    && Number.isSafeInteger(sample.query_count) && sample.query_count>=0
                    && Number.isSafeInteger(sample.failed_query_count) && sample.failed_query_count>=0
                    && sample.failed_query_count<=sample.query_count
                    && io?.observable===true
                    && Number.isSafeInteger(io.read_block_operations) && io.read_block_operations>=0
                    && Number.isSafeInteger(io.write_block_operations) && io.write_block_operations>=0,
                'runtime HTTP sample is missing or malformed for '+id+'.');
                requireEvidence(sample.peak_memory_scope==='request' && measuredMemory(sample.peak_memory_bytes),
                    'runtime HTTP memory budget exceeded or missing for '+id+'.');
                nonces.add(sample.nonce);
            }
            const warmTimes=samples.slice(1).map(sample=>sample.wall_ms).sort((a,b)=>a-b);
            const middle=Math.floor(warmTimes.length/2);
            const median=warmTimes[middle];
            const deviations=warmTimes.map(time=>Math.abs(time-median)).sort((a,b)=>a-b);
            requireEvidence(route.wall_ms.median===median && route.wall_ms.mad===deviations[middle],
                'runtime warm timing summary does not match the retained samples for '+id+'.');
            const first=samples[0];
            routeSummary[id] ??= {};
            routeSummary[id][side]={
                included_php_files:first.included_paths.length,
                isolated_peak_memory_bytes:metric.peak_memory_bytes,
                max_http_peak_memory_bytes:Math.max(...samples.map(sample=>sample.peak_memory_bytes)),
                observed_query_counts:samples.map(sample=>sample.query_count),
                first_bootstrap_ms:first.bootstrap_ms,
                warm_server_median_ms:median,
                warm_server_mad_ms:deviations[middle],
                http_latency_ms:samples.map(sample=>sample.curl_total_time_ms),
                read_block_operations:samples.map(sample=>sample.filesystem_activity.read_block_operations),
                write_block_operations:samples.map(sample=>sample.filesystem_activity.write_block_operations),
            };
        }
    }
    return {database,php_version:report.php_version,database_version:version,route_count:routeIds.length,
        samples_per_route:RUNTIME_ROUTE_HTTP_SAMPLE_COUNT,
        report_sha256:'sha256:'+createHash('sha256').update(JSON.stringify(report)).digest('hex'),
        routes:routeSummary};
}

/** Match one exact registered SKIP marker at the end of each normalized child gap.
 * @param {unknown} actual Observed child gap list.
 * @param {Record<string,string>} allowedSkips Exact child basename to final registered reason.
 * @returns {boolean} True only when the complete allowed skip set appears once with no other marker.
 */
function databaseSkipGapsMatch(actual,allowedSkips) {
    if (!Array.isArray(actual) || actual.length!==Object.keys(allowedSkips).length
        || actual.some(gap=>typeof gap!=='string')) return false;
    const matched=[];
    for (const gap of actual) {
        const names=Object.keys(allowedSkips).filter(name=>gap.startsWith(name+': '));
        if (names.length!==1) return false;
        const name=names[0],reason=allowedSkips[name];
        if (typeof reason!=='string' || reason.length===0 || matched.includes(name)
            || !gap.endsWith(reason)
            || (gap.match(/\bSKIP(?::|\s)/gi) ?? []).length!==1) return false;
        const prefix=gap.slice(name.length+2,gap.length-reason.length);
        if (prefix!=='' && (name!=='cli_http_boundary_test.php'
            || !prefix.startsWith('Public HTTP opportunities without Admin, cron, JavaScript or response detachment: PASS ')
            || /\b(?:FAIL|BLOCKED|ERROR|TIMEOUT|TIMED OUT)\b/i.test(prefix)
            || !/\bPASS\s*$/i.test(prefix.trimEnd()))) return false;
        matched.push(name);
    }
    return matched.length===Object.keys(allowedSkips).length;
}

/** Validate one database owner's unchanged central audit report and logical checklists.
 * @param {{report:Record<string,unknown>,proof:Record<string,unknown>,reportBytes:Buffer}} evidence Raw central report and its derived evidence file.
 * @param {string} candidate Exact prepared application SHA A.
 * @param {string} base Exact comparison parent SHA P.
 * @param {string} workflow Exact selected workflow SHA W.
 * @param {string[]} expectedPhysical Complete v5 physical owner labels.
 * @param {string[]} expectedLogical Complete v5 logical owner labels.
 * @param {Record<string,{expected_outcome:string,auth_mode:string,max_peak_memory_bytes:number}>} registry Trusted develop route probes and memory ceilings.
 * @returns {{rows:Array<{owner:string,result:'success',evidence:'derived from one complete central report',database:string,selected_tests:number}>,routeEvidence:ReturnType<typeof verifyRuntimeRouteEvidence>}} Validated logical owners and paired resource evidence.
 */
function verifyDatabaseEvidence(evidence,candidate,base,workflow,expectedPhysical,expectedLogical,registry) {
    const {report,proof,reportBytes}=evidence;
    const database=proof.database;
    const physicalOwner=proof.physical_owner;
    const expectedOwnerPattern=/^PHP 8\.5 workflows \((mysql:8\.4|mariadb:10\.11|mariadb:11\.4), Unicode, shared fixture\)$/;
    const ownerMatch=expectedOwnerPattern.exec(physicalOwner ?? '');
    requireEvidence(ownerMatch && ownerMatch[1]===database,'database owner label does not match its service engine.');
    requireEvidence(expectedPhysical.includes(physicalOwner),'database owner label is outside contract 5.');
    requireEvidence(proof.schema==='hosted-full-database-logical-proof-v1'
        && proof.A===candidate && proof.P===base && proof.W===workflow,
    'database logical proof A/P/W identities differ from the selected run.');
    requireEvidence('sha256:'+createHash('sha256').update(reportBytes).digest('hex')
        === 'sha256:'+proof.raw_report_sha256,
    'database logical proof does not bind the raw central report bytes.');
    requireEvidence(report.status==='PASS' && report.profile==='hosted-full-db',
        'database central audit did not pass the complete shared profile.');

    const source=report.source ?? {};
    const owner=report.parallel_owner ?? {};
    const policy=report.database_owner_policy ?? {};
    requireEvidence(source.head_sha===candidate && source.comparison_base===base
        && source.worktree_dirty===false
        && owner.profile==='hosted-full-db' && owner.owner==='hosted-full-db'
        && owner.database===database && owner.candidate===candidate
        && owner.comparison_base===base && owner.shard_index===null
        && owner.shard_total===null
        && policy.database===database && policy.allowed_skips!==null
        && JSON.stringify(policy.allowed_skips)===JSON.stringify(proof.allowed_skips),
    'database central report owner identity or documented skip policy differs.');

    const tasks=report.tasks;
    requireEvidence(Array.isArray(tasks),'database central report has no task list.');
    const byId=new Map(tasks.map(task=>[task.id,task]));
    requireEvidence(byId.size===3
        && ['parallel-owner-checkout-integrity','php-regression','runtime-performance']
            .every(id=>byId.get(id)?.status==='PASS'),
    'database central report is missing a required passing task.');
    const regression=byId.get('php-regression');
    const rawTests=regression.details?.tests;
    requireEvidence(Array.isArray(rawTests) && rawTests.length>0,
        'database PHP regression report has no child outcomes.');
    const rawNames=rawTests.map(test=>test.name);
    requireStringSet(rawNames,proof.php_test_names,'raw database PHP test');
    requireEvidence(JSON.stringify(rawNames)===JSON.stringify(rawNames.slice().sort()),
        'raw database PHP tests are not in canonical sorted order.');
    requireEvidence(rawTests.every(test=>(test.status==='PASS' || test.status==='SKIP')
        && test.exit_code===0 && test.timed_out===false),
    'raw database PHP child contains a failure, block or timeout.');

    const allowedSkips=policy.allowed_skips;
    requireEvidence(allowedSkips!==null && typeof allowedSkips==='object'
        && !Array.isArray(allowedSkips),
    'database skip policy is missing.');
    const expectedSkipNames=Object.keys(allowedSkips);
    const actualSkipNames=rawTests.filter(test=>test.status==='SKIP').map(test=>test.name);
    requireStringSet(actualSkipNames,expectedSkipNames,'database skipped child');
    const actualGaps=regression.details?.gaps;
    requireEvidence(databaseSkipGapsMatch(actualGaps,allowedSkips),
    'database skipped child reasons differ from the registered policy.');
    const childCounts=Object.groupBy(rawTests,test=>test.status);
    const counts=regression.counts ?? {};
    requireEvidence(counts.total===rawTests.length
        && counts.passed===(childCounts.PASS?.length ?? 0)
        && counts.skipped===(childCounts.SKIP?.length ?? 0)
        && counts.failed===0 && counts.blocked===0,
    'database PHP report counts differ from individual child outcomes.');

    const runtime=byId.get('runtime-performance');
    const runtimeNames=(runtime.details?.metrics ?? []).map(metric=>metric.probe);
    requireStringSet(runtimeNames,proof.runtime_probes?.names ?? [],'database runtime probe');
    requireEvidence(proof.runtime_probes?.result==='success'
        && runtime.counts?.total===runtimeNames.length
        && runtime.counts?.passed===runtimeNames.length
        && runtime.counts?.skipped===0,
    'database runtime probes are incomplete or did not all pass.');
    const routeEvidence=verifyRuntimeRouteEvidence(runtime.details?.route_evidence,
        {candidate,base,database,registry});

    const logicalRows=proof.logical_shards;
    const expectedRows=expectedLogical.filter(name=>name.startsWith(
        'PHP 8.5 workflows ('+database+', Unicode, shard ',
    ));
    requireEvidence(Array.isArray(logicalRows) && logicalRows.length===expectedRows.length,
        'database derived shard proof is incomplete.');
    const rawByName=new Map(rawTests.map(test=>[test.name,test]));
    const sortedRawNames=rawNames.slice().sort();
    const observedUnion=[];
    const output=[];
    for (const row of logicalRows) {
        requireEvidence(expectedRows.includes(row.owner) && row.result==='success'
            && Number.isSafeInteger(row.shard_index) && row.shard_index>=1
            && row.shard_index<=FULL_CI_DATABASE_LOGICAL_SHARD_COUNT
            && row.shard_total===FULL_CI_DATABASE_LOGICAL_SHARD_COUNT,
        'database derived shard identity or result is invalid.');
        const index=Number(new RegExp(
            'shard ([1-9]\\d*)/'+FULL_CI_DATABASE_LOGICAL_SHARD_COUNT+'\\)$',
        ).exec(row.owner)?.[1] ?? 0);
        requireEvidence(index===row.shard_index,'database derived shard label differs from its index.');
        const tests=row.tests;
        const expectedShardNames=sortedRawNames.filter((name,offset)=>
            offset%FULL_CI_DATABASE_LOGICAL_SHARD_COUNT===index-1);
        requireEvidence(Array.isArray(tests) && tests.length===row.selected_tests
            && JSON.stringify(tests.map(test=>test.name))===JSON.stringify(expectedShardNames),
            'database derived shard membership differs from the central modulo assignment.');
        requireEvidence(tests.every(test=>{
            const raw=rawByName.get(test.name);
            return raw && raw.status===test.status && raw.exit_code===test.exit_code
                && raw.timed_out===test.timed_out;
        }),'database derived shard child outcome differs from the raw report.');
        observedUnion.push(...tests.map(test=>test.name));
        output.push({owner:row.owner,result:'success',
            evidence:'derived from one complete central report',database,
            raw_report_sha256:proof.raw_report_sha256,
            selected_tests:tests.length,
            tests:tests.map(test=>({name:test.name,status:test.status,
                exit_code:test.exit_code,timed_out:test.timed_out}))});
    }
    requireEvidence(new Set(logicalRows.map(row=>row.owner)).size===expectedRows.length,
        'database derived shard rows are duplicated.');
    requireStringSet(observedUnion,rawNames,'database derived child union');
    return {rows:output,routeEvidence};
}

/** Build the complete logical owner proof from successful required groups and downloaded DB reports.
 * @param {{results:Record<string,{result?:string}>,databaseEvidence:Array<{report:Record<string,unknown>,proof:Record<string,unknown>,reportBytes:Buffer}>,candidate:string,base:string,workflow:string,profile:string,registry:Record<string,{expected_outcome:string,auth_mode:string,max_peak_memory_bytes:number}>}} input Inputs retained by the required matrix gate and trusted probe definitions.
 * @returns {{schema:string,A:string,P:string,W:string,logical_owners:Array<Record<string,unknown>>,runtime_route_evidence:Array<ReturnType<typeof verifyRuntimeRouteEvidence>>}} Exact 27-row logical proof and paired route qualification by native DB owner.
 */
export function createFullOwnerLogicalProof(input) {
    const {results,databaseEvidence,candidate,base,workflow,profile,registry}=input;
    const validSha=value=>/^[a-f0-9]{40}$/.test(value ?? '');
    requireEvidence(validSha(candidate) && validSha(base) && validSha(workflow)
        && candidate!==base && ['full','release'].includes(profile),
    'full owner aggregate inputs are malformed or use a non-FULL profile.');
    requireEvidence(validSha(process.env.RUN_HEAD_SHA)
        && process.env.RUN_HEAD_SHA===workflow,
    'workflow W differs from the trusted run head.');
    const requiredGroups=['preflight','source-contracts','portable','production-package',
        'real-database-browser','runtime-compatibility','browser-tests'];
    if (profile==='release') requiredGroups.push('release-audit');
    requireEvidence(requiredGroups.every(group=>results[group]?.result==='success'),
        'one or more required native owner groups failed or are missing.');

    const physicalOwners=fullMatrixOwners(5);
    const logicalOwners=fullMatrixLogicalOwners(5);
    const physicalDatabaseOwners=physicalOwners.filter(name=>expectedDatabaseLabel(name));
    const logicalDatabaseOwners=logicalOwners.filter(name=>expectedLogicalDatabaseLabel(name));
    requireEvidence(databaseEvidence.length===physicalDatabaseOwners.length,
        'shared database artifact count differs from the v5 physical owner set.');
    const verified=databaseEvidence.map(evidence=>verifyDatabaseEvidence(
        evidence,candidate,base,workflow,physicalDatabaseOwners,logicalDatabaseOwners,registry,
    ));
    const databaseRows=verified.flatMap(evidence=>evidence.rows);
    requireStringSet(databaseRows.map(row=>row.owner),logicalDatabaseOwners,
        'logical database owner');

    const groupForOwner=owner=>owner.startsWith('Read-only generated-state')?'preflight'
        : owner==='Shared source contracts'?'source-contracts'
            : owner==='Portable Node and WinApp'?'portable'
                : owner.startsWith('Positive production package')?'production-package'
                    : owner.startsWith('PHP 8.1 source') || owner.startsWith('PHP 8.5 source')
                        ? 'runtime-compatibility'
                        : owner==='Required Chromium fixtures'?'browser-tests':null;
    const logicalRows=[];
    for (const owner of logicalOwners) {
        const databaseRow=databaseRows.find(row=>row.owner===owner);
        if (databaseRow) {
            logicalRows.push(databaseRow);
            continue;
        }
        if (owner==='Complete required CI matrix') {
            logicalRows.push({owner,result:'success',evidence:'all required native owner groups passed'});
            continue;
        }
        const group=groupForOwner(owner);
        requireEvidence(group!==null,'logical owner has no registered native evidence group.');
        logicalRows.push({owner,result:results[group].result,
            evidence:'required native owner group '+group+' succeeded'});
    }
    requireEvidence(logicalRows.length===logicalOwners.length
        && JSON.stringify(logicalRows.map(row=>row.owner))===JSON.stringify(logicalOwners),
    'logical full owner rows do not match the reviewed contract.');
    return {schema:'full-ci-logical-owner-proof-v1',A:candidate,P:base,W:workflow,
        logical_owners:logicalRows,runtime_route_evidence:verified.map(evidence=>evidence.routeEvidence)};
}

/** Recognize a physical shared-database owner label from contract 5.
 * @param {string} name Native FULL owner label.
 * @returns {boolean} True for one supported database engine's complete fixture owner.
 */
function expectedDatabaseLabel(name) {
    return /^PHP 8\.5 workflows \((?:mysql:8\.4|mariadb:10\.11|mariadb:11\.4), Unicode, shared fixture\)$/.test(name);
}

/** Recognize a derived logical database shard label from contract 5.
 * @param {string} name Logical FULL owner label.
 * @returns {boolean} True for one supported database engine's modulo shard row.
 */
function expectedLogicalDatabaseLabel(name) {
    const match=/^PHP 8\.5 workflows \((?:mysql:8\.4|mariadb:10\.11|mariadb:11\.4), Unicode, shard ([1-9]\d*)\/([1-9]\d*)\)$/.exec(name);
    return match!==null
        && Number(match[1])<=FULL_CI_DATABASE_LOGICAL_SHARD_COUNT
        && Number(match[2])===FULL_CI_DATABASE_LOGICAL_SHARD_COUNT;
}

/** Read the three required shared DB artifacts, aggregate native needs and retain the proof.
 * @returns {void} Writes the structured logical proof and step summary, then fails closed on any mismatch.
 */
function runFullOwnerLogicalProof() {
    const evidenceRoot=resolve(process.argv[2] ?? 'database-owner-artifacts');
    const candidate=process.env.CANDIDATE_SHA ?? '';
    const base=process.env.SOURCE_BASE ?? '';
    const workflow=process.env.WORKFLOW_SHA ?? '';
    const profile=process.env.AUDIT_PROFILE ?? 'full';
    const results=JSON.parse(process.env.RESULTS ?? '{}');
    const artifactDirectories=readdirSync(evidenceRoot,{withFileTypes:true})
        .filter(entry=>entry.isDirectory() && /^gallery-workflows-\d+$/.test(entry.name))
        .map(entry=>join(evidenceRoot,entry.name));
    const databaseEvidence=artifactDirectories.map(directory=>{
        const reportPath=findArtifactFile(directory,'latest.json');
        const proofPath=findArtifactFile(directory,'hosted-full-db-logical-outcomes.json');
        return {report:readObject(reportPath),proof:readObject(proofPath),
            reportBytes:readFileSync(reportPath)};
    });
    const registry=trustedRouteRegistry(base);
    const proof=createFullOwnerLogicalProof({results,databaseEvidence,candidate,base,workflow,profile,registry});
    const workflowRun=process.env.GITHUB_RUN_ID ?? '';
    const workflowAttempt=process.env.GITHUB_RUN_ATTEMPT ?? '';
    requireEvidence(/^[1-9]\d*$/.test(workflowRun) && /^[1-9]\d*$/.test(workflowAttempt),
        'runtime route proof is missing its provider run and attempt.');
    const outputPath=resolve('cache/test-audit/full-ci-logical-owner-proof.json');
    mkdirSync(dirname(outputPath),{recursive:true});
    writeFileSync(outputPath,JSON.stringify({...proof,workflow_run:workflowRun,
        workflow_attempt:workflowAttempt},null,2)+'\n',{flag:'w'});
    const lines=['Candidate: '+candidate,'Comparison base: '+base,'Workflow: '+workflow,
        '',...proof.logical_owners.map(row=>'- '+row.owner+': '+row.result
            +(row.database?` (${row.selected_tests} tests, ${row.database}, derived)`:'')),''];
    const summary=process.env.GITHUB_STEP_SUMMARY;
    if (summary) appendFileSync(summary,lines.join('\n'));
    console.log('PASS complete '+proof.logical_owners.length+'-row logical full owner proof retained.');
}

if (process.argv[1] && import.meta.url===pathToFileURL(resolve(process.argv[1])).href) {
    try { runFullOwnerLogicalProof(); }
    catch (error) {
        const message=error instanceof Error ? error.message : 'BLOCKED logical owner proof failed.';
        process.stderr.write(message+'\n');
        process.exitCode=1;
    }
}
