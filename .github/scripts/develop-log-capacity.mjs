/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/develop-log-capacity.mjs
 * Module Type: Protected Capacity Evidence Transport
 * Purpose: Qualify capacity evidence for an exact prepared candidate and develop base.
 * Responsibilities:
 *   - Derive required owners from the immutable Git delta
 *   - Reuse or dispatch exact protected workflow evidence and authenticate raw artifacts
 *   - Emit a compact result for the trusted integration gate
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {appendFileSync,writeFileSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {command,api} from './release-promotion.mjs';
import {readCoverageArtifact} from './coverage-artifacts.mjs';
import {deriveRequiredCapacityOwners,verifyCapacityReports,logCapacityPolicy} from './log-capacity-policy.mjs';
import {deriveRuntimeCapacityImpact} from './log-capacity-dependencies.mjs';
import {deriveTestCapacityImpact} from './log-capacity-test-dependencies.mjs';

/** Injectable hosted/Git transports used only by hermetic fixtures.
 * @typedef {{api?:(path:string,method?:string,payload?:unknown|null)=>unknown,dispatch?:(path:string,payload:unknown)=>unknown,execute?:(executable:string,args:string[])=>string,download?:(repository:string,artifactId:number)=>Buffer,pause?:(milliseconds:number)=>Promise<void>,now?:()=>number,reportImpact?:(report:object)=>void}} CapacityAdapters
 */
/** Git and protected workflow identities for one capacity selection.
 * @typedef {{repository:string,sourceBranch:string,candidate:string,base:string,requiredOwners:string[],changedPaths:string[],runtimeImpact:Map<string,string[]>,proofs:Map<string,{reason:string,evidence:string[]}>}} ExpectedCapacity
 */
/** Complete impact analysis retained separately from the compact seal.
 * @typedef {{schema_version:number,base_sha:string,candidate_sha:string,changed_paths:string[],changes:Array<{path:string,statuses:string[],classification:string,reason:string,owners:string[],evidence:string[]}>,dependency_objects:object[],unresolved_paths:string[],required_owners:string[],decisions:Record<string,'required'|'not_applicable'>}} CapacityImpact
 */
/** Git object evidence exposed by the classifier's cached immutable input reader.
 * @typedef {{readBlob:function(string,string):(?string),regularModification:function(string):boolean,objectEvidence:function():Array<{side:string,path:string,oid:string|null,mode:string|null}>}} CapacityInputReader
 */

/** Fixed registered workflow which produces capacity evidence.
 * Type: string. Units: repository-relative workflow path. Scope: one capacity dispatch.
 * Consumers: workflow-run filtering and identity verification.
 * Rationale: only the registered gallery workflow may produce acceptable evidence.
 */
const CAPACITY_WORKFLOW_PATH='.github/workflows/gallery-workflows.yml';
/** Bound the complete capacity run wait, including queue time.
 * Type: number. Units: milliseconds. Scope: one exact capacity run.
 * Consumers: discoverRun and waitForRun.
 * Rationale: permit the workload workflow to finish while ensuring the protected gate remains bounded.
 */
const CAPACITY_WAIT_TIMEOUT_MS=28*60*1000;
/** Space hosted API reads while a newly dispatched run starts or finishes.
 * Type: number. Units: milliseconds. Scope: one exact capacity run.
 * Consumers: dispatch discovery and job completion polling.
 * Rationale: avoid tight provider polling while keeping run discovery responsive.
 */
const CAPACITY_POLL_INTERVAL_MS=5000;
/** Bound the number of complete REST collection pages consumed for each provider inventory.
 * Type: number. Units: pages. Scope: one filtered run/job/artifact collection.
 * Consumers: completeRows.
 * Rationale: enough for the expected retained run history while rejecting truncated or unbounded inventories.
 */
const CAPACITY_MAX_PAGES=10;
/** Bound each Git diff capture before path parsing.
 * Type: number. Units: bytes. Scope: one immutable P-to-A source delta.
 * Consumers: readChangedPaths.
 * Rationale: fail closed on an unexpectedly broad delta instead of truncating impact evidence.
 */
const CAPACITY_DIFF_MAX_BYTES=32*1024*1024;
/** Bound one immutable Git source blob before semantic comparison.
 * Type: number. Units: bytes. Scope: one classifier source or plan blob.
 * Consumers: capacityGit. Rationale: four MiB matches the runtime graph bound.
 */
const CAPACITY_BLOB_MAX_BYTES=4*1024*1024;
/** Bound one immutable Git blob read to the existing Git transport deadline.
 * Type: number. Units: milliseconds. Scope: one local Git process.
 * Consumers: capacityGit. Rationale: 60 seconds matches the repository transport limit.
 */
const CAPACITY_GIT_TIMEOUT_MS=60*1000;
/** Version the proof retained with the integration receipt.
 * Type: number. Units: schema version. Scope: capacity impact evidence.
 * Consumers: impact analysis, receipt validation and retained workflow artifacts.
 * Rationale: version 1 binds exact Git changes and per-owner reasons to the seal.
 */
const CAPACITY_IMPACT_SCHEMA=1;
/** Identify the workflow artifact that carries the full classification report.
 * Type: string. Units: artifact name. Scope: one integration run.
 * Consumers: verifyImpactArtifact. Rationale: bind the sealed digest to a discoverable report.
 */
const CAPACITY_IMPACT_ARTIFACT='log-capacity-impact';
/** Names of the original report and its bound attestation.
 * Type: string array. Units: ZIP entry names. Scope: one capacity artifact.
 * Consumers: artifact extraction and verification.
 * Rationale: authenticate the two complete records required for every result.
 */
const EXPECTED_REPORT_FILES=['latest.json','log-capacity-attestation.json'];
/** Generated files owned by mandatory read-only candidate preparation.
 * Type: string set. Units: repository paths. Scope: immutable source impact.
 * Consumers: sourceImpactPaths.
 * Rationale: classify author-owned inputs without counting derived outputs again.
 */
const GENERATED_PREPARATION_OUTPUTS=new Set([
    'app/core-manifest.json',
    'app/production-files.json',
    'app/runtime/modules.php',
]);
/** Reviewable paths used only for integration control and its source contracts.
 * Type: string set. Units: canonical repository paths. Scope: explicit capacity evidence reuse.
 * Consumers: readEquivalentCapacityInputs.
 * Rationale: permit a qualification handoff repair while preserving every workload, selector and capacity workflow byte.
 */
const INTEGRATION_ONLY_CAPACITY_REUSE_PATHS=new Set([
    '.github/scripts/develop-integration.mjs',
    '.github/scripts/develop-log-capacity.mjs',
    '.github/scripts/feature-qualification.mjs',
    '.github/workflows/develop-integration.yml',
    'docs/CI_COVERAGE_REUSE_CONTRACT.md',
    'tests/develop_log_capacity_test.mjs',
    'tests/feature_qualification_test.mjs',
]);
/** Required fields of each verified owner and engine result.
 * Type: string array. Units: JSON keys. Scope: normalized capacity report.
 * Consumers: verifyCapacityReports and receipt construction.
 * Rationale: reject missing or unexpected fields during report verification.
 */
const REPORT_KEYS=['owner','engine','source_sha','base_sha','workflow_run','workflow_sha','workload','status'];
/** Required fields of the evidence envelope for a single untouched audit report.
 * Type: string array. Units: JSON keys. Scope: artifact attestation.
 * Consumers: validateCapacityArtifact.
 * Rationale: bind the qualified workload and exact workflow attempt to the raw report hash.
 */
const ATTESTATION_KEYS=['schema_version','owner','engine','source_sha','base_sha','workflow_run',
    'workflow_attempt','workflow_sha','workload','status','report_sha256'];
/** Accept a complete immutable Git object identifier.
 * Type: RegExp. Units: lowercase hexadecimal digits. Scope: capacity Git identity.
 * Consumers: source selection and evidence validation.
 * Rationale: exclude symbolic refs and abbreviated hashes from trusted evidence.
 */
const SHA_PATTERN=/^[a-f0-9]{40}$/;
/** Accept the GitHub artifact digest representation.
 * Type: RegExp. Units: algorithm and hexadecimal digits. Scope: one ZIP digest.
 * Consumers: capacity artifact metadata checks.
 * Rationale: require a full SHA-256 digest before downloading and verifying the ZIP.
 */
const DIGEST_PATTERN=/^sha256:[a-f0-9]{64}$/;

/** Parse Git's NUL-delimited name-status records, retaining both sides of renames/copies.
 * @param {string} bytes Complete `git diff --name-status -z` output.
 * @returns {Array<{status:string,path?:string,oldPath?:string,newPath?:string}>} Validated source changes.
 */
export function parseNameStatus(bytes) {
    if (typeof bytes!=='string' || bytes.length===0 || bytes.includes('\u0000\u0000')) {
        throw new Error('BLOCKED immutable changed-path evidence is empty or malformed.');
    }
    const fields=bytes.split('\u0000');
    if (fields.at(-1)==='') fields.pop();
    const changed=[];
    for (let index=0;index<fields.length;) {
        const status=fields[index++];
        if (!/^(?:A|C\d*|D|M|R\d*|T|U|X)$/.test(status)) {
            throw new Error('BLOCKED Git returned an unsupported name-status record.');
        }
        if (status.startsWith('R') || status.startsWith('C')) {
            const oldPath=fields[index++],newPath=fields[index++];
            if (typeof oldPath!=='string' || typeof newPath!=='string') {
                throw new Error('BLOCKED Git rename/copy evidence is truncated.');
            }
            changed.push({status,oldPath,newPath});
        } else {
            const path=fields[index++];
            if (typeof path!=='string') throw new Error('BLOCKED Git path evidence is truncated.');
            changed.push({status,path});
        }
    }
    if (changed.length===0) throw new Error('BLOCKED Git returned no changed-path records.');
    return changed;
}

/** Capture and authenticate the exact immutable P-to-A Git diff.
 * @param {string} base Protected develop SHA P.
 * @param {string} candidate Prepared source SHA A.
 * @param {function(string,string[]):string} execute Bounded Git command adapter.
 * @returns {Array<{status:string,path?:string,oldPath?:string,newPath?:string}>} Git name-status paths.
 */
export function readChangedPaths(base,candidate,execute=command) {
    if (!SHA_PATTERN.test(base ?? '') || !SHA_PATTERN.test(candidate ?? '')) {
        throw new Error('BLOCKED exact source and base commit SHAs are required.');
    }
    execute('git',['cat-file','-e',`${base}^{commit}`]);
    execute('git',['cat-file','-e',`${candidate}^{commit}`]);
    execute('git',['merge-base','--is-ancestor',base,candidate]);
    const raw=execute('git',['diff','--name-status','-z','--find-renames','--find-copies',base,candidate]);
    if (Buffer.byteLength(raw,'utf8')>CAPACITY_DIFF_MAX_BYTES) {
        throw new Error('BLOCKED immutable source delta exceeds its bounded evidence size.');
    }
    return parseNameStatus(raw);
}

/** Prove that the retained and prepared candidates share every capacity input.
 * @param {string} base Frozen develop parent for both prepared commits.
 * @param {string} retained Exact source SHA of the original capacity workflow and reports.
 * @param {string} candidate Exact prepared SHA that requires the proof.
 * @param {function(string,string[]):string} execute Trusted Git transport.
 * @returns {string[]} Sorted changed integration-control paths, with no workload changes.
 */
export function readEquivalentCapacityInputs(base,retained,candidate,execute=command) {
    if (![base,retained,candidate].every(sha=>SHA_PATTERN.test(sha ?? ''))) {
        throw new Error('BLOCKED capacity reuse requires full immutable Git identities.');
    }
    try { execute('git',['cat-file','-e',`${retained}^{commit}`]); }
    catch { execute('git',['fetch','--no-tags','--no-recurse-submodules','origin',retained]); }
    for (const sha of [retained,candidate]) {
        if (execute('git',['rev-list','--parents','-n','1',sha]).trim()!==`${sha} ${base}`) {
            throw new Error('BLOCKED capacity reuse requires both candidates to be directly based on frozen develop.');
        }
    }
    const raw=execute('git',['diff','--name-status','-z','--no-renames',retained,candidate]);
    if (raw==='') return [];
    if (Buffer.byteLength(raw,'utf8')>CAPACITY_DIFF_MAX_BYTES) {
        throw new Error('BLOCKED capacity reuse delta exceeds its bounded evidence size.');
    }
    const paths=[];
    for (const {status,path} of parseNameStatus(raw)) {
        if (status!=='M' || !INTEGRATION_ONLY_CAPACITY_REUSE_PATHS.has(path)) {
            throw new Error('BLOCKED capacity evidence reuse changes a workload or an unreviewed input: '+path);
        }
        paths.push(path);
    }
    return paths.sort();
}

/** Remove only deterministic generated preparation outputs from classified source impact.
 * @param {Array<{status:string,path?:string,oldPath?:string,newPath?:string}>} changes Git name-status records.
 * @returns {string[]} Changed source names, preserving both non-generated sides of renames/copies.
 */
export function sourceImpactPaths(changes) {
    if (!Array.isArray(changes)) throw new Error('BLOCKED immutable changed-path records are malformed.');
    const paths=[];
    for (const change of changes) {
        if (!change || typeof change!=='object' || typeof change.status!=='string'
            || !/^(?:A|C\d*|D|M|R\d*)$/.test(change.status)) {
            throw new Error('BLOCKED immutable changed-path record is malformed.');
        }
        const names=change.status.startsWith('R') || change.status.startsWith('C')
            ? [change.oldPath,change.newPath]
            : [change.path];
        for (const path of names) {
            if (typeof path!=='string' || path.length===0 || path.startsWith('/')
                || /[\u0000-\u001f\ufffd\\]/.test(path)
                || path.split('/').some(part=>part==='' || part==='.' || part==='..')) {
                throw new Error('BLOCKED immutable changed-path record is incomplete.');
            }
            if (change.status!=='M' || !GENERATED_PREPARATION_OUTPUTS.has(path)) paths.push(path);
        }
    }
    return [...new Set(paths)].sort();
}

/** Read Git metadata normally and return exact, untrimmed UTF-8 bytes for blobs.
 * @param {string} executable Installed Git command.
 * @param {string[]} args Literal Git arguments.
 * @returns {string} Complete Git command output.
 * @throws {Error} For unavailable, malformed or oversized object evidence.
 */
function capacityGit(executable,args) {
    if (args[0]!=='cat-file' || args[1]!=='blob') return command(executable,args);
    const result=spawnSync(executable,args,{maxBuffer:CAPACITY_BLOB_MAX_BYTES,
        timeout:CAPACITY_GIT_TIMEOUT_MS});
    if (result.error || result.status!==0) {
        throw new Error('BLOCKED immutable capacity input blob is unavailable or oversized.');
    }
    return new TextDecoder('utf-8',{fatal:true,ignoreBOM:true}).decode(result.stdout);
}

/** Read one exact literal Git tree entry and refuse ambiguous pathspec results.
 * @param {string} sha Exact base or candidate Git commit.
 * @param {string} path Canonical repository-relative file path.
 * @param {function(string,string[]):string} execute Bounded Git transport.
 * @returns {{mode:string,type:string,sha:string}|null} Exact entry, or null if absent.
 */
function capacityTreeEntry(sha,path,execute) {
    const raw=execute('git',['ls-tree','-z','--full-tree',sha,'--',path]);
    if (raw==='') return null;
    const match=/^([0-7]{6}) (blob|tree|commit) ([a-f0-9]{40})\t([^\0]+)\0$/.exec(raw);
    if (match?.[4]!==path) throw new Error('BLOCKED ambiguous immutable Git tree entry: '+path+'.');
    return {mode:match[1],type:match[2],sha:match[3]};
}

/** Create a bounded immutable Git reader shared by dependency proofs.
 * @param {string} base Frozen develop commit.
 * @param {string} candidate Exact prepared feature commit.
 * @param {function(string,string[]):string} execute Bounded Git transport.
 * @returns {CapacityInputReader} Cached byte reader, mode proof and exact input object identities.
 */
function capacityInputs(base,candidate,execute) {
    const entries=new Map();
    const blobs=new Map();
    const entry=(side,path)=>{
        const key=side+'\0'+path;
        if (!entries.has(key)) entries.set(key,capacityTreeEntry(side==='before'?base:candidate,path,execute));
        return entries.get(key);
    };
    const regular=value=>value?.type==='blob' && (value.mode==='100644' || value.mode==='100755');
    const regularModification=path=>{
        const before=entry('before',path),after=entry('after',path);
        return regular(before) && regular(after) && before.mode===after.mode;
    };
    const readBlob=(side,path)=>{
        const selected=entry(side,path);
        if (selected===null) return null;
        if (!regular(selected)) throw new Error('BLOCKED capacity dependency is not a regular Git blob: '+path+'.');
        if (!blobs.has(selected.sha)) {
            const bytes=execute('git',['cat-file','blob',selected.sha]);
            if (typeof bytes!=='string' || Buffer.byteLength(bytes,'utf8')>CAPACITY_BLOB_MAX_BYTES) {
                throw new Error('BLOCKED capacity dependency blob exceeds its bound: '+path+'.');
            }
            const hash=createHash('sha1').update(`blob ${Buffer.byteLength(bytes,'utf8')}\0`).update(bytes).digest('hex');
            if (hash!==selected.sha) throw new Error('BLOCKED capacity dependency blob hash differs: '+path+'.');
            blobs.set(selected.sha,bytes);
        }
        return blobs.get(selected.sha);
    };
    const objectEvidence=()=>[...entries.keys()].sort().map(key=>{
        const [side,path]=key.split('\0');
        const item=entries.get(key);
        return {side,path,oid:item?.sha ?? null,mode:item?.mode ?? null};
    });
    return {readBlob,regularModification,objectEvidence};
}

/** Derive capacity impact from complete immutable inputs and reviewed ownership.
 * @param {string} base Frozen develop commit.
 * @param {string} candidate Exact prepared feature commit.
 * @param {function(string,string[]):string} [execute=capacityGit] Bounded Git command adapter preserving exact source bytes.
 * @returns {{changedPaths:string[],runtimeImpact:Map<string,string[]>,proofs:Map<string,{reason:string,evidence:string[]}>,owners:string[],impact:CapacityImpact}} Selected owners and the complete explainable impact report.
 */
export function readCapacityImpact(base,candidate,execute=capacityGit) {
    const changes=readChangedPaths(base,candidate,execute);
    const {readBlob,regularModification,objectEvidence}=capacityInputs(base,candidate,execute);
    const statuses=new Map();
    for (const change of changes) {
        const paths=change.path===undefined ? [change.oldPath,change.newPath] : [change.path];
        for (const path of paths) statuses.set(path,[...new Set([...(statuses.get(path) ?? []),change.status])]);
    }
    const sourcePaths=sourceImpactPaths(changes);
    const generated=[];
    for (const {status,path} of changes) {
        if (status!=='M' || !GENERATED_PREPARATION_OUTPUTS.has(path) || statuses.get(path).length!==1) continue;
        if (!regularModification(path)) { sourcePaths.push(path);continue; }
        generated.push({path,classification:'unrelated',reason:'generated-preparation-output',owners:[],
            evidence:['regular artifact owned by mandatory candidate preparation and freshness checks']});
    }
    const changedPaths=[...new Set(sourcePaths)].sort();
    const proofs=new Map();
    const phpPaths=changedPaths.filter(path=>path.startsWith('app/') && path.endsWith('.php'));
    const modifiedPaths=new Set(changes.filter(({status,path})=>status==='M' && phpPaths.includes(path)
        && regularModification(path)).map(({path})=>path));
    const runtimeImpact=phpPaths.length===0 && !statuses.has('app/runtime/modules.php')
        ? new Map() : deriveRuntimeCapacityImpact(
        readBlob('before','app/runtime/modules.php'),readBlob('after','app/runtime/modules.php'),
        phpPaths,modifiedPaths,readBlob,proofs,
    );
    const testPaths=changedPaths.filter(path=>path.startsWith('tests/'));
    if (testPaths.length>0) {
        const testProofs=new Map();
        for (const [path,owners] of deriveTestCapacityImpact(testPaths,changes,readBlob,testProofs)) {
            if (statuses.get(path)?.includes('M') && !regularModification(path) && owners.length===0) continue;
            runtimeImpact.set(path,owners);
        }
        for (const [path,proof] of testProofs) proofs.set(path,proof);
    }
    const selection=changedPaths.length===0 ? {owners:[],unknownPaths:[],decisions:[]}
        : deriveRequiredCapacityOwners(changedPaths,runtimeImpact,proofs);
    const byPath=new Map([...selection.decisions,...generated].map(row=>[row.path,row]));
    const changed_paths=[...statuses.keys()].sort();
    const impact={schema_version:CAPACITY_IMPACT_SCHEMA,base_sha:base,candidate_sha:candidate,
        changed_paths,changes:changed_paths.map(path=>({...byPath.get(path),statuses:statuses.get(path)})),
        dependency_objects:objectEvidence(),unresolved_paths:selection.unknownPaths,required_owners:selection.owners,
        decisions:Object.fromEntries(logCapacityPolicy().owners.map(owner=>[
            owner,selection.owners.includes(owner)?'required':'not_applicable',
        ]))};
    return {changedPaths,runtimeImpact,proofs,owners:selection.owners,impact};
}

/** Read a bounded, complete GitHub REST collection and reject duplicate or truncated pages.
 * @param {function(string,string=,(unknown|null)=):unknown} call Authenticated REST API adapter.
 * @param {string} path Collection endpoint without pagination query.
 * @param {string} key Array property returned by GitHub.
 * @returns {unknown[]} Complete provider rows with unique positive IDs.
 */
export function completeRows(call,path,key) {
    const rows=[];
    const ids=new Set();
    let total=null;
    for (let page=1;page<=CAPACITY_MAX_PAGES;page++) {
        const response=call(path+(path.includes('?')?'&':'?')+`per_page=100&page=${page}`);
        if (!Number.isSafeInteger(response?.total_count) || response.total_count<0
            || response.total_count>CAPACITY_MAX_PAGES*100
            || total!==null && response.total_count!==total
            || !Array.isArray(response[key])) {
            throw new Error('BLOCKED GitHub capacity inventory is malformed or changed.');
        }
        total=response.total_count;
        const expected=Math.min(100,total-rows.length);
        if (response[key].length!==expected) {
            throw new Error('BLOCKED GitHub capacity inventory is incomplete.');
        }
        for (const row of response[key]) {
            if (!Number.isSafeInteger(row?.id) || row.id<1 || ids.has(row.id)) {
                throw new Error('BLOCKED duplicate or malformed GitHub capacity record.');
            }
            ids.add(row.id);
            rows.push(row);
        }
        if (rows.length===total) return rows;
    }
    throw new Error('BLOCKED GitHub capacity inventory exceeds its page bound.');
}

/** Translate required owner selection to the workflow's explicit dispatch input.
 * @param {string[]} owners Owners required by the immutable diff.
 * @returns {'archive'|'export'|'all'} Exact workflow input.
 */
export function capacityInputForOwners(owners) {
    const policy=logCapacityPolicy();
    if (!Array.isArray(owners) || owners.length===0
        || owners.some(owner=>!policy.owners.includes(owner))) {
        throw new Error('BLOCKED capacity owner selection is empty or unsupported.');
    }
    return owners.length===policy.owners.length ? 'all' : owners[0];
}

/** Parse the workflow run-name input and ensure it covers every required owner.
 * @param {string} title Server-provided workflow display title.
 * @param {string} candidate Exact event head SHA.
 * @param {string[]} requiredOwners Owners selected from P-to-A.
 * @returns {string|null} Recognized capacity input or null when the run is unrelated.
 */
export function capacityRunInput(title,candidate,requiredOwners) {
    if (typeof title!=='string') return null;
    const match=/^Log capacity (archive|export|all) ([a-f0-9]{40})$/.exec(title);
    if (!match || match[2]!==candidate) return null;
    const selected=match[1]==='all' ? logCapacityPolicy().owners : [match[1]];
    return requiredOwners.every(owner=>selected.includes(owner)) ? match[1] : null;
}

/** Parse strict JSON bytes while rejecting object arrays and malformed UTF-8.
 * @param {Buffer} bytes Complete verified artifact entry.
 * @returns {Record<string,unknown>} Parsed JSON object.
 */
function parseJsonObject(bytes) {
    let value;
    try { value=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(bytes)); }
    catch { throw new Error('BLOCKED capacity artifact JSON is malformed.'); }
    if (!value || typeof value!=='object' || Array.isArray(value)) {
        throw new Error('BLOCKED capacity artifact JSON must be an object.');
    }
    return value;
}

