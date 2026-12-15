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
import {command,api} from './github-api-transport.mjs';
import {readCoverageArtifact} from './artifact-transport.mjs';
import {deriveRequiredCapacityOwners,verifySelectedCapacityReports,logCapacityPolicy} from './log-capacity-policy.mjs';
import {deriveRuntimeCapacityImpact,fixtureOnlyBootstrap,isStandaloneDeploymentPage,phpCapacityTokens,runtimeOwnerInventory} from './log-capacity-dependencies.mjs';
import {analyzeRegisteredTestGraph,deriveTestCapacityImpact} from './log-capacity-test-dependencies.mjs';
import {capacityDigest,independentPortableRoot,ownerCapacityInputs} from './log-capacity-inputs.mjs';
import {capacityAuditProjection} from './log-capacity-audit-inputs.mjs';
import {createCapacityLifecycle} from './log-capacity-lifecycle.mjs';
import {independentWorkflowChange} from './log-capacity-workflow-inputs.mjs';
import {capacityFixtureCopiedRootEntries,capacityFixtureRouterPrefix,capacityFixtureSupportPaths} from './log-capacity-fixture-inputs.mjs';
import {checkoutRootPhpObservation} from './log-capacity-php-load-inputs.mjs';

/** Injectable hosted/Git transports used only by hermetic fixtures.
 * @typedef {{api?:(path:string,method?:string,payload?:unknown|null)=>unknown,dispatch?:(path:string,payload:unknown)=>unknown,execute?:(executable:string,args:string[])=>string,download?:(repository:string,artifactId:number)=>Buffer,pause?:(milliseconds:number)=>Promise<void>,now?:()=>number,wallTime?:()=>number,checkWaiting?:()=>void,reportImpact?:(report:object)=>void}} CapacityAdapters
 */
/** Git and protected workflow identities for one capacity selection.
 * @typedef {{repository:string,sourceBranch:string,candidate:string,base:string,requiredOwners:string[]}} ExpectedCapacity
 */
/** Observed runtime identity of the protected target runner and PHP provisioning.
 * @typedef {{php:string,image_os:string,image_version:string,arch:string}} CapacityRuntime
 */
/** Run metadata supplied by GitHub for one original Actions attempt.
 * @typedef {{id:number,run_attempt:number,path:string,event:string,head_branch:string,head_sha:string,display_title:string,actor?:{login:string},triggering_actor?:{login:string},status:string,conclusion:string|null,created_at:string,repository:{full_name:string},head_repository:{full_name:string}}} ProviderCapacityRun
 */
/** Server-owned identity and measured timestamps for a single attempt job.
 * @typedef {{id:number,run_id:number,run_attempt:number,head_sha:string,name:string,workflow_name:string,status:string,conclusion:string|null,started_at:string,completed_at:string}} ProviderCapacityJob
 */
/** Verified original artifact reference and its measured environment.
 * @typedef {{owner:string,engine:string,name:string,artifact_id:number,artifact_digest:string,php_version:string,runtime:CapacityRuntime|null,engine_digest:string|null}} CapacityArtifactReference
 */
/** Verified original run identity and all required lane artifacts.
 * @typedef {{candidate_sha:string,base_sha:string,decision:'verified',owners:string[],workflow_run:string,workflow_attempt:string,workflow_sha:string,source_branch:string,workflow_path:string,event:'workflow_dispatch',artifacts:CapacityArtifactReference[]}} CapacityRunEvidence
 */
/** Workload equality proof for two immutable sibling source trees.
 * @typedef {{equivalent:boolean,retained:string|null,target:string|null,reasons:string[]}} OwnerInputProof
 */
/** Authenticated qualification of one required owner for the exact target.
 * @typedef {{owner:string,decision:'applicable_fresh'|'applicable_reused',method:'dispatched'|'joined'|'retained',input_fingerprint:string|null,origin:CapacityRunEvidence,equivalence:OwnerInputProof|null}} OwnerCapacityReceipt
 */
/** Target receipt sealed by the integration workflow and checked at publication.
 * @typedef {{candidate_sha:string,base_sha:string,decision:'verified'|'not_applicable',owners:string[],results:OwnerCapacityReceipt[],runtime:CapacityRuntime|null,impact:{schema_version:number,sha256:string,decisions:Record<string,string>,capacity_jobs_dispatched:number}}} CapacityReceipt
 */
/** Bounded report-only observations for one owner's evidence lookup.
 * @typedef {{rejected?:string[],state?:string,applicability?:string,evidence_equivalence?:string,evidence_selection_ms?:number,evidence_authentication_ms?:number,dispatch_reason?:string,dispatch_status?:string,run_id?:number,method?:string,error?:string,jobs?:Array<{id:number,name:string,started_at:string,completed_at:string}>,lifecycle?:{action:string,reason:string}}} OwnerCapacityTrace
 */
/** Complete impact analysis retained separately from the compact seal.
 * @typedef {{schema_version:number,base_sha:string,candidate_sha:string,changed_paths:string[],changes:Array<{path:string,statuses:string[],classification:string,reason:string,owners:string[],evidence:string[],owner_evidence:Record<string,{resolution:string,before:string|null,after:string|null,chain:string[],semantic_proof:string,details:string[]}>}>,dependency_objects:Array<{side:string,path:string,oid:string|null,mode:string|null}>,inputs:{before:ReturnType<typeof ownerCapacityInputs>,after:ReturnType<typeof ownerCapacityInputs>},unresolved_paths:string[],required_owners:string[],decisions:Record<string,'required'|'not_applicable'>}} CapacityImpact
 */
/** Git object evidence exposed by the classifier's cached immutable input reader.
 * @typedef {{readBlob:(side:string,path:string)=>string|null,listPaths:(side:string)=>string[],object:(side:string,path:string)=>{path:string,oid:string|null,mode:string|null},regularModification:(path:string)=>boolean,objectEvidence:()=>Array<{side:string,path:string,oid:string|null,mode:string|null}>}} CapacityInputReader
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
const CAPACITY_POLL_INTERVAL_MS=15000;
/** Keep initial dispatch discovery responsive while budgeting longer result polling.
 * Type: number. Units: milliseconds. Scope: one submitted dispatch.
 * Consumers: discoverDispatchedCapacityRun.
 * Rationale: register the new provider run before starting the longer workload observation.
 */
const CAPACITY_DISCOVERY_INTERVAL_MS=5000;
/** Bound the number of complete REST collection pages consumed for each provider inventory.
 * Type: number. Units: pages. Scope: one filtered run/job/artifact collection.
 * Consumers: completeRows.
 * Rationale: enough for the expected retained run history while rejecting truncated or unbounded inventories.
 */
const CAPACITY_MAX_PAGES=10;
/** Limit automatic discovery to evidence within the producer's artifact retention.
 * Type: number. Units: milliseconds. Scope: cross-run capacity evidence.
 * Consumers: findCapacityRuns, originCapacityRequest.
 * Rationale: two weeks bounds discovery and hosted environment drift within the configured toolchain class.
 */
const CAPACITY_EVIDENCE_MAX_AGE_MS=14*24*60*60*1000;
/** Bound candidate Git fetches/closure comparisons for unindexed historic evidence.
 * Type: number. Units: workflow candidates. Scope: one owner's evidence lookup.
 * Consumers: selectCapacityRun.
 * Rationale: current exact and matching automatic records receive priority over older manual evidence.
 */
const CAPACITY_DISCOVERY_COMPARISONS=12;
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
/** Batch text objects while inspecting source and test dependencies.
 * Type: number. Units: Git objects per process. Scope: immutable source graph prefetch.
 * Consumers: prefetchCapacityBlobs.
 * Rationale: avoid one subprocess per PHP or test source while bounding each capture.
 */
const CAPACITY_GIT_BATCH_SIZE=64;
/** Bound the read of a preinstalled PHP version when an older caller supplies no probe.
 * Type: number. Units: milliseconds. Scope: one applicable target runner.
 * Consumers: capacityTargetRuntime.
 * Rationale: recover observable environment identity without installing tools from a legacy workflow.
 */
const CAPACITY_RUNTIME_PROBE_MS=5000;
/** Version the proof retained with the integration receipt.
 * Type: number. Units: schema version. Scope: capacity impact evidence.
 * Consumers: impact analysis, receipt validation and retained workflow artifacts.
 * Rationale: version 2 binds canonical per-owner inputs and reasons to the seal.
 */
const CAPACITY_IMPACT_SCHEMA=2;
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
/** Runtime family required by the producer and its three capacity database lanes.
 * Type: RegExp. Units: PHP runtime series and patch. Scope: original audit report.
 * Consumers: capacityReportRuntime.
 * Rationale: reuse remains within the supported PHP 8.5 series of the unchanged workflow.
 */
const CAPACITY_PHP_RUNTIME=/^(8\.5\.\d+) \(\/[^\r\n]+\)$/;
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

/** Validate the actual runner and PHP identities used to compare capacity environments.
 * @param {unknown} value Reported runtime observation.
 * @returns {boolean} True for one supported GitHub Ubuntu x64/PHP 8.5 environment.
 */
function validCapacityRuntime(value) {
    return Boolean(value) && Object.keys(value).sort().join('|')==='arch|image_os|image_version|php'
        && value.image_os==='ubuntu24' && value.arch==='X64'
        && /^\d{8}\.\d+\.\d+$/.test(value.image_version ?? '')
        && /^8\.5\.\d+$/.test(value.php ?? '');
}