/** Require one report and its workflow-created attestation to describe the exact measured owner.
 * @param {Map<string,Buffer>} entries Provider-authenticated archive entries.
 * @param {{owner:string,engine:string,runId:string,attempt:number,candidate:string,base:string,workflowSha:string}} expected Server-owned identities.
 * @returns {Record<string,unknown>} Normalized report accepted by verifyCapacityReports.
 */
export function validateCapacityArtifact(entries,expected) {
    if (!(entries instanceof Map) || entries.size!==EXPECTED_REPORT_FILES.length
        || EXPECTED_REPORT_FILES.some(name=>!Buffer.isBuffer(entries.get(name)))) {
        throw new Error('BLOCKED capacity artifact entries are incomplete or unexpected.');
    }
    const reportBytes=entries.get('latest.json');
    const report=parseJsonObject(reportBytes);
    const proof=parseJsonObject(entries.get('log-capacity-attestation.json'));
    if (Object.keys(proof).sort().join('|')!==ATTESTATION_KEYS.slice().sort().join('|')
        || proof.schema_version!==1 || proof.owner!==expected.owner || proof.engine!==expected.engine
        || proof.source_sha!==expected.candidate || proof.base_sha!==expected.base
        || proof.workflow_run!==expected.runId || proof.workflow_attempt!==String(expected.attempt)
        || proof.workflow_sha!==expected.workflowSha || proof.workload!==200000
        || proof.status!=='PASS' || !/^([a-f0-9]{64})$/.test(proof.report_sha256 ?? '')
        || createHashHex(reportBytes)!==proof.report_sha256) {
        throw new Error('BLOCKED capacity attestation identity or original report digest differs.');
    }
    if (expected.workflowSha!==expected.candidate
        || report.status!=='PASS' || report.source?.head_sha!==expected.candidate
        || report.source?.comparison_base!==expected.base || report.source?.requested_base!==expected.base
        || report.source?.worktree_dirty!==false || !Array.isArray(report.tasks)
        || report.tasks.length!==1) {
        throw new Error('BLOCKED central capacity report identity or PASS outcome differs.');
    }
    const taskId=expected.owner==='archive' ? 'log-archive-capacity' : 'log-export-capacity';
    const expectedTest=expected.owner==='archive'
        ? 'admin_log_archive_scheduler_database_test.php'
        : 'admin_log_export_job_load_test.php';
    const task=report.tasks[0];
    const inventory=task?.details?.execution_inventory;
    const results=task?.details?.tests;
    const counts=task?.counts;
    if (task?.id!==taskId || task.status!=='PASS' || !Array.isArray(inventory)
        || inventory.length!==1 || !Array.isArray(results) || results.length!==1
        || !counts || counts.passed!==1 || counts.failed!==0 || counts.skipped!==0
        || counts.blocked!==0 || counts.total!==1) {
        throw new Error('BLOCKED capacity suite task or one-child execution inventory differs.');
    }
    const child=inventory[0];
    if (!child || typeof child!=='object' || Array.isArray(child)
        || Object.keys(child).sort().join('|')!=='arguments|classification|test|workload'
        || child.test!==expectedTest
        || child.classification!=='capacity' || JSON.stringify(child.arguments)!=='["--capacity"]'
        || child.workload!==200000) {
        throw new Error('BLOCKED capacity execution inventory does not prove the fixed workload.');
    }
    const test=results[0];
    if (test?.name!==expectedTest || test.status!=='PASS' || test.exit_code!==0
        || test.timed_out!==false || test.metrics?.verified_capacity_rows!==200000) {
        throw new Error('BLOCKED exact capacity fixture lacks one real PASS result.');
    }
    const normalized={
        owner:proof.owner,
        engine:proof.engine,
        source_sha:proof.source_sha,
        base_sha:proof.base_sha,
        workflow_run:Number(proof.workflow_run),
        workflow_sha:proof.workflow_sha,
        workload:proof.workload,
        status:proof.status,
    };
    if (Object.keys(normalized).sort().join('|')!==REPORT_KEYS.slice().sort().join('|')) {
        throw new Error('BLOCKED normalized capacity report shape differs.');
    }
    return normalized;
}

/** Hash complete artifact report bytes using the gate's raw-byte binding.
 * @param {Buffer} bytes Original latest.json bytes.
 * @returns {string} Lowercase SHA-256 hex digest.
 */
function createHashHex(bytes) {
    return createHash('sha256').update(bytes).digest('hex');
}

/** Safely encode a branch name as path segments for GitHub's git/ref endpoint.
 * @param {string} branch Feature branch from the trusted integration record.
 * @returns {string} Encoded slash-separated ref path.
 */
function encodedBranch(branch) {
    if (typeof branch!=='string' || !/^feature\/[A-Za-z0-9._/-]+$/.test(branch)
        || branch.includes('..') || branch.endsWith('/') || branch.split('/').some(part=>!part || part.startsWith('.'))) {
        throw new Error('BLOCKED source branch is malformed.');
    }
    return branch.split('/').map(encodeURIComponent).join('/');
}

/** Validate exact candidate, base, run, attempt and workflow owner identity.
 * @param {unknown} run GitHub Actions run row.
 * @param {{repository:string,sourceBranch:string,candidate:string,base:string}} expected Immutable source identity.
 * @returns {Record<string,unknown>} Exact accepted workflow run.
 */
export function validateCapacityRun(run,expected) {
    const attempt=run?.run_attempt;
    const allowedActors=new Set([expected.repository.split('/')[0].toLowerCase(),'github-actions[bot]']);
    const actorLogins=[run?.actor?.login,run?.triggering_actor?.login].filter(value=>value!==undefined);
    if (!Number.isSafeInteger(run?.id) || run.id<1 || !Number.isSafeInteger(attempt) || attempt<1
        || run.path!==CAPACITY_WORKFLOW_PATH || run.event!=='workflow_dispatch'
        || run.repository?.full_name!==expected.repository
        || run.head_repository?.full_name!==expected.repository
        || actorLogins.length===0
        || actorLogins.some(login=>typeof login!=='string' || !allowedActors.has(login.toLowerCase()))
        || run.head_branch!==expected.sourceBranch || run.head_sha!==expected.candidate
        || !['queued','requested','waiting','pending','in_progress','completed'].includes(run.status)
        || (run.status==='completed' && run.conclusion!=='success')
        || !capacityRunInput(run.display_title,expected.candidate,expected.requiredOwners)) {
        throw new Error('BLOCKED capacity workflow run differs from the exact selected A/P request.');
    }
    return run;
}