/** Capture the actual observed environment of the trusted target qualification gate.
 * @param {Record<string,string|undefined>} env Workflow-provided environment.
 * @returns {CapacityRuntime|null} Complete target environment, or no comparable observation.
 */
function capacityTargetRuntime(env) {
    const observed={php:env.CAPACITY_RUNTIME_PHP,image_os:env.ImageOS,image_version:env.ImageVersion,arch:env.RUNNER_ARCH};
    if (!observed.php && observed.image_os==='ubuntu24' && observed.arch==='X64') {
        const probe=spawnSync('php8.5',['-r','echo PHP_VERSION;'],{
            encoding:'utf8',timeout:CAPACITY_RUNTIME_PROBE_MS,maxBuffer:CAPACITY_BLOB_MAX_BYTES,
        });
        if (probe.status===0) observed.php=probe.stdout.trim();
    }
    return validCapacityRuntime(observed) ? observed : null;
}

/** Require all three original lanes for this owner to match the trusted target runner and PHP version.
 * @param {CapacityRunEvidence} evidence Fully authenticated original capacity receipt.
 * @param {string} owner Owner proposed for reuse.
 * @param {CapacityRuntime|null} target Trusted target environment observation.
 * @returns {void} Throws if a lane was qualified under a different or unavailable environment.
 */
function requireEquivalentRuntime(evidence,owner,target) {
    const lanes=evidence.artifacts.filter(artifact=>artifact.owner===owner);
    if (!validCapacityRuntime(target) || lanes.length!==logCapacityPolicy().engines.length
        || lanes.some(lane=>!lane.runtime || lane.runtime.php!==target.php
            || lane.runtime.image_os!==target.image_os || lane.runtime.image_version!==target.image_version
            || lane.runtime.arch!==target.arch || !DIGEST_PATTERN.test(lane.engine_digest ?? ''))) {
        throw new Error('BLOCKED original capacity lanes do not prove the target PHP, runner image and pinned database environment.');
    }
}

/** Require environment attestations once the frozen authority contains this input contract.
 * @param {CapacityRunEvidence} evidence Fully authenticated original capacity run receipt.
 * @param {ReturnType<typeof readCapacityImpact>} selection Exact target and authority input model.
 * @returns {void} Throws if a new protected run attempts to supply a legacy environment-less result.
 */
function requireCurrentEnvironmentEvidence(evidence,selection) {
    const installed=Object.values(selection.before.inputs).some(owner=>owner.inputs.some(input=>
        input.path==='.github/scripts/log-capacity-inputs.mjs' && Boolean(input.oid)));
    if (installed && evidence.artifacts.some(artifact=>!validCapacityRuntime(artifact.runtime)
        || !DIGEST_PATTERN.test(artifact.engine_digest ?? ''))) {
        throw new Error('BLOCKED the frozen capacity authority requires environment attestations on every original lane.');
    }
}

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
 * @param {boolean} [siblings=false] Compare already authenticated siblings, allowing identical trees.
 * @returns {Array<{status:string,path?:string,oldPath?:string,newPath?:string}>} Git name-status paths.
 */