/** Retry short-lived provider 404/5xx reads for one known run; never repeat dispatch here.
 * @param {function():unknown} read Provider operation for the already selected run.
 * @param {function(number):Promise<void>} pause Delay adapter.
 * @param {function():number} now Monotonic millisecond clock.
 * @param {number} deadline Absolute deadline.
 * @returns {Promise<unknown>} Successful provider response.
 */
async function retryKnownRunRead(read,pause,now,deadline) {
    let lastError;
    while (now()<deadline) {
        try { return read(); }
        catch (error) {
            lastError=error;
            if (!isTransientReadError(error)) throw error;
            await pause(CAPACITY_POLL_INTERVAL_MS);
        }
    }
    throw lastError ?? new Error('BLOCKED capacity run read timed out.');
}

/** Identify provider errors safe to retry after an exact run id is already known.
 * @param {unknown} error Provider or transport failure.
 * @returns {boolean} True for temporary not-found and server/transport errors only.
 */
function isTransientReadError(error) {
    const message=String(error?.message ?? error);
    return /BLOCKED_API_NOT_FOUND|BLOCKED_API_PROVIDER|ETIMEDOUT|ECONNRESET|EAI_AGAIN/.test(message);
}

/** Wait for one known server run to complete, then authenticate run and job identities.
 * @param {string} repository Exact owner/repository.
 * @param {number} runId Server-owned workflow run id.
 * @param {number} attempt Selected server run attempt.
 * @param {ExpectedCapacity} expected Exact candidate/base/source branch and owner selection.
 * @param {CapacityAdapters} adapters Read-only API, delay and monotonic clock adapters.
 * @returns {Promise<{run:Record<string,unknown>,jobs:unknown[]}>} Completed successful run and complete attempt jobs.
 */
export async function waitForCapacityRun(repository,runId,attempt,expected,adapters={}) {
    const call=adapters.api ?? api;
    const pause=adapters.pause ?? (milliseconds=>new Promise(resolve=>setTimeout(resolve,milliseconds)));
    const now=adapters.now ?? (()=>performance.now());
    const deadline=now()+CAPACITY_WAIT_TIMEOUT_MS;
    while (now()<deadline) {
        const current=await retryKnownRunRead(
            ()=>call(`repos/${repository}/actions/runs/${runId}`),pause,now,deadline,
        );
        if (current?.run_attempt!==attempt) {
            throw new Error('BLOCKED capacity workflow attempt was rerun or superseded.');
        }
        const run=await retryKnownRunRead(
            ()=>call(`repos/${repository}/actions/runs/${runId}/attempts/${attempt}`),pause,now,deadline,
        );
        validateCapacityRun(run,expected);
        if (run.status==='completed') {
            if (run.conclusion!=='success') throw new Error('BLOCKED capacity workflow run failed.');
            const jobs=completeRows(call,
                `repos/${repository}/actions/runs/${runId}/attempts/${attempt}/jobs`,'jobs');
            return {run,jobs};
        }
        if (!['queued','requested','waiting','pending','in_progress'].includes(run.status)) {
            throw new Error('BLOCKED capacity workflow returned an unsupported run state.');
        }
        await pause(CAPACITY_POLL_INTERVAL_MS);
    }
    throw new Error('BLOCKED capacity workflow did not finish before its deadline.');
}

/** Find exact, uniquely named successful matrix jobs for the required owner/engine pairs.
 * @param {unknown[]} jobs Complete server-owned jobs for the selected run attempt.
 * @param {string[]} owners Required owners from the P-to-A path delta.
 * @param {Record<string,unknown>} run Authenticated run attempt, including its provider display title.
 * @returns {Map<string,Record<string,unknown>>} Validated jobs keyed by owner and engine.
 */
export function validateCapacityJobs(jobs,owners,run) {
    if (!Array.isArray(jobs)) throw new Error('BLOCKED capacity job inventory is malformed.');
    const result=new Map();
    const engines=logCapacityPolicy().engines;
    for (const owner of owners) {
        for (const engine of engines) {
            const slug=engine.replaceAll(':','-').replaceAll('.','-');
            const name=`Log capacity ${owner} / ${slug}`;
            const matches=jobs.filter(job=>job?.name===name);
            if (matches.length!==1) throw new Error('BLOCKED capacity owner job is missing or duplicated: '+name);
            const job=matches[0];
            if (job.run_id!==run.id || job.run_attempt!==run.run_attempt || job.head_sha!==run.head_sha
                || job.status!=='completed'
                || job.conclusion!=='success' || !Number.isSafeInteger(job.id) || job.id<1
                || job.workflow_name!==run.display_title
                || typeof job.started_at!=='string' || Number.isNaN(Date.parse(job.started_at))
                || typeof job.completed_at!=='string' || Number.isNaN(Date.parse(job.completed_at))) {
                throw new Error('BLOCKED capacity matrix job identity or result is not successful: '+name);
            }
            result.set(`${owner}|${engine}`,job);
        }
    }
    return result;
}

/** Authenticate per-owner/engine artifact metadata and report bytes for one completed run attempt.
 * @param {string} repository Exact owner/repository.
 * @param {Record<string,unknown>} run Completed attempt-specific workflow run.
 * @param {Map<string,Record<string,unknown>>} jobs Exact successful matrix jobs.
 * @param {string[]} owners Required owners.
 * @param {{base:string,candidate:string,sourceBranch:string}} source Immutable source identity.
 * @param {CapacityAdapters} adapters Optional provider/artifact byte readers.
 * @returns {{reports:Record<string,unknown>[],artifacts:Record<string,unknown>[]}} Normalized records and exact provider artifact identities.
 */
export function readCapacityArtifacts(repository,run,jobs,owners,source,adapters={}) {
    const call=adapters.api ?? api;
    const artifacts=completeRows(call,`repos/${repository}/actions/runs/${run.id}/artifacts`,'artifacts');
    const normalized=[];
    const records=[];
    for (const owner of owners) {
        for (const engine of logCapacityPolicy().engines) {
            const key=`${owner}|${engine}`;
            const job=jobs.get(key);
            const slug=engine.replaceAll(':','-').replaceAll('.','-');
            const name=`log-capacity-${owner}-${slug}`;
            const matches=artifacts.filter(artifact=>artifact?.name===name);
            if (matches.length!==1) throw new Error('BLOCKED capacity artifact is missing or duplicated: '+name);
            const artifact=matches[0];
            if (!Number.isSafeInteger(artifact.id) || artifact.id<1
                || artifact.workflow_run?.id!==run.id || artifact.expired!==false
                || !DIGEST_PATTERN.test(artifact.digest ?? '')
                || !Number.isSafeInteger(artifact.size_in_bytes) || artifact.size_in_bytes<22
                || !Number.isSafeInteger(Date.parse(artifact.created_at ?? ''))
                || Date.parse(artifact.created_at)<Date.parse(job.started_at)) {
                throw new Error('BLOCKED capacity artifact provider identity or attempt-time binding differs: '+name);
            }
            const transport=readCoverageArtifact(repository,artifact.id,String(run.id),artifact.digest,
                name,EXPECTED_REPORT_FILES,adapters);
            const report=validateCapacityArtifact(transport.entries,{
                owner,engine,runId:String(run.id),attempt:run.run_attempt,
                candidate:source.candidate,base:source.base,workflowSha:run.head_sha,
            });
            normalized.push(report);
            records.push({owner,engine,name,artifact_id:artifact.id,artifact_digest:artifact.digest});
        }
    }
    return {reports:normalized,artifacts:records};
}

/** Validate a complete workflow run and all owner evidence against P/A.
 * @param {string} repository Exact owner/repository.
 * @param {Record<string,unknown>} run Known exact workflow-run identity.
 * @param {string[]} owners Required capacity owners.
 * @param {{sourceBranch:string,candidate:string,base:string,changedPaths:object[]}} source Immutable source and changed-path evidence.
 * @param {CapacityAdapters} adapters Optional read-only server and artifact transports.
 * @returns {Record<string,unknown>} Compact, verified run/artifact receipt.
 */