export function readChangedPaths(base,candidate,execute=command,siblings=false) {
    if (!SHA_PATTERN.test(base ?? '') || !SHA_PATTERN.test(candidate ?? '')) {
        throw new Error('BLOCKED exact source and base commit SHAs are required.');
    }
    execute('git',['cat-file','-e',`${base}^{commit}`]);
    execute('git',['cat-file','-e',`${candidate}^{commit}`]);
    if (!siblings) execute('git',['merge-base','--is-ancestor',base,candidate]);
    const raw=execute('git',['diff','--name-status','-z','--find-renames','--find-copies',base,candidate]);
    if (Buffer.byteLength(raw,'utf8')>CAPACITY_DIFF_MAX_BYTES) {
        throw new Error('BLOCKED immutable source delta exceeds its bounded evidence size.');
    }
    return raw==='' && siblings ? [] : parseNameStatus(raw);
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

/** Prefetch only text graph inputs using Git's byte-counted blob protocol.
 * @param {Map<string,{mode:string,type:string,sha:string}>} files Indexed immutable tree.
 * @param {Map<string,string>} blobs Cache of authenticated text by Git object ID.
 * @returns {void} Populates verified inputs. Nontext or oversized blobs remain subject to guarded individual reads.
 */
function prefetchCapacityBlobs(files,blobs) {
    const ids=[...new Set([...files].filter(([path,entry])=>
        (/^(?:app|public|tests|scripts|\.github\/scripts)\/.*\.(?:php|html|[cm]?js|css)$/.test(path)
            || /^app\/lang\/[^/]+\.json$/.test(path)
            || /^\.github\/workflows\/[^/]+\.ya?ml$/.test(path))
        && ['100644','100755'].includes(entry.mode) && !blobs.has(entry.sha)).map(([,entry])=>entry.sha))];
    for (let offset=0;offset<ids.length;offset+=CAPACITY_GIT_BATCH_SIZE) {
        const batch=ids.slice(offset,offset+CAPACITY_GIT_BATCH_SIZE);
        const result=spawnSync('git',['cat-file','--batch'],{
            input:batch.join('\n')+'\n',timeout:CAPACITY_GIT_TIMEOUT_MS,maxBuffer:CAPACITY_DIFF_MAX_BYTES,
        });
        if (result.error || result.status!==0) continue;
        const bytes=result.stdout;
        let index=0;
        for (const id of batch) {
            const newline=bytes.indexOf(10,index);
            const header=newline<0 ? [] : bytes.subarray(index,newline).toString('ascii').split(' ');
            const size=Number(header[2]);
            const end=newline+1+size;
            if (header[0]!==id || header[1]!=='blob' || !Number.isSafeInteger(size)
                || size<0 || bytes[end]!==10) break;
            const raw=bytes.subarray(newline+1,end);
            index=end+1;
            if (size>CAPACITY_BLOB_MAX_BYTES
                || createHash('sha1').update('blob '+size+'\0').update(raw).digest('hex')!==id) continue;
            try { blobs.set(id,new TextDecoder('utf-8',{fatal:true,ignoreBOM:true}).decode(raw)); }
            catch { /* The individual blob reader rejects nontext graph input if reached. */ }
        }
    }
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
    const trees=new Map();
    const tree=side=>{
        if (trees.has(side)) return trees.get(side);
        const sha=side==='before'?base:candidate;
        const raw=execute('git',['ls-tree','-r','-z','--full-tree',sha]);
        const files=new Map();
        for (const row of raw.split('\0').filter(Boolean)) {
            const match=/^([0-7]{6}) (blob|commit) ([a-f0-9]{40})\t([^\0]+)$/.exec(row);
            if (!match || files.has(match[4])) throw new Error('BLOCKED ambiguous immutable Git tree.');
            files.set(match[4],{mode:match[1],type:match[2],sha:match[3]});
        }
        trees.set(side,files);
        if (execute===capacityGit) prefetchCapacityBlobs(files,blobs);
        return files;
    };
    const entry=(side,path)=>{
        const key=side+'\0'+path;
        if (!entries.has(key)) {
            const files=tree(side);
            const selected=files.size ? files.get(path) ?? null
                : capacityTreeEntry(side==='before'?base:candidate,path,execute);
            entries.set(key,selected);
        }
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
    const object=(side,path)=>{
        const item=entry(side,path);
        return {path,oid:item?.sha ?? null,mode:item?.mode ?? null};
    };
    const objectEvidence=()=>[...entries.keys()].sort().map(key=>{
        const [side,path]=key.split('\0');
        return {side,...object(side,path)};
    });
    const listPaths=side=>[...tree(side).keys()];
    return {readBlob,listPaths,object,regularModification,objectEvidence};
}

/** Resolve the immutable graph and qualify the effective input identity for one tree.
 * @param {'before'|'after'} side Selected immutable tree.
 * @param {CapacityInputReader} reader Verified Git content reader.
 * @param {boolean} includeOrdinary Whether this comparison needs ordinary test ownership evidence.
 * @param {boolean} inspectRootDeployment Whether this comparison contains a modified root PHP file.
 * @returns {{plan:string|null,test:ReturnType<typeof analyzeRegisteredTestGraph>,runtime:ReturnType<typeof runtimeOwnerInventory>,inputs:ReturnType<typeof ownerCapacityInputs>,portableRoot:string|null,router:ReturnType<typeof capacityFixtureRouterPrefix>,copiedRootEntries:Set<string>|null}} Runtime, test and effective capacity input inventories.
 */
function capacityTreeModel(side,reader,includeOrdinary,inspectRootDeployment) {
    const {readBlob,listPaths,object}=reader;
    const read=path=>readBlob(side,path);
    const plan=read('app/runtime/modules.php');
    const paths=listPaths(side);
    const registered=analyzeRegisteredTestGraph({side,readBlob,listPaths,includeOrdinary});
    const capacityOwners=logCapacityPolicy().owners.map(owner=>'capacity:'+owner);
    const roots=new Set(capacityOwners.flatMap(owner=>registered.rootsByOwner[owner] ?? []));
    const testPaths=new Set(capacityOwners.flatMap(owner=>registered.pathsByOwner[owner] ?? []));
    const router=capacityFixtureRouterPrefix(read,roots,phpCapacityTokens,testPaths);
    const fixturePaths=router?.children ?? capacityFixtureSupportPaths(read,phpCapacityTokens);
    const fixtureDependencies=Object.fromEntries(capacityOwners.map(owner=>[owner,
        [...new Set([...(registered.pathsByOwner[owner] ?? []),...fixturePaths])].sort(),
    ]));
    const test={...registered,pathsByOwner:{...registered.pathsByOwner,...fixtureDependencies}};
    const runtime=runtimeOwnerInventory(plan,readBlob,side,listPaths,test.pathsByOwner,test.rootsByOwner,
        (tree,path)=>router?.path===path ? router : null,
        {mode:path=>object(side,path).mode,isolatedStartup:router!==null});
    if (fixturePaths.length && !router) for (const owner of logCapacityPolicy().owners) {
        runtime[owner].unresolvedReasons.push('Disposable fixture routing or startup effects could not be bounded.');
    }
    const inputs=ownerCapacityInputs({runtime,test,paths,
        object:path=>object(side,path),read});
    const copiedRootEntries=inspectRootDeployment && router
        ? capacityFixtureCopiedRootEntries(read,phpCapacityTokens) : null;
    return {plan,test,runtime,inputs,portableRoot:independentPortableRoot(read),router,copiedRootEntries};
}

/** Collect checkout-side PHP sources, leaving verified fixture-root includes in their disposable tree.
 * @param {ReturnType<typeof capacityTreeModel>} tree Closed dependency graphs for one immutable tree.
 * @param {'archive'|'export'} owner Capacity workload to inspect.
 * @param {function(string):(?string)} read Immutable text reader for this tree.
 * @returns {Map<string,string>} Sources that could refer to the checkout outside the copied application.
 */
function rootDeploymentCheckoutSources(tree,owner,read) {
    const sources=new Map([
        ['scripts/gallery_workflow_ci.php',read('scripts/gallery_workflow_ci.php') ?? ''],
        ['scripts/gallery_workflow_run.php',tree.router.launcher],
    ]);
    const runtime=tree.runtime[owner];
    for (const {path} of tree.inputs[owner].inputs) {
        if (path.startsWith('scripts/') && path.endsWith('.php') && !sources.has(path)) {
            sources.set(path,read(path) ?? '');
        }
    }
    // The test graph also contains PHP reached from the fixture's bootstrap.
    // Start from the checkout test files and assign source origin at loads.
    const queue=(tree.test.pathsByOwner['capacity:'+owner] ?? []).filter(path=>path.startsWith('tests/'));
    const edges=runtime.modulePlan.sourceEdges;
    const visited=new Set();
    while (queue.length) {
        const path=queue.shift();
        if (visited.has(path)) continue;
        visited.add(path);
        const source=tree.router.path===path ? tree.router.source : runtime.projections.get(path)?.source ?? read(path);
        if (path.endsWith('.php')) sources.set(path,source ?? '');
        for (const edge of edges) {
            if (edge.from!==path) continue;
            if (edge.kind==='module-load' && path.startsWith('app/')) {
                queue.push(...runtime.modulePlan.modules.flatMap(module=>module.files));
                continue;
            }
            // A reference calls an already loaded declaration. Only a source
            // load can move its filesystem origin from fixture to checkout.
            if (!['php-include','php-dynamic-proven'].includes(edge.kind)
                || edge.to==='app/bootstrap_full.php' && path.startsWith('tests/')
                && typeof source==='string' && fixtureOnlyBootstrap(source)) continue;
            queue.push(edge.to);
        }
    }
    return sources;
}

/** Explain whether a changed standalone deployment page is outside protected capacity execution.
 * @param {string} path Modified regular repository-root PHP path.
 * @param {ReturnType<typeof capacityTreeModel>} before Protected immutable source model.
 * @param {ReturnType<typeof capacityTreeModel>} after Candidate immutable source model.
 * @param {CapacityInputReader} reader Verified Git blobs and original object identities.
 * @returns {{reason:string,evidence:string[]}|null} Closed independent or unresolved observation, or no applicable proof.
 */
function rootDeploymentChange(path,before,after,reader) {
    const {readBlob,regularModification}=reader;
    if (!regularModification(path) || !isStandaloneDeploymentPage(readBlob('before',path),path)
        || !isStandaloneDeploymentPage(readBlob('after',path),path)) return null;
    const owners=logCapacityPolicy().owners;
    const sides=[['before',before],['after',after]];
    for (const [side,tree] of sides) {
        if (!tree.router || !tree.copiedRootEntries || tree.copiedRootEntries.has(path)) return null;
        for (const owner of owners) {
            if (!tree.runtime[owner].modulePlan || tree.runtime[owner].omittedLoads?.has(path)
                || tree.inputs[owner].unresolved.length || !tree.inputs[owner].fingerprint
                || tree.inputs[owner].fingerprint!==before.inputs[owner].fingerprint) return null;
            const sources=rootDeploymentCheckoutSources(tree,owner,name=>readBlob(side,name));
            if (sources.has(path)) {
                return {reason:'unresolved-deployment-php-observation',evidence:[side+' '+owner+': checkout load reaches '+path]};
            }
            const fixtureSources=new Map([...tree.runtime[owner].projections]
                .filter(([name])=>!sources.has(name)).map(([name,value])=>[name,value.source]));
            let auditImports;
            try {
                auditImports=capacityAuditProjection(name=>readBlob(side,name),owner);
            } catch (error) {
                return {reason:'unresolved-deployment-php-observation',evidence:[side+' '+owner+': '+String(error.message ?? error)]};
            }
            const observation=checkoutRootPhpObservation(path,sources,phpCapacityTokens,fixtureSources,auditImports);
            if (observation) return {reason:'unresolved-deployment-php-observation',evidence:[side+' '+owner+': '+observation]};
        }
    }
    return {reason:'isolated-deployment-php-entry',evidence:[
        'both immutable regular PHP blobs contain a standalone request and rendered document',
        'the disposable application copy excludes the root entry and the authenticated HTTP startup stops at the loopback health response',
        'the closed checkout-side PHP scopes do not load or observe the entry',
        'archive and export have complete equal effective input fingerprints across both trees',
    ]};
}

/** Derive capacity impact from complete immutable inputs and reviewed ownership.
 * @param {string} base Frozen develop commit.
 * @param {string} candidate Exact prepared feature commit.
 * @param {function(string,string[]):string} [execute=capacityGit] Bounded Git command adapter preserving exact source bytes.
 * @param {boolean} [siblings=false] Compare two already authenticated sibling trees.
 * @returns {{changedPaths:string[],runtimeImpact:Map<string,string[]>,proofs:Map<string,{reason:string,evidence:string[]}>,owners:string[],impact:CapacityImpact,before:ReturnType<typeof capacityTreeModel>,after:ReturnType<typeof capacityTreeModel>}} Required owners, immutable models and complete impact report.
 */
export function readCapacityImpact(base,candidate,execute=capacityGit,siblings=false) {
    const changes=readChangedPaths(base,candidate,execute,siblings);
    const reader=capacityInputs(base,candidate,execute);
    const {readBlob,listPaths,regularModification,objectEvidence}=reader;
    const includeOrdinary=changes.some(change=>[change.path,change.oldPath,change.newPath]
        .some(path=>path?.startsWith('tests/')));
    const rootDeploymentPaths=new Set(changes.filter(({status,path})=>status==='M'
        && /^[A-Za-z0-9_-]+\.php$/.test(path ?? '')).map(({path})=>path));
    const before=capacityTreeModel('before',reader,includeOrdinary,rootDeploymentPaths.size>0);
    const after=capacityTreeModel('after',reader,includeOrdinary,rootDeploymentPaths.size>0);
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
    const runtimeImpact=phpPaths.length===0 ? new Map() : deriveRuntimeCapacityImpact(
        before.plan,after.plan,phpPaths,modifiedPaths,readBlob,proofs,{listPaths,before:before.runtime,after:after.runtime},
    );
    const testPaths=changedPaths.filter(path=>path.startsWith('tests/'));
    if (testPaths.length>0) {
        const testProofs=new Map();
        const graphs={beforeGraph:before.test,afterGraph:after.test};
        for (const [path,owners] of deriveTestCapacityImpact(testPaths,changes,readBlob,testProofs,graphs)) {
            if (statuses.get(path)?.includes('M') && !regularModification(path) && owners.length===0) continue;
            runtimeImpact.set(path,owners);
        }
        for (const [path,proof] of testProofs) proofs.set(path,proof);
    }
    const portableRoot=before.portableRoot===after.portableRoot ? before.portableRoot : null;
    const complete=[before,after].every(tree=>Object.values(tree.inputs).every(owner=>!owner.unresolved.length));
    const policyComplete=[before,after].every(tree=>Object.values(tree.inputs)
        .every(owner=>owner.policy_unresolved.length===0));
    for (const path of changedPaths) {
        const equivalent=[];
        const inventoryOwners=logCapacityPolicy().owners.filter(owner=>{
            const prior=before.inputs[owner].inputs.find(input=>input.path===path);
            const proposed=after.inputs[owner].inputs.find(input=>input.path===path);
            if (prior?.effective_digest && prior.effective_digest===proposed?.effective_digest
                && (prior.mode===proposed.mode || path==='.gitignore')) {
                equivalent.push({owner,proof:proposed.proof});
                return false;
            }
            const dormant=after.runtime[owner].omittedLoads?.get(path) ?? before.runtime[owner].omittedLoads?.get(path);
            if (!prior && !proposed && dormant && !before.inputs[owner].unresolved.length
                && !after.inputs[owner].unresolved.length) {
                equivalent.push({owner,proof:{details:[
                    'standalone literal require_once from '+dormant.join(', '),
                    'no reachable declarations, file observation, or top-level load effects for this owner',
                ]}});
                return false;
            }
            return Boolean(prior || proposed);
        });
        if (equivalent.length) {
            const owners=[...new Set([...inventoryOwners,...(runtimeImpact.get(path) ?? [])
                .filter(owner=>!equivalent.some(row=>row.owner===owner))])];
            runtimeImpact.set(path,owners);
            const evidence=equivalent.flatMap(({owner,proof:inputProof})=>[
                owner+' effective input digest is equal across both trees',
                ...(inputProof?.details ?? []),
            ]);
            proofs.set(path,{reason:'equivalent-owner-input-projection',evidence:[...new Set(evidence)]});
            continue;
        }
        const proof=proofs.get(path);
        if (!inventoryOwners.length && complete && rootDeploymentPaths.has(path) && statuses.get(path).length===1) {
            const deployment=rootDeploymentChange(path,before,after,reader);
            if (deployment) {
                proofs.set(path,deployment);
                if (deployment.reason==='isolated-deployment-php-entry') runtimeImpact.set(path,[]);
                continue;
            }
        }
        if (!inventoryOwners.length && path.startsWith('.github/workflows/') && regularModification(path)) {
            try {
                if (independentWorkflowChange(path,readBlob('before',path),readBlob('after',path))) {
                    runtimeImpact.set(path,[]);
                    proofs.set(path,{reason:'independent-workflow-authority',evidence:[
                        'effective capacity inventories do not invoke this workflow',
                        'unchanged standalone triggers and job authority with isolated changed work',
                    ]});
                    continue;
                }
            } catch (error) {
                proofs.set(path,{reason:'unresolved-workflow-structure',evidence:[String(error.message ?? error)]});
            }
        }
        const independentScript=/^\.github\/scripts\/[A-Za-z0-9_-]+\.mjs$/.test(path)
            || complete && /^scripts\/[A-Za-z0-9_-]+\.php$/.test(path);
        if (!inventoryOwners.length && policyComplete && independentScript && regularModification(path)
            && ['before','after'].every(side=>[
                '.github/workflows/gallery-workflows.yml','.github/workflows/develop-integration.yml',
            ].every(workflow=>{
                const source=readBlob(side,workflow);
                return source!==null && !source.includes(path);
            }))) {
            runtimeImpact.set(path,[]);
            proofs.set(path,{reason:'outside-capacity-module-graph',evidence:[
                'literal capacity workflow launchers and their complete module imports do not reach this file',
                'both versions are regular Git blobs and neither defines a standalone workflow entrypoint',
            ]});
            continue;
        }
        if (complete && portableRoot && path.startsWith(portableRoot+'/') && !inventoryOwners.length) {
            runtimeImpact.set(path,[]);
            proofs.set(path,{reason:'independent-portable-owner',evidence:[
                'central portable test entrypoint has an independent source root',
                'outside the disposable application copy and effective log capacity inputs in both trees',
            ]});
            continue;
        }
        if (!inventoryOwners.length || ['cms-version-only','read-only-log-navigation'].includes(proof?.reason)) continue;
        const owners=logCapacityPolicy().owners.filter(owner=>
            inventoryOwners.includes(owner) || runtimeImpact.get(path)?.includes(owner));
        runtimeImpact.set(path,owners);
        if (!proof) proofs.set(path,{reason:'effective-capacity-input',
            evidence:['immutable input inventory contains the path for '+owners.join(', ')]});
    }
    // The generated plan affects the workload through the resolved per-owner projection.
    const planChange=generated.find(row=>row.path==='app/runtime/modules.php');
    if (planChange) {
        const affected=logCapacityPolicy().owners.filter(owner=>{
            const prior=before.inputs[owner].inputs.find(input=>input.path===planChange.path);
            const proposed=after.inputs[owner].inputs.find(input=>input.path===planChange.path);
            return (prior?.effective_digest ?? prior?.oid)!==(proposed?.effective_digest ?? proposed?.oid)
                || !before.runtime[owner].modulePlan || !after.runtime[owner].modulePlan
                || capacityDigest(before.runtime[owner].modulePlan)!==capacityDigest(after.runtime[owner].modulePlan);
        });
        if (affected.length) {
            generated.splice(generated.indexOf(planChange),1);
            changedPaths.push(planChange.path);
            runtimeImpact.set(planChange.path,affected);
            proofs.set(planChange.path,{reason:'generated-runtime-plan-impact',
                evidence:['effective module order, files, routes or dependency edges changed']});
        } else {
            planChange.reason='equivalent-owner-runtime-plan';
            planChange.evidence=['generated plan changes leave both owner module orders and effective source edges unchanged'];
        }
    }
    changedPaths.sort();
    const selection=changedPaths.length===0 ? {owners:[],unknownPaths:[],decisions:[]}
        : deriveRequiredCapacityOwners(changedPaths,runtimeImpact,proofs);
    const byPath=new Map([...selection.decisions,...generated].map(row=>[row.path,row]));
    const changed_paths=[...statuses.keys()].sort();
    const changeEvidence=changed_paths.map(path=>{
        const row=byPath.get(path);
        const owner_evidence=Object.fromEntries(logCapacityPolicy().owners.map(owner=>{
            const prior=before.inputs[owner].inputs.find(input=>input.path===path);
            const proposed=after.inputs[owner].inputs.find(input=>input.path===path);
            const resolution=row.owners.includes(owner)
                ? row.classification==='unknown' ? 'unresolved' : 'required' : 'independent';
            return [owner,{resolution,before:prior?.effective_digest ?? prior?.oid ?? null,
                after:proposed?.effective_digest ?? proposed?.oid ?? null,
                chain:proposed?.proof?.chain ?? prior?.proof?.chain ?? [],
                semantic_proof:proposed?.proof?.state ?? prior?.proof?.state ?? 'path',
                details:proposed?.proof?.details ?? prior?.proof?.details ?? row.evidence}];
        }));
        return {...row,statuses:statuses.get(path),owner_evidence};
    });
    const unresolved_paths=[...new Set([...selection.unknownPaths,
        ...selection.decisions.filter(row=>row.reason.includes('unresolved')).map(row=>row.path)])].sort();
    const impact={schema_version:CAPACITY_IMPACT_SCHEMA,base_sha:base,candidate_sha:candidate,
        changed_paths,changes:changeEvidence,
        dependency_objects:objectEvidence(),unresolved_paths,required_owners:selection.owners,
        inputs:{before:before.inputs,after:after.inputs},
        decisions:Object.fromEntries(logCapacityPolicy().owners.map(owner=>[
            owner,selection.owners.includes(owner)?'required':'not_applicable',
        ]))};
    return {changedPaths,runtimeImpact,proofs,owners:selection.owners,impact,before,after};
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
    if (!Array.isArray(owners) || owners.length===0 || new Set(owners).size!==owners.length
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
    const match=/^Log capacity (archive|export|all) ([a-f0-9]{40})(?: \| automatic [1-9]\d*\.[1-9]\d*\.[a-f0-9]{64})?$/.exec(title);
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

/** Authenticate the observed PHP runtime in the sealed central capacity report.
 * @param {Record<string,unknown>} report Original capacity audit report.
 * @returns {string} Observed PHP patch version on the qualified platform.
 */
function capacityReportRuntime(report) {
    const components=Array.isArray(report.environment) ? report.environment : [];
    const php=components.filter(component=>component?.component==='PHP');
    const version=CAPACITY_PHP_RUNTIME.exec(php[0]?.value ?? '');
    if (php.length!==1 || php[0].status!=='PASS' || !version
        || !['PHP GD','pdo_mysql'].every(name=>components.filter(component=>
            component?.component===name && component.status==='PASS' && component.value==='loaded').length===1)) {
        throw new Error('BLOCKED original capacity report does not prove its PHP runtime and required extensions.');
    }
    return version[1];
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
    const keys=proof.schema_version===2 ? [...ATTESTATION_KEYS,'environment'] : ATTESTATION_KEYS;
    if (Object.keys(proof).sort().join('|')!==keys.slice().sort().join('|')
        || ![1,2].includes(proof.schema_version) || proof.owner!==expected.owner || proof.engine!==expected.engine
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
    const php=capacityReportRuntime(report);
    if (proof.schema_version===2) {
        const {engine_digest,...runtime}=proof.environment ?? {};
        if (!DIGEST_PATTERN.test(engine_digest ?? '') || !validCapacityRuntime({php,...runtime})) {
            throw new Error('BLOCKED capacity attestation has an incomplete or unsupported environment.');
        }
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
 * @param {boolean} [observeFailure=false] Accept an otherwise authenticated failed outcome for diagnosis only.
 * @returns {Record<string,unknown>} Exact accepted workflow run.
 */
export function validateCapacityRun(run,expected,observeFailure=false) {
    const attempt=run?.run_attempt;
    const allowedActors=new Set([expected.repository.split('/')[0].toLowerCase(),'github-actions[bot]']);
    const actorLogins=[run?.actor?.login,run?.triggering_actor?.login].filter(value=>value!==undefined);
    if (!Number.isSafeInteger(run?.id) || run.id<1 || !Number.isSafeInteger(attempt) || attempt<1
        || run.path!==CAPACITY_WORKFLOW_PATH || run.event!=='workflow_dispatch'
        || run.repository?.full_name!==expected.repository
        || run.head_repository?.full_name!==expected.repository
        || actorLogins.length===0
        || actorLogins.some(login=>typeof login!=='string' || !allowedActors.has(login.toLowerCase()))
        || (typeof run.display_title==='string' && run.display_title.includes(' | automatic ')
            && run.actor?.login!=='github-actions[bot]')
        || run.head_branch!==expected.sourceBranch || run.head_sha!==expected.candidate
        || !['queued','requested','waiting','pending','in_progress','completed'].includes(run.status)
        || (!observeFailure && run.status==='completed' && run.conclusion!=='success')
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
        await adapters.checkWaiting?.();
        const current=await retryKnownRunRead(
            ()=>call(`repos/${repository}/actions/runs/${runId}`),pause,now,deadline,
        );
        if (current?.run_attempt!==attempt) {
            throw new Error('BLOCKED capacity workflow attempt was rerun or superseded.');
        }
        validateCapacityRun(current,expected,true);
        if (current.status==='completed') {
            if (current.conclusion!=='success') {
                throw new Error('FAILED capacity workflow '+runId+' concluded '+String(current.conclusion)+'.');
            }
            const run=await retryKnownRunRead(
                ()=>call(`repos/${repository}/actions/runs/${runId}/attempts/${attempt}`),pause,now,deadline,
            );
            validateCapacityRun(run,expected);
            if (run.id!==runId || run.run_attempt!==attempt || run.status!=='completed' || run.conclusion!=='success') {
                throw new Error('BLOCKED exact capacity workflow attempt is not successful.');
            }
            const jobs=completeRows(call,
                `repos/${repository}/actions/runs/${runId}/attempts/${attempt}/jobs`,'jobs');
            return {run,jobs};
        }
        if (!['queued','requested','waiting','pending','in_progress'].includes(current.status)) {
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
            const php_version=capacityReportRuntime(parseJsonObject(transport.entries.get('latest.json')));
            const {engine_digest=null,...runtime}=parseJsonObject(transport.entries.get('log-capacity-attestation.json')).environment ?? {};
            records.push({owner,engine,name,artifact_id:artifact.id,artifact_digest:artifact.digest,php_version,
                runtime:engine_digest ? {php:php_version,...runtime} : null,engine_digest});
        }
    }
    return {reports:normalized,artifacts:records};
}

/** Validate a complete workflow run and all owner evidence against P/A.
 * @param {string} repository Exact owner/repository.
 * @param {Record<string,unknown>} run Known exact workflow-run identity.
 * @param {string[]} owners Required capacity owners.
 * @param {{sourceBranch:string,candidate:string,base:string,jobs:ProviderCapacityJob[]}} source Immutable original source and complete attempt jobs.
 * @param {CapacityAdapters} adapters Optional read-only server and artifact transports.
 * @returns {CapacityRunEvidence} Compact, verified run/artifact receipt.
 */
export function verifyCapacityRunEvidence(repository,run,owners,source,adapters={}) {
    validateCapacityRun(run,{...source,requiredOwners:owners});
    if (run.status!=='completed' || run.conclusion!=='success') {
        throw new Error('BLOCKED capacity workflow is not complete and successful.');
    }
    const input=capacityRunInput(run.display_title,source.candidate,owners);
    const selected=input==='all' ? [...logCapacityPolicy().owners] : [input];
    const jobs=validateCapacityJobs(source.jobs,selected,run);
    const artifactEvidence=readCapacityArtifacts(repository,run,jobs,selected,source,adapters);
    const policy=verifySelectedCapacityReports({
        reports:artifactEvidence.reports,
        sourceSha:source.candidate,
        baseSha:source.base,
        workflowRun:run.id,
        workflowSha:run.head_sha,
    },selected);
    if (!policy.ok || policy.status!=='verified') {
        throw new Error('BLOCKED independent capacity policy rejected the authenticated owner evidence.');
    }
    return {
        candidate_sha:source.candidate,
        base_sha:source.base,
        decision:'verified',
        owners:selected,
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
 * @param {string} [request=''] Exact automatic owner marker, blank for legacy runs.
 * @returns {Promise<Record<string,unknown>>} Newly discovered exact run.
 */
export async function discoverDispatchedCapacityRun(
    repository,sourceBranch,candidate,owners,before,adapters={},request='',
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
                && capacityRunInput(run.display_title,candidate,owners)===capacityInputForOwners(owners)
                && (!request || run.actor?.login==='github-actions[bot]'
                    && run.display_title.endsWith(' | automatic '+request)));
            if (fresh.length>1) throw new Error('BLOCKED dispatched capacity run discovery is ambiguous.');
            if (fresh.length===1) return validateCapacityRun(fresh[0],expected);
        } catch (error) {
            if (!isTransientReadError(error)) throw error;
        }
        await pause(CAPACITY_DISCOVERY_INTERVAL_MS);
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

/** Require exact frozen parentage before admitting cross-candidate evidence.
 * @param {string} base Authorized develop parent.
 * @param {string} candidate Exact prepared candidate SHA.
 * @param {function(string,string[]):string} execute Trusted Git transport.
 * @returns {void} Throws if the candidate is unavailable or has different ancestry.
 */
function checkCapacityParent(base,candidate,execute) {
    if (![base,candidate].every(sha=>SHA_PATTERN.test(sha ?? ''))) {
        throw new Error('BLOCKED capacity reuse requires full immutable Git identities.');
    }
    try { execute('git',['cat-file','-e',candidate+'^{commit}']); }
    catch { execute('git',['fetch','--no-tags','--no-recurse-submodules','origin',candidate]); }
    const parent=execute('git',['rev-list','--parents','-n','1',candidate]).trim();
    if (parent!==candidate+' '+base) {
        throw new Error('BLOCKED capacity reuse requires both candidates to be directly based on frozen develop.');
    }
}

/** Prove owner equivalence under the trusted evaluator using both immutable sibling trees.
 * @param {string} base Authorized develop parent.
 * @param {string} retained Original capacity workflow SHA.
 * @param {string} candidate Prepared target SHA.
 * @param {function(string,string[]):string} [execute=capacityGit] Trusted Git transport.
 * @returns {Record<string,OwnerInputProof>} Independent proofs and any rejection reasons.
 */
export function readEquivalentCapacityInputs(base,retained,candidate,execute=capacityGit) {
    checkCapacityParent(base,retained,execute);
    checkCapacityParent(base,candidate,execute);
    const delta=readCapacityImpact(retained,candidate,execute,true);
    return Object.fromEntries(logCapacityPolicy().owners.map(owner=>{
        const original=delta.before.inputs[owner],target=delta.after.inputs[owner];
        const reasons=[...original.unresolved,...target.unresolved];
        if (delta.owners.includes(owner)) {
            reasons.push(...delta.impact.changes.filter(change=>change.owners.includes(owner))
                .map(change=>change.path+' ('+change.reason+')'));
        }
        if (original.fingerprint!==target.fingerprint) reasons.push('Effective workload input fingerprint differs.');
        return [owner,{equivalent:reasons.length===0 && Boolean(target.fingerprint),
            retained:original.fingerprint,target:target.fingerprint,reasons:[...new Set(reasons)].sort()}];
    }));
}

/** Bind the deterministic input analysis and verified dispositions to the integration seal.
 * @param {ReturnType<typeof readCapacityImpact>} selection Immutable classification and reasons.
 * @param {OwnerCapacityReceipt[]} results Exactly one verified outcome per applicable owner.
 * @param {CapacityRuntime|null} runtime Trusted runner and PHP observation made before evidence selection.
 * @returns {CapacityReceipt} Compact deterministic receipt carrying the original evidence references.
 */
function capacityReceipt(selection,results,runtime) {
    const {base_sha,candidate_sha}=selection.impact;
    const decisions=Object.fromEntries(logCapacityPolicy().owners.map(owner=>[
        owner,results.find(result=>result.owner===owner)?.decision ?? 'not_applicable',
    ]));
    const dispatched=new Map(results.filter(result=>result.method==='dispatched')
        .map(result=>[result.origin.workflow_run,result.origin.owners.length]));
    const capacity_jobs_dispatched=[...dispatched.values()].reduce((total,count)=>
        total+count*logCapacityPolicy().engines.length,0);
    return {candidate_sha,base_sha,decision:results.length?'verified':'not_applicable',
        owners:selection.owners,results,runtime,impact:{schema_version:CAPACITY_IMPACT_SCHEMA,
            sha256:capacityDigest(selection.impact),decisions,capacity_jobs_dispatched}};
}

/** Derive a discovery key from trusted inputs, including the scope of any opaque input.
 * @param {string} owner Capacity owner whose workload is being qualified.
 * @param {ReturnType<typeof readCapacityImpact>} selection Frozen input graph.
 * @param {CapacityRuntime|null} runtime Effective target runner and PHP observation.
 * @returns {string} SHA-256 key without the algorithm prefix for the dispatch marker.
 */
function capacityRequestKey(owner,selection,runtime) {
    return capacityDigest({owner,base:selection.impact.base_sha,runtime,
        inputs:selection.after.inputs[owner].fingerprint ?? selection.impact.candidate_sha}).split(':')[1];
}

/** Parse an original workflow attempt and prove eligibility for a target owner.
 * @param {ProviderCapacityRun} run GitHub-owned workflow metadata.
 * @param {string} owner Applicable target owner.
 * @param {ExpectedCapacity} expected Target repository, source and frozen base.
 * @param {ReturnType<typeof readCapacityImpact>} selection Trusted target input model.
 * @param {CapacityAdapters} adapters Trusted transport and optional wall clock.
 * @param {Map<string,ReturnType<typeof readEquivalentCapacityInputs>>} cache Immutable sibling proofs by source SHA.
 * @returns {{candidate:string,sourceBranch:string,repository:string,base:string,requiredOwners:string[],equivalence:OwnerInputProof|null}} Authenticated original request and optional sibling proof.
 */
function originCapacityRequest(run,owner,expected,selection,adapters,cache) {
    const execute=adapters.execute ?? capacityGit;
    const original={...expected,candidate:run?.head_sha,sourceBranch:run?.head_branch,requiredOwners:[owner]};
    encodedBranch(original.sourceBranch);
    validateCapacityRun(run,original);
    const created=Date.parse(run.created_at);
    const now=adapters.wallTime?.() ?? Date.now();
    if (!Number.isFinite(created) || created>now || now-created>CAPACITY_EVIDENCE_MAX_AGE_MS) {
        throw new Error('BLOCKED original capacity run is outside the evidence retention window.');
    }
    if (run.head_sha===expected.candidate) {
        if (run.head_branch!==expected.sourceBranch) {
            throw new Error('BLOCKED exact source capacity run has a different feature branch.');
        }
        return {...original,equivalence:null};
    }
    if (!selection.after.inputs[owner].fingerprint) {
        throw new Error('BLOCKED target capacity inputs contain unresolved dependencies.');
    }
    if (selection.before.inputs[owner].policy_fingerprint!==selection.after.inputs[owner].policy_fingerprint) {
        throw new Error('BLOCKED a changed qualification policy or toolchain requires fresh evidence.');
    }
    if (!cache.has(run.head_sha)) {
        cache.set(run.head_sha,readEquivalentCapacityInputs(expected.base,run.head_sha,expected.candidate,execute));
    }
    const proof=cache.get(run.head_sha)[owner];
    if (!proof.equivalent || proof.target!==selection.after.inputs[owner].fingerprint) {
        throw new Error('BLOCKED effective capacity inputs differ or are unresolved. '+proof.reasons.slice(0,3).join(' '));
    }
    return {...original,equivalence:proof};
}

/** Observe existing runs within the retained provider window.
 * @param {string} repository Exact repository.
 * @param {CapacityAdapters} adapters Authenticated API and optional wall clock.
 * @returns {ProviderCapacityRun[]} Recent workflow dispatches potentially holding capacity evidence.
 */
function findCapacityRuns(repository,adapters) {
    const now=adapters.wallTime?.() ?? Date.now();
    const since=new Date(now-CAPACITY_EVIDENCE_MAX_AGE_MS).toISOString();
    return completeRows(adapters.api ?? api,'repos/'+repository
        +'/actions/workflows/gallery-workflows.yml/runs?event=workflow_dispatch&created='+encodeURIComponent('>='+since),
    'workflow_runs');
}

/** Match a run marker as an index, then independently authenticate Git and provider identities.
 * @param {ProviderCapacityRun[]} runs Complete recent provider dispatch inventory.
 * @param {string} owner Applicable target owner.
 * @param {ExpectedCapacity} expected Target repository, branch and base.
 * @param {ReturnType<typeof readCapacityImpact>} selection Immutable target input model.
 * @param {CapacityRuntime|null} runtime Trusted current environment.
 * @param {CapacityAdapters} adapters Trusted input transports.
 * @param {Map<string,ReturnType<typeof readEquivalentCapacityInputs>>} cache Already computed sibling comparisons.
 * @param {string[]} rejected Bounded concrete diagnostic reasons for this owner.
 * @returns {Promise<{run:ProviderCapacityRun,origin:ReturnType<typeof originCapacityRequest>,evidence?:CapacityRunEvidence,jobs?:ProviderCapacityJob[],authentication_ms?:number}|null>} Authenticated completed evidence or a matching running qualification.
 */
async function selectCapacityRun(runs,owner,expected,selection,runtime,adapters,cache,rejected) {
    if (!runtime) {
        rejected.push('The current PHP and hosted runner image could not be observed for reuse.');
        return null;
    }
    const key=capacityRequestKey(owner,selection,runtime);
    const candidates=runs.filter(run=>capacityRunInput(run.display_title,run.head_sha,[owner]));
    // A marker limits lookup cost but never proves the original workload identity.
    candidates.sort((left,right)=>
        Number(right.status==='completed')-Number(left.status==='completed')
        || Number(right.head_sha===expected.candidate)-Number(left.head_sha===expected.candidate)
        || Number(right.display_title.endsWith('.'+key))-Number(left.display_title.endsWith('.'+key))
        || right.id-left.id);
    let unindexed=0;
    for (const run of candidates) {
        const indexed=run.head_sha===expected.candidate || run.display_title.endsWith('.'+key);
        if (!indexed && ++unindexed>CAPACITY_DISCOVERY_COMPARISONS) continue;
        try {
            const origin=originCapacityRequest(run,owner,expected,selection,adapters,cache);
            if (run.status!=='completed') return {run,origin};
            const completed=await waitForSelectedCapacityRun(expected.repository,run,origin,adapters);
            const authenticationStarted=performance.now();
            const evidence=verifyCapacityRunEvidence(expected.repository,completed.run,[owner],
                {...origin,jobs:completed.jobs},adapters);
            requireEquivalentRuntime(evidence,owner,runtime);
            return {run,origin,evidence,jobs:completed.jobs,
                authentication_ms:Math.round(performance.now()-authenticationStarted)};
        } catch (error) {
            if (rejected.length<logCapacityPolicy().engines.length) {
                rejected.push(String(run.id)+' '+String(error?.message ?? error));
            }
        }
    }
    return null;
}

/** Start a missing owner while its frozen branch leases and FULL attempt remain live.
 * @param {string} owner Missing capacity owner.
 * @param {ExpectedCapacity} expected Exact target source request.
 * @param {ReturnType<typeof readCapacityImpact>} selection Trusted current input model.
 * @param {CapacityRuntime|null} runtime Trusted target PHP and runner image.
 * @param {Record<string,string|undefined>} env Workflow run and attempt identity.
 * @param {ProviderCapacityRun[]} beforeRuns Provider inventory seen before dispatch.
 * @param {CapacityAdapters} adapters Trusted API, delay and dispatch transports.
 * @param {OwnerCapacityTrace} observation Report fields recording dispatch submission and reconciliation.
 * @returns {Promise<{run:ProviderCapacityRun,request:string}>} Newly dispatched provider run and ownership marker.
 */
async function dispatchCapacityOwner(owner,expected,selection,runtime,env,beforeRuns,adapters,observation) {
    const {repository,sourceBranch,candidate,base}=expected;
    const call=adapters.api ?? api;
    if (call('repos/'+repository+'/git/ref/heads/'+encodedBranch(sourceBranch))?.object?.sha!==candidate
        || call('repos/'+repository+'/git/ref/heads/develop')?.object?.sha!==base) {
        throw new Error('BLOCKED source or frozen develop lease no longer matches.');
    }
    adapters.checkWaiting?.();
    const request=env.GITHUB_RUN_ID
        ? env.GITHUB_RUN_ID+'.'+env.GITHUB_RUN_ATTEMPT+'.'+capacityRequestKey(owner,selection,runtime) : '';
    const inputs={log_capacity:owner,checkout_ref:candidate,source_base:base};
    if (request) inputs.capacity_request=request;
    observation.dispatch_status='awaiting_provider_confirmation';
    try {
        (adapters.dispatch ?? ((path,payload)=>call(path,'POST',payload)))(
            'repos/'+repository+'/actions/workflows/gallery-workflows.yml/dispatches',{ref:sourceBranch,inputs});
    } catch (error) {
        // Do not repeat a POST whose response may have been lost.
        if (!isTransientReadError(error)) throw error;
    }
    const run=await discoverDispatchedCapacityRun(repository,sourceBranch,candidate,[owner],
        new Set(beforeRuns.map(row=>row.id)),adapters,request);
    observation.dispatch_status='confirmed';
    return {run,request};
}

/** Stop waiting when FULL fails and preserve safe independent capacity evidence.
 * @param {ReturnType<typeof createCapacityLifecycle>} lifecycle Current integration lifecycle.
 * @param {ProviderCapacityRun|null} run Selected capacity workflow metadata or null before dispatch.
 * @param {string} request Exact ownership marker for a newly dispatched run, or empty.
 * @param {OwnerCapacityTrace} trace Mutable report-only observations for this owner.
 * @returns {void} Throws on terminal required FULL failure.
 */
function requireLiveFull(lifecycle,run,request,trace) {
    const reason=lifecycle.stopReason();
    if (!reason) return;
    if (run) {
        try { trace.lifecycle=lifecycle.handleStop(run,{owned:Boolean(request),shared:!request,request}); }
        catch (error) { trace.lifecycle={action:'preserved',reason:String(error?.message ?? error)}; }
    }
    throw new Error('BLOCKED mandatory ordinary qualification failed. '+reason.reason);
}

/** Form a per-owner receipt preserving the exact original capacity execution.
 * @param {string} owner Applicable owner.
 * @param {'dispatched'|'joined'|'retained'} method How this integration obtained the result.
 * @param {ReturnType<typeof originCapacityRequest>} original Authenticated original input identities.
 * @param {CapacityRunEvidence} evidence Fully verified provider result for the entire original invocation.
 * @param {ReturnType<typeof readCapacityImpact>} selection Trusted candidate input model.
 * @returns {OwnerCapacityReceipt} Exact target and original evidence binding for the requested owner.
 */
function ownerCapacityReceipt(owner,method,original,evidence,selection) {
    return {owner,decision:method==='dispatched'?'applicable_fresh':'applicable_reused',method,
        input_fingerprint:selection.after.inputs[owner].fingerprint,origin:evidence,equivalence:original.equivalence};
}

/** Dispatch or reuse independent successful capacity evidence for an exact candidate.
 * @param {Record<string,string|undefined>} env Workflow identity and protected input parameters.
 * @param {CapacityAdapters} adapters Optional immutable Git, provider, time and artifact transports.
 * @returns {Promise<CapacityReceipt>} Compact receipt bound to this candidate and original provider evidence.
 */
export async function qualifyLogCapacity(env=process.env,adapters={}) {
    const started=performance.now();
    const {REPOSITORY:repository,SOURCE_BRANCH:sourceBranch,CANDIDATE_SHA:candidate,DEVELOP_SHA:base}=env;
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository ?? '') || !SHA_PATTERN.test(candidate ?? '')
        || !SHA_PATTERN.test(base ?? '')) {
        throw new Error('BLOCKED exact repository, candidate and develop base are required.');
    }
    let selection;
    try { selection=readCapacityImpact(base,candidate,adapters.execute ?? capacityGit); }
    catch (error) {
        adapters.reportImpact?.({analysis:null,receipt:null,observations:{state:'blocked',
            error:String(error?.message ?? error),analysis_ms:Math.round(performance.now()-started)}});
        throw error;
    }
    const planMs=Number(env.CAPACITY_PLAN_ANALYSIS_MS ?? 0);
    const analysis_ms=Math.round(performance.now()-started)
        +(Number.isSafeInteger(planMs) && planMs>=0 ? planMs : 0);
    const trace={analysis_ms,owners:Object.fromEntries(logCapacityPolicy().owners.map(owner=>{
        const applicable=selection.owners.includes(owner);
        return [owner,{applicability:selection.impact.decisions[owner],
            state:!applicable ? 'not_applicable'
                : selection.after.inputs[owner].unresolved.length ? 'unresolved' : 'applicable',
            evidence_equivalence:applicable ? 'pending' : 'not_requested',
            dispatch_reason:applicable ? null : 'No applicable workload input changed.',rejected:[]}];
    }))};
    const report=(receipt,error=null)=>{
        const jobs=new Map(Object.values(trace.owners).flatMap(owner=>owner.jobs ?? []).map(job=>[job.id,job]));
        const job_seconds=[...jobs.values()].reduce((total,job)=>
            total+Math.max(0,Date.parse(job.completed_at)-Date.parse(job.started_at))/1000,0);
        const fresh=Object.values(trace.owners).filter(owner=>owner.method==='dispatched');
        const freshJobs=new Map(fresh.flatMap(owner=>owner.jobs ?? []).map(job=>[job.id,job]));
        const fresh_seconds=[...freshJobs.values()].reduce((total,job)=>
            total+Math.max(0,Date.parse(job.completed_at)-Date.parse(job.started_at))/1000,0);
        adapters.reportImpact?.({analysis:selection.impact,receipt,observations:{...trace,
            gate_elapsed_ms:Math.round(performance.now()-started),source_capacity_jobs:jobs.size,
            source_capacity_job_seconds:job_seconds,
            new_capacity_runs:new Set(fresh.map(owner=>owner.run_id)).size,
            verified_new_capacity_jobs:freshJobs.size,verified_new_capacity_job_seconds:fresh_seconds,error}});
    };
    report(null);
    const explicit=env.CAPACITY_EVIDENCE_RUN;
    const runtime=selection.owners.length ? capacityTargetRuntime(env) : null;
    try {
        if (!selection.owners.length) {
            if (explicit) throw new Error('BLOCKED capacity evidence was selected for an unrelated candidate.');
            const receipt=capacityReceipt(selection,[],null);
            report(receipt);
            return receipt;
        }
        encodedBranch(sourceBranch);
        if (explicit && !/^[1-9]\d*$/.test(explicit)) throw new Error('BLOCKED invalid retained capacity run ID.');
        const expected={repository,sourceBranch,candidate,base,requiredOwners:selection.owners};
        const call=adapters.api ?? api;
        const lifecycle=createCapacityLifecycle(env,{api:call});
        requireLiveFull(lifecycle,null,'',{});
        const runs=explicit ? [call('repos/'+repository+'/actions/runs/'+explicit)] : findCapacityRuns(repository,adapters);
        if (explicit && (String(runs[0]?.id)!==explicit || runs[0].status!=='completed' || runs[0].conclusion!=='success')) {
            throw new Error('BLOCKED selected capacity evidence is missing, unfinished or unsuccessful.');
        }
        const cache=new Map();
        const results=await Promise.allSettled(selection.owners.map(async owner=>{
            const observation=trace.owners[owner];
            const selectionStarted=performance.now();
            let match=await selectCapacityRun(runs,owner,expected,selection,runtime,adapters,cache,observation.rejected);
            observation.evidence_selection_ms=Math.round(performance.now()-selectionStarted);
            if (match?.authentication_ms!==undefined) observation.evidence_authentication_ms=match.authentication_ms;
            let method='retained';
            if (match && !match.evidence) {
                const waiting={...adapters,checkWaiting:()=>requireLiveFull(lifecycle,match.run,'',observation)};
                try {
                    observation.run_id=match.run.id;
                    observation.method='joined';
                    const {run,jobs}=await waitForSelectedCapacityRun(repository,match.run,match.origin,waiting);
                    const authenticationStarted=performance.now();
                    const evidence=verifyCapacityRunEvidence(repository,run,[owner],{...match.origin,jobs},adapters);
                    requireEquivalentRuntime(evidence,owner,runtime);
                    observation.evidence_authentication_ms=Math.round(performance.now()-authenticationStarted);
                    match={...match,evidence,jobs};
                    method='joined';
                } catch (error) {
                    requireLiveFull(lifecycle,match.run,'',observation);
                    observation.rejected.push(String(match.run.id)+' '+String(error?.message ?? error));
                    match=null;
                }
            }
            if (!match) {
                observation.evidence_equivalence='no_authenticated_equivalent_result';
                if (explicit) throw new Error('BLOCKED selected run cannot qualify '+owner+'. '+observation.rejected.join(' '));
                observation.dispatch_reason='Applicable owner has no authenticated equivalent result.';
                const {run,request}=await dispatchCapacityOwner(owner,expected,selection,runtime,env,runs,{
                    ...adapters,checkWaiting:()=>requireLiveFull(lifecycle,null,'',observation),
                },observation);
                observation.run_id=run.id;
                observation.method='dispatched';
                report(null);
                const origin=originCapacityRequest(run,owner,expected,selection,adapters,cache);
                const waiting={...adapters,checkWaiting:()=>requireLiveFull(lifecycle,run,request,observation)};
                const completed=await waitForSelectedCapacityRun(repository,run,origin,waiting);
                const authenticationStarted=performance.now();
                const evidence=verifyCapacityRunEvidence(repository,completed.run,[owner],{...origin,jobs:completed.jobs},adapters);
                requireCurrentEnvironmentEvidence(evidence,selection);
                observation.evidence_authentication_ms=Math.round(performance.now()-authenticationStarted);
                match={run,origin,evidence,jobs:completed.jobs};
                method='dispatched';
            }
            observation.run_id=match.run.id;
            observation.method=method;
            observation.state=method==='dispatched'?'applicable_fresh':'applicable_reused';
            if (method!=='dispatched') {
                observation.evidence_equivalence='authenticated_equivalent_result';
                observation.dispatch_reason='Existing result satisfies the applicable workload.';
            }
            observation.jobs=match.jobs.filter(job=>job.name.startsWith('Log capacity ')).map(job=>({
                id:job.id,name:job.name,started_at:job.started_at,completed_at:job.completed_at,
            }));
            return ownerCapacityReceipt(owner,method,match.origin,match.evidence,selection);
        }));
        for (const [index,result] of results.entries()) {
            if (result.status==='rejected') {
                const state=trace.owners[selection.owners[index]];
                state.error=String(result.reason?.message ?? result.reason);
                state.state=state.error.startsWith('FAILED')?'failed':'blocked';
            }
        }
        const failed=results.find(result=>result.status==='rejected');
        if (failed) throw failed.reason;
        const receipt=capacityReceipt(selection,results.map(result=>result.value),runtime);
        report(receipt);
        return receipt;
    } catch (error) {
        report(null,String(error?.message ?? error));
        throw error;
    }
}

/** Reauthenticate original provider evidence and its immutable exact-target binding during publication.
 * @param {Record<string,string|undefined>} env Workflow source/base and prior receipt.
 * @param {CapacityAdapters} adapters Optional read-only Git and provider transports.
 * @returns {Promise<CapacityReceipt>} Independently verified exact receipt without any new dispatch.
 */
export async function verifyLogCapacity(env=process.env,adapters={}) {
    const prior=parseLastCapacityReport(env.LAST_CAPACITY_REPORT);
    const {REPOSITORY:repository,SOURCE_BRANCH:sourceBranch,CANDIDATE_SHA:candidate,DEVELOP_SHA:base}=env;
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository ?? '') || !SHA_PATTERN.test(candidate ?? '')
        || !SHA_PATTERN.test(base ?? '') || prior.candidate_sha!==candidate || prior.base_sha!==base) {
        throw new Error('BLOCKED prior capacity report differs from the selected exact source/base.');
    }
    const selection=readCapacityImpact(base,candidate,adapters.execute ?? capacityGit);
    if (!selection.owners.length && env.CAPACITY_EVIDENCE_RUN) {
        throw new Error('BLOCKED capacity evidence was selected for an unrelated candidate.');
    }
    const runtime=prior.runtime ?? null;
    if (runtime!==null && (!selection.owners.length || !validCapacityRuntime(runtime))) {
        throw new Error('BLOCKED capacity receipt has an unsupported target environment observation.');
    }
    if (!Array.isArray(prior.results) || JSON.stringify(prior.results.map(result=>result?.owner))!==JSON.stringify(selection.owners)) {
        throw new Error('BLOCKED capacity receipt fails exact owner admission.');
    }
    const call=adapters.api ?? api;
    const expected={repository,sourceBranch,candidate,base,requiredOwners:selection.owners};
    const cache=new Map();
    const results=[];
    for (const result of prior.results) {
        const runId=result.origin?.workflow_run;
        if (!/^[1-9]\d*$/.test(runId ?? '') || !['dispatched','joined','retained'].includes(result.method)
            || (env.CAPACITY_EVIDENCE_RUN && env.CAPACITY_EVIDENCE_RUN!==runId)) {
            throw new Error('BLOCKED capacity receipt original provenance is malformed.');
        }
        const current=call('repos/'+repository+'/actions/runs/'+runId);
        if (String(current?.id)!==runId || String(current.run_attempt)!==result.origin.workflow_attempt
            || current.status!=='completed' || current.conclusion!=='success') {
            throw new Error('BLOCKED original capacity run is unavailable, failed or superseded.');
        }
        const original=originCapacityRequest(current,result.owner,expected,selection,adapters,cache);
        if (result.method==='dispatched' && (original.equivalence || (env.GITHUB_RUN_ID
            && (current.actor?.login!=='github-actions[bot]'
                || !current.display_title.endsWith(' | automatic '+env.GITHUB_RUN_ID+'.'
                    +env.GITHUB_RUN_ATTEMPT+'.'+capacityRequestKey(result.owner,selection,runtime)))))) {
            throw new Error('BLOCKED fresh capacity receipt does not identify this integration dispatch.');
        }
        const {run,jobs}=await waitForSelectedCapacityRun(repository,current,original,adapters);
        const evidence=verifyCapacityRunEvidence(repository,run,[result.owner],{...original,jobs},adapters);
        requireCurrentEnvironmentEvidence(evidence,selection);
        if (result.method!=='dispatched') requireEquivalentRuntime(evidence,result.owner,runtime);
        results.push(ownerCapacityReceipt(result.owner,result.method,original,evidence,selection));
    }
    const verified=capacityReceipt(selection,results,runtime);
    if (JSON.stringify(prior)!==JSON.stringify(verified)) {
        throw new Error('BLOCKED original capacity evidence or exact candidate input binding differs.');
    }
    return verified;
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

/** Classify once before optional toolchain probing and seal an unrelated candidate immediately.
 * @param {Record<string,string|undefined>} env Exact source/base and trusted workflow outputs.
 * @returns {{applicable:true,analysis_ms:number}|CapacityReceipt} Applicability plan or complete not-applicable receipt.
 */
function planLogCapacity(env) {
    if (!env.GITHUB_OUTPUT || !env.CAPACITY_IMPACT_REPORT) {
        throw new Error('BLOCKED capacity plan needs trusted workflow output files.');
    }
    const started=performance.now();
    const selection=readCapacityImpact(env.DEVELOP_SHA,env.CANDIDATE_SHA);
    const analysis_ms=Math.round(performance.now()-started);
    const observations={analysis_ms,gate_elapsed_ms:analysis_ms,
        owners:Object.fromEntries(logCapacityPolicy().owners.map(owner=>{
            const applicable=selection.owners.includes(owner);
            return [owner,{applicability:selection.impact.decisions[owner],
                state:applicable ? 'awaiting_full' : 'not_applicable',
                evidence_equivalence:applicable ? 'pending' : 'not_requested',
                dispatch_reason:applicable ? 'Fresh dispatch requires successful ordinary FULL.' : 'No applicable workload input changed.'}];
        })),
        source_capacity_jobs:0,source_capacity_job_seconds:0,
        new_capacity_runs:0,verified_new_capacity_jobs:0,verified_new_capacity_job_seconds:0};
    if (selection.owners.length) {
        writeFileSync(env.CAPACITY_IMPACT_REPORT,JSON.stringify({analysis:selection.impact,
            receipt:null,observations},null,2)+'\n');
        appendFileSync(env.GITHUB_OUTPUT,`applicable=true\nplan_analysis_ms=${analysis_ms}\nplan_written=true\n`);
        return {applicable:true,analysis_ms};
    }
    if (env.CAPACITY_EVIDENCE_RUN) throw new Error('BLOCKED capacity evidence was selected for an unrelated candidate.');
    const receipt=capacityReceipt(selection,[],null);
    writeFileSync(env.CAPACITY_IMPACT_REPORT,JSON.stringify({analysis:selection.impact,receipt,observations},null,2)+'\n');
    writeWorkflowOutput(env.GITHUB_OUTPUT,receipt);
    appendFileSync(env.GITHUB_OUTPUT,'applicable=false\n');
    if (env.GITHUB_STEP_SUMMARY) {
        appendFileSync(env.GITHUB_STEP_SUMMARY,
            `### Log capacity qualification\n\nArchive and export both \`not_applicable\`.\n\n0 capacity jobs dispatched · ${analysis_ms} ms dependency analysis\n`);
    }
    return receipt;
}

/** Select plan, qualify or read-only verify mode and publish its result to GITHUB_OUTPUT.
 * @param {string[]} argv Node command arguments.
 * @param {Record<string,string|undefined>} env Workflow environment.
 * @returns {Promise<CapacityReceipt|{applicable:true,analysis_ms:number}>} Compact trusted report or applicable plan.
 */
export async function main(argv=process.argv.slice(2),env=process.env) {
    const mode=argv[0];
    if (argv.length!==1 || !['plan','qualify','verify'].includes(mode)) {
        throw new Error('Usage: node .github/scripts/develop-log-capacity.mjs plan|qualify|verify');
    }
    if (mode==='plan') return planLogCapacity(env);
    let observations=null;
    let report;
    try {
        report=mode==='qualify'
            ? await qualifyLogCapacity(env,{reportImpact:impact=>{
                observations=impact.observations;
                if (env.CAPACITY_IMPACT_REPORT) {
                    writeFileSync(env.CAPACITY_IMPACT_REPORT,JSON.stringify(impact,null,2)+'\n');
                }
            }})
            : await verifyLogCapacity(env);
    } catch (error) {
        if (mode==='qualify' && env.GITHUB_STEP_SUMMARY) {
            const details=Object.entries(observations?.owners ?? {}).map(([owner,status])=>
                '- '+owner+' — '+status.state+(status.run_id ? ' · run '+status.run_id : ''));
            appendFileSync(env.GITHUB_STEP_SUMMARY,['### Log capacity qualification blocked','',
                String(error?.message ?? error).replace(/[\r\n]/g,' '),'',...details,''].join('\n'));
        }
        throw error;
    }
    if (typeof env.GITHUB_OUTPUT!=='string' || env.GITHUB_OUTPUT.length===0) {
        throw new Error('BLOCKED GitHub workflow output file is unavailable.');
    }
    if (mode==='verify') verifyImpactArtifact(env,report);
    if (mode==='qualify' && env.GITHUB_STEP_SUMMARY) {
        const {decisions,capacity_jobs_dispatched}=report.impact;
        const rows=logCapacityPolicy().owners.map(owner=>{
            const result=report.results.find(row=>row.owner===owner);
            const provenance=result ? `[Run ${result.origin.workflow_run}](https://github.com/${env.REPOSITORY}/actions/runs/${result.origin.workflow_run}/attempts/${result.origin.workflow_attempt})` : '—';
            return `| ${owner} | ${decisions[owner]} | ${provenance} |`;
        });
        appendFileSync(env.GITHUB_STEP_SUMMARY,[
            '### Log capacity qualification','',
            '| Owner | Decision | Original evidence |','| --- | --- | --- |',...rows,'',
            `${observations.new_capacity_runs} new capacity runs · ${capacity_jobs_dispatched} dispatched matrix jobs`,'',
            `${observations.verified_new_capacity_jobs} authenticated new jobs · ${observations.verified_new_capacity_job_seconds} s new job time`,'',
            `${observations.source_capacity_jobs} authenticated original capacity jobs · ${observations.source_capacity_job_seconds} s original capacity job time`,'',
            `${observations.analysis_ms} ms dependency analysis · ${Math.round(observations.gate_elapsed_ms/1000)} s gate elapsed`,'',
        ].join('\n'));
    }
    writeWorkflowOutput(env.GITHUB_OUTPUT,report);
    return report;
}

// Older workflow revisions load this entry point from the frozen develop tree.
// Reject that invocation before planning, provider requests or receipt creation.
// Replay original evidence against its immutable historical workflow revision.
if (process.argv[1] && fileURLToPath(import.meta.url)===process.argv[1]) {
    process.stderr.write('BLOCKED automatic log capacity qualification was retired in #490. Select the current integration workflow.\n');
    process.exitCode=1;
}