export function verifyCapacityRunEvidence(repository,run,owners,source,adapters={}) {
    validateCapacityRun(run,{...source,requiredOwners:owners});
    if (run.status!=='completed' || run.conclusion!=='success') {
        throw new Error('BLOCKED capacity workflow is not complete and successful.');
    }
    const jobs=validateCapacityJobs(source.jobs,owners,run);
    const artifactEvidence=readCapacityArtifacts(repository,run,jobs,owners,source,adapters);
    const policy=verifyCapacityReports({
        changedPaths:source.changedPaths,
        runtimeImpact:source.runtimeImpact,
        proofs:source.proofs,
        reports:artifactEvidence.reports,
        sourceSha:source.candidate,
        baseSha:source.base,
        workflowRun:run.id,
        workflowSha:run.head_sha,
    });
    if (!policy.ok || policy.status!=='verified'
        || JSON.stringify(policy.requiredOwners)!==JSON.stringify(owners)) {
        throw new Error('BLOCKED independent capacity policy rejected the authenticated owner evidence.');
    }
    return {
        candidate_sha:source.candidate,
        base_sha:source.base,
        decision:'verified',
        owners,
        workflow_run:String(run.id),
        workflow_attempt:String(run.run_attempt),
        workflow_sha:run.head_sha,
        source_branch:source.sourceBranch,
        workflow_path:CAPACITY_WORKFLOW_PATH,
        event:run.event,
        artifacts:artifactEvidence.artifacts,
    };
}

/** Parse the exact prior compact result used by a read-only verify invocation.
 * @param {string|undefined} raw LAST_CAPACITY_REPORT JSON from the prior qualification step.
 * @returns {Record<string,unknown>} Strictly validated prior receipt.
 */
export function parseLastCapacityReport(raw) {
    if (typeof raw!=='string' || raw.length===0 || Buffer.byteLength(raw,'utf8')>128*1024) {
        throw new Error('BLOCKED verify mode requires a bounded LAST_CAPACITY_REPORT value.');
    }
    let value;
    try { value=JSON.parse(raw); }
    catch { throw new Error('BLOCKED LAST_CAPACITY_REPORT is malformed JSON.'); }
    if (!value || typeof value!=='object' || Array.isArray(value)) {
        throw new Error('BLOCKED LAST_CAPACITY_REPORT must be an object.');
    }
    return value;
}

/** Require the compact report to use exactly one documented decision shape.
 * @param {Record<string,unknown>} value Prior trusted output parsed from JSON.
 * @returns {void} Throws if fields are missing, extra or malformed.
 */
function validatePriorReportShape(value) {
    const impact=value.impact;
    const impactKeys=['schema_version','sha256','decisions','dispatch','capacity_jobs_dispatched'];
    if (!impact || typeof impact!=='object' || Array.isArray(impact)
        || Object.keys(impact).sort().join('|')!==impactKeys.sort().join('|')
        || impact.schema_version!==CAPACITY_IMPACT_SCHEMA || !DIGEST_PATTERN.test(impact.sha256 ?? '')
        || !['none','new_run','matching_run','retained_equivalent'].includes(impact.dispatch)) {
        throw new Error('BLOCKED prior capacity impact receipt is missing or malformed.');
    }
    if (value.decision==='not_applicable') {
        const keys=['candidate_sha','base_sha','decision','owners','impact'];
        if (Object.keys(value).sort().join('|')!==keys.sort().join('|')
            || !SHA_PATTERN.test(value.candidate_sha ?? '') || !SHA_PATTERN.test(value.base_sha ?? '')
            || !Array.isArray(value.owners) || value.owners.length!==0 || impact.dispatch!=='none') {
            throw new Error('BLOCKED prior not-applicable capacity report shape differs.');
        }
        return;
    }
    const keys=['candidate_sha','base_sha','decision','owners','workflow_run','workflow_attempt',
        'workflow_sha','source_branch','workflow_path','event','artifacts','impact'];
    if (Object.hasOwn(value,'evidence_candidate_sha')) {
        keys.push('evidence_candidate_sha','integration_only_paths');
        if (!SHA_PATTERN.test(value.evidence_candidate_sha ?? '') || !Array.isArray(value.integration_only_paths)
            || !value.integration_only_paths.every(path=>INTEGRATION_ONLY_CAPACITY_REUSE_PATHS.has(path))
            || impact.dispatch!=='retained_equivalent') {
            throw new Error('BLOCKED capacity reuse receipt has invalid source or integration-control paths.');
        }
    } else if (!['new_run','matching_run'].includes(impact.dispatch)) {
        throw new Error('BLOCKED verified capacity receipt has no exact dispatched workflow.');
    }
    if (Object.keys(value).sort().join('|')!==keys.sort().join('|')
        || value.decision!=='verified' || !SHA_PATTERN.test(value.candidate_sha ?? '')
        || !SHA_PATTERN.test(value.base_sha ?? '') || !/^[1-9]\d*$/.test(value.workflow_run ?? '')
        || !/^[1-9]\d*$/.test(value.workflow_attempt ?? '') || !SHA_PATTERN.test(value.workflow_sha ?? '')
        || typeof value.source_branch!=='string' || value.workflow_path!==CAPACITY_WORKFLOW_PATH
        || value.event!=='workflow_dispatch' || !Array.isArray(value.owners)
        || !Array.isArray(value.artifacts)) {
        throw new Error('BLOCKED prior verified capacity report shape differs.');
    }
}

/** Bind the complete impact analysis to the compact receipt used by publication.
 * @param {ReturnType<typeof readCapacityImpact>} selection Immutable classification and reasons.
 * @param {'none'|'new_run'|'matching_run'|'retained_equivalent'} dispatch How this invocation obtained evidence.
 * @returns {{schema_version:number,sha256:string,decisions:object,dispatch:string,capacity_jobs_dispatched:number}} Digest and observed dispatch scope in the integration seal.
 */
function capacityImpactReceipt(selection,dispatch) {
    return {schema_version:CAPACITY_IMPACT_SCHEMA,
        sha256:'sha256:'+createHashHex(JSON.stringify(selection.impact)),decisions:selection.impact.decisions,
        dispatch,capacity_jobs_dispatched:dispatch==='new_run'?selection.owners.length*logCapacityPolicy().engines.length:0};
}

/** Retain explanations separately from the compact workflow output.
 * @param {Record<string,unknown>} receipt Original authenticated capacity result.
 * @param {ReturnType<typeof readCapacityImpact>} selection Immutable classification and reasons.
 * @param {'none'|'new_run'|'matching_run'|'retained_equivalent'} dispatch How this invocation obtained evidence.
 * @param {CapacityAdapters} adapters Optional complete report callback.
 * @returns {Record<string,unknown>} Original capacity result with a bound impact receipt.
 */
function retainCapacityImpact(receipt,selection,dispatch,adapters) {
    const impact=capacityImpactReceipt(selection,dispatch);
    const report={...receipt,impact};
    const reuse_reason=dispatch==='matching_run' ? 'Existing workflow matches the exact source, base, owners and attempt.'
        : dispatch==='retained_equivalent' ? 'Original verified candidate and prepared candidate share a frozen parent and differ only in reviewed integration controls.'
            : null;
    adapters.reportImpact?.({analysis:selection.impact,receipt:report,reuse_reason});
    return report;
}

/** Write one trusted output row for the root workflow.
 * @param {string} path GitHub-provided output-file path.
 * @param {Record<string,unknown>} report Compact verified/not-applicable report.
 * @returns {void} Appends the JSON report using the workflow output protocol.
 */
export function writeWorkflowOutput(path,report) {
    if (typeof path!=='string' || path.length===0 || path.includes('\n') || path.includes('\r')) {
        throw new Error('BLOCKED GITHUB_OUTPUT is unavailable.');
    }
    const encoded=JSON.stringify(report);
    if (encoded.includes('\n') || encoded.includes('\r')) {
        throw new Error('BLOCKED compact capacity report is not one output line.');
    }
    appendFileSync(path,`report=${encoded}\n`,{encoding:'utf8',mode:0o600});
}

/** Poll the workflow collection after dispatch until one exact new capacity run appears.
 * @param {string} repository Exact repository.
 * @param {string} sourceBranch Selected feature branch.
 * @param {string} candidate Exact source A.
 * @param {string[]} owners Required owner selection.
 * @param {Set<number>} before Run IDs visible before dispatch.
 * @param {CapacityAdapters} adapters API and delay/clock adapters.
 * @returns {Promise<Record<string,unknown>>} Newly discovered exact run.
 */
export async function discoverDispatchedCapacityRun(
    repository,sourceBranch,candidate,owners,before,adapters={},
) {
    const call=adapters.api ?? api;
    const pause=adapters.pause ?? (milliseconds=>new Promise(resolve=>setTimeout(resolve,milliseconds)));
    const now=adapters.now ?? (()=>performance.now());
    const deadline=now()+CAPACITY_WAIT_TIMEOUT_MS;
    const expected={repository,sourceBranch,candidate,requiredOwners:owners};
    while (now()<deadline) {
        try {
            const runs=completeRows(call,`repos/${repository}/actions/workflows/gallery-workflows.yml/runs`
                +`?branch=${encodeURIComponent(sourceBranch)}&head_sha=${candidate}&event=workflow_dispatch`,'workflow_runs');
            const fresh=runs.filter(run=>!before.has(run.id)
                && run.path===CAPACITY_WORKFLOW_PATH && run.event==='workflow_dispatch'
                && run.head_branch===sourceBranch && run.head_sha===candidate
                && capacityRunInput(run.display_title,candidate,owners));
            if (fresh.length>1) throw new Error('BLOCKED dispatched capacity run discovery is ambiguous.');
            if (fresh.length===1) return validateCapacityRun(fresh[0],expected);
        } catch (error) {
            if (!isTransientReadError(error)) throw error;
        }
        await pause(CAPACITY_POLL_INTERVAL_MS);
    }
    throw new Error('BLOCKED dispatched capacity workflow run was not discoverable before its deadline.');
}

/** Poll one selected workflow run until it completes without ever issuing another dispatch.
 * @param {string} repository Exact repository.
 * @param {Record<string,unknown>} selected Server-owned run row.
 * @param {ExpectedCapacity} expected Exact source/branch/owner selection.
 * @param {CapacityAdapters} adapters API and delay/clock adapters.
 * @returns {Promise<{run:Record<string,unknown>,jobs:unknown[]}>} Successful attempt and complete actual jobs.
 */
export async function waitForSelectedCapacityRun(repository,selected,expected,adapters={}) {
    const attempt=selected.run_attempt;
    return waitForCapacityRun(repository,selected.id,attempt,expected,adapters);
}

/** Authenticate the explicit retained run and bind its capacity results to an equivalent candidate.
 * @param {string} runId Explicit original capacity workflow run ID.
 * @param {ExpectedCapacity} expected New candidate and required owners from its immutable Git delta.
 * @param {CapacityAdapters} adapters Read-only API, Git and artifact transports.
 * @returns {Promise<Record<string,unknown>>} Verified receipt preserving both candidate identities.
 */
async function reuseEquivalentCapacity(runId,expected,adapters) {
    if (!/^[1-9]\d*$/.test(runId)) throw new Error('BLOCKED invalid retained capacity run ID.');
    const {repository,base,candidate,sourceBranch,requiredOwners}=expected;
    const call=adapters.api ?? api;
    const execute=adapters.execute ?? capacityGit;
    const selected=call(`repos/${repository}/actions/runs/${runId}`);
    if (String(selected?.id)!==runId || selected.status!=='completed' || selected.conclusion!=='success') {
        throw new Error('BLOCKED retained capacity run is missing, unfinished or unsuccessful.');
    }
    const retained=selected.head_sha;
    const integrationOnlyPaths=readEquivalentCapacityInputs(base,retained,candidate,execute);
    const earlierImpact=readCapacityImpact(base,retained,execute);
    if (JSON.stringify(earlierImpact.owners)!==JSON.stringify(requiredOwners)) {
        throw new Error('BLOCKED retained and prepared candidates require different capacity owners.');
    }
    if (call(`repos/${repository}/git/ref/heads/${encodedBranch(sourceBranch)}`)?.object?.sha!==candidate) {
        throw new Error('BLOCKED source branch no longer points at the prepared candidate.');
    }
    const previous={...expected,candidate:retained,changedPaths:earlierImpact.changedPaths,
        runtimeImpact:earlierImpact.runtimeImpact,proofs:earlierImpact.proofs};
    const {run,jobs}=await waitForSelectedCapacityRun(repository,selected,previous,adapters);
    const evidence=verifyCapacityRunEvidence(repository,run,requiredOwners,{...previous,jobs},adapters);
    return {...evidence,candidate_sha:candidate,evidence_candidate_sha:retained,integration_only_paths:integrationOnlyPaths};
}

/** Dispatch or reuse one exact capacity run and authenticate its raw reports.
 * @param {Record<string,string|undefined>} env Workflow input/environment identity.
 * @param {CapacityAdapters} adapters Optional injectable Git, REST, artifact, wait and output transports.
 * @returns {Promise<Record<string,unknown>>} Compact trusted outcome.
 */
export async function qualifyLogCapacity(env=process.env,adapters={}) {
    const repository=env.REPOSITORY;
    const sourceBranch=env.SOURCE_BRANCH;
    const candidate=env.CANDIDATE_SHA;
    const base=env.DEVELOP_SHA;
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository ?? '') || !SHA_PATTERN.test(candidate ?? '')
        || !SHA_PATTERN.test(base ?? '')) {
        throw new Error('BLOCKED exact repository, candidate and develop base are required.');
    }
    const execute=adapters.execute ?? capacityGit;
    const selection=readCapacityImpact(base,candidate,execute);
    // Keep the reasons available even if a required workload later fails.
    adapters.reportImpact?.({analysis:selection.impact,receipt:null,reuse_reason:null});
    if (selection.owners.length===0) {
        if (env.CAPACITY_EVIDENCE_RUN) throw new Error('BLOCKED capacity reuse was requested for an unrelated candidate.');
        return retainCapacityImpact({candidate_sha:candidate,base_sha:base,decision:'not_applicable',owners:[]},
            selection,'none',adapters);
    }
    encodedBranch(sourceBranch);
    const ownerInput=capacityInputForOwners(selection.owners);
    const call=adapters.api ?? api;
    const expected={repository,sourceBranch,candidate,base,requiredOwners:selection.owners,
        changedPaths:selection.changedPaths,runtimeImpact:selection.runtimeImpact,proofs:selection.proofs};
    if (env.CAPACITY_EVIDENCE_RUN) {
        const receipt=await reuseEquivalentCapacity(env.CAPACITY_EVIDENCE_RUN,expected,adapters);
        return retainCapacityImpact(receipt,selection,'retained_equivalent',adapters);
    }
    const runsPath=`repos/${repository}/actions/workflows/gallery-workflows.yml/runs`
        +`?branch=${encodeURIComponent(sourceBranch)}&head_sha=${candidate}&event=workflow_dispatch`;
    const beforeRuns=completeRows(call,runsPath,'workflow_runs');
    const matching=beforeRuns.filter(run=>run.path===CAPACITY_WORKFLOW_PATH
        && run.event==='workflow_dispatch' && run.head_branch===sourceBranch
        && run.head_sha===candidate && capacityRunInput(run.display_title,candidate,selection.owners));
    if (matching.length>1) {
        throw new Error('BLOCKED multiple exact capacity workflow runs are ambiguous.');
    }
    let selected=matching[0] ?? null;
    const dispatch=selected?'matching_run':'new_run';
    if (selected) {
        validateCapacityRun(selected,expected);
    } else {
        const ref=call(`repos/${repository}/git/ref/heads/${encodedBranch(sourceBranch)}`);
        if (ref?.object?.sha!==candidate) {
            throw new Error('BLOCKED source branch no longer points at the selected candidate.');
        }
        const beforeIds=new Set(beforeRuns.map(run=>run.id));
        try {
            (adapters.dispatch ?? ((path,payload)=>call(path,'POST',payload)))(
                `repos/${repository}/actions/workflows/gallery-workflows.yml/dispatches`,
                {ref:sourceBranch,inputs:{log_capacity:ownerInput,checkout_ref:candidate,source_base:base}},
            );
        } catch (error) {
            // A transport failure may happen after GitHub accepted the dispatch.
            // Search once boundedly; never issue a second POST in this invocation.
            if (!isTransientReadError(error)) throw error;
        }
        selected=await discoverDispatchedCapacityRun(repository,sourceBranch,candidate,
            selection.owners,beforeIds,adapters);
    }
    const {run,jobs}=await waitForSelectedCapacityRun(repository,selected,expected,adapters);
    const verified=verifyCapacityRunEvidence(repository,run,selection.owners,
        {...expected,jobs},adapters);
    return retainCapacityImpact(verified,selection,dispatch,adapters);
}

/** Re-read one existing successful capacity run without dispatching a replacement.
 * @param {Record<string,string|undefined>} env Exact source/run input environment.
 * @param {CapacityAdapters} adapters Optional injectable Git, REST and artifact transports.
 * @returns {Promise<Record<string,unknown>>} Reverified compact trusted outcome.
 */
export async function verifyLogCapacity(env=process.env,adapters={}) {
    const prior=parseLastCapacityReport(env.LAST_CAPACITY_REPORT);
    validatePriorReportShape(prior);
    const repository=env.REPOSITORY,candidate=env.CANDIDATE_SHA,base=env.DEVELOP_SHA;
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository ?? '') || !SHA_PATTERN.test(candidate ?? '')
        || !SHA_PATTERN.test(base ?? '') || prior.candidate_sha!==candidate || prior.base_sha!==base) {
        throw new Error('BLOCKED prior capacity report differs from the selected exact source/base.');
    }
    if (env.CAPACITY_EVIDENCE_RUN || Object.hasOwn(prior,'evidence_candidate_sha')) {
        if (!env.CAPACITY_EVIDENCE_RUN || prior.workflow_run!==env.CAPACITY_EVIDENCE_RUN) {
            throw new Error('BLOCKED prior capacity reuse differs from the explicitly requested run.');
        }
        const verified=await qualifyLogCapacity(env,adapters);
        if (JSON.stringify(prior)!==JSON.stringify(verified)) {
            throw new Error('BLOCKED the retained evidence or integration-control delta changed.');
        }
        return verified;
    }
    const selection=readCapacityImpact(base,candidate,adapters.execute ?? capacityGit);
    const impact=capacityImpactReceipt(selection,prior.impact.dispatch);
    if (JSON.stringify(impact)!==JSON.stringify(prior.impact)) {
        throw new Error('BLOCKED immutable capacity input classification differs from the prior receipt.');
    }
    if (selection.owners.length===0) {
        if (prior.decision!=='not_applicable') {
            throw new Error('BLOCKED prior report contradicts the unrelated source delta.');
        }
        return {candidate_sha:candidate,base_sha:base,decision:'not_applicable',owners:[],impact};
    }
    if (prior.decision!=='verified' || JSON.stringify(prior.owners)!==JSON.stringify(selection.owners)
        || typeof prior.workflow_run!=='string' || !/^[1-9]\d*$/.test(prior.workflow_run)
        || typeof prior.workflow_attempt!=='string' || !/^[1-9]\d*$/.test(prior.workflow_attempt)
        || !SHA_PATTERN.test(prior.workflow_sha ?? '') || !Array.isArray(prior.artifacts)) {
        throw new Error('BLOCKED prior verified capacity run identity is malformed.');
    }
    const call=adapters.api ?? api;
    const current=call(`repos/${repository}/actions/runs/${prior.workflow_run}`);
    if (String(current?.id)!==prior.workflow_run || current.path!==CAPACITY_WORKFLOW_PATH
        || current.head_branch!==env.SOURCE_BRANCH || current.head_sha!==candidate
        || current.event!=='workflow_dispatch' || current.run_attempt!==Number(prior.workflow_attempt)) {
        throw new Error('BLOCKED prior capacity workflow is no longer the exact current run attempt.');
    }
    const expected={repository,sourceBranch:env.SOURCE_BRANCH,candidate,base,
        requiredOwners:selection.owners,changedPaths:selection.changedPaths,
        runtimeImpact:selection.runtimeImpact,proofs:selection.proofs};
    const {run,jobs}=await waitForSelectedCapacityRun(repository,current,expected,adapters);
    const verified=verifyCapacityRunEvidence(repository,run,selection.owners,{...expected,jobs},adapters);
    const same=(left,right)=>JSON.stringify(left)===JSON.stringify(right);
    if (verified.workflow_run!==prior.workflow_run || verified.workflow_attempt!==prior.workflow_attempt
        || verified.workflow_sha!==prior.workflow_sha || verified.source_branch!==prior.source_branch
        || !same(verified.artifacts,prior.artifacts)) {
        throw new Error('BLOCKED re-read capacity artifacts differ from the prior verified receipt.');
    }
    return {...verified,impact};
}

/** Bind the retained full report's original provider bytes to the verified receipt.
 * @param {Record<string,string|undefined>} env Exact integration run and upload outputs.
 * @param {Record<string,unknown>} receipt Independently revalidated compact capacity result.
 * @returns {void} Throws if the provider artifact or its analysis differs.
 */
function verifyImpactArtifact(env,receipt) {
    const reportFile=CAPACITY_IMPACT_ARTIFACT+'.json';
    const report=readCoverageArtifact(env.REPOSITORY,Number(env.CAPACITY_IMPACT_ARTIFACT_ID),
        env.GITHUB_RUN_ID,env.CAPACITY_IMPACT_ARTIFACT_DIGEST,CAPACITY_IMPACT_ARTIFACT,[reportFile]);
    const artifact=parseJsonObject(report.entries.get(reportFile));
    if (JSON.stringify(artifact.receipt)!==JSON.stringify(receipt)
        || !artifact.analysis || 'sha256:'+createHashHex(JSON.stringify(artifact.analysis))!==receipt.impact.sha256) {
        throw new Error('BLOCKED retained capacity impact report differs from the verified receipt.');
    }
}

/** Select qualify or read-only verify mode and publish its result to GITHUB_OUTPUT.
 * @param {string[]} argv Node command arguments.
 * @param {Record<string,string|undefined>} env Workflow environment.
 * @returns {Promise<Record<string,unknown>>} Compact trusted report.
 */
export async function main(argv=process.argv.slice(2),env=process.env) {
    const mode=argv[0];
    if (argv.length!==1 || !['qualify','verify'].includes(mode)) {
        throw new Error('Usage: node .github/scripts/develop-log-capacity.mjs qualify|verify');
    }
    const report=mode==='qualify'
        ? await qualifyLogCapacity(env,{reportImpact:impact=>{
            if (env.CAPACITY_IMPACT_REPORT) {
                writeFileSync(env.CAPACITY_IMPACT_REPORT,JSON.stringify(impact,null,2)+'\n');
            }
        }})
        : await verifyLogCapacity(env);
    if (typeof env.GITHUB_OUTPUT!=='string' || env.GITHUB_OUTPUT.length===0) {
        throw new Error('BLOCKED GitHub workflow output file is unavailable.');
    }
    if (mode==='verify') verifyImpactArtifact(env,report);
    if (mode==='qualify' && env.GITHUB_STEP_SUMMARY) {
        const {decisions,capacity_jobs_dispatched}=report.impact;
        appendFileSync(env.GITHUB_STEP_SUMMARY,`Archive: ${decisions.archive}\n\nExport: ${decisions.export}\n\nCapacity jobs dispatched: ${capacity_jobs_dispatched}\n`);
    }
    writeWorkflowOutput(env.GITHUB_OUTPUT,report);
    return report;
}

if (process.argv[1] && fileURLToPath(import.meta.url)===process.argv[1]) {
    main().catch(error=>{
        process.stderr.write(String(error?.message ?? error)+'\n');
        process.exitCode=1;
    });
}
