/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/develop-integration.mjs
 * Module Type: Protected Develop Integration Evidence Publisher
 * Purpose: Verify source, artifact and full-matrix evidence before a protected non-forced develop fast-forward.
 * Responsibilities:
 *   - Bind fresh BASIC and FULL to the final single-commit candidate after automatic preparation
 *   - Publish allowlisted generated data through GitHub APIs without checking out candidate code
 *   - Record actual native owners and create same-run exact-candidate required check runs
 *   - Bind the protected-branch commit status to that same verified FULL and Actions identity
 *   - Dispatch and await BASIC for verified one-commit prepared candidates
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {readCoverageArtifact} from './artifact-transport.mjs';
import {loadIntegrationQualification} from './integration-evidence-reader.mjs';
import {fullMatrixOwners,requireCurrentWorkflowOwners,advisoryMatrixOwners} from './ci-owner-contract.mjs';
import {requireOwnerRuleset} from './release-owner-authorization.mjs';
import {bindTrustedBasicReport} from './trusted-basic.mjs';
import {verifyRuntimePlanAdmissionRecord,sha256Evidence,RUNTIME_PLAN_POLICY_PATHS,equivalentQualificationTool} from './runtime-plan-admission.mjs';
import {INTEGRATION_OPTIONAL_JOBS,loadFeatureExecution,readFeatureExecutionArchive,loadIndependentQualification,matchesHostedInputs,
    loadFullOwnerRuntimeProof,verifyFeatureOwners,verifyFeatureBasic,
    verifyFeatureJobInventory,hostedQualificationReceipt,HOSTED_QUALIFICATION_JOB,HOSTED_QUALIFICATION_STEPS} from './feature-qualification.mjs';
import {createHash} from 'node:crypto';
import {isDeepStrictEqual} from 'node:util';
import {readFileSync} from 'node:fs';
import {validIntegrationBranch} from './integration-branches.mjs';

export {validBranchName,validIntegrationBranch} from './integration-branches.mjs';

/** Bound the complete semantic version text admitted from an immutable Git blob.
 * Type: number. Units: bytes. Scope: one winapp/VERSION blob.
 * Consumers: readWinappVersion.
 * Rationale: 64 bytes accommodates three numeric components and a final newline
 * while refusing binary or unexpectedly large version inputs before decoding.
 */
const WINAPP_VERSION_MAX_BYTES=64;
/** Bound an immutable JSON baseline fetched through the GitHub contents API.
 * Type: number. Units: bytes. Scope: one historical runtime-plan baseline.
 * Consumers: loadTrustedBasicEvidence. Rationale: the committed baseline is small and must arrive complete.
 */
const RUNTIME_PLAN_BASELINE_MAX_BYTES=1024*1024;
/** Bound one immutable policy source blob downloaded for independent receipt validation.
 * Type: number. Units: bytes. Scope: one changed runtime-plan policy file.
 * Consumers: runtimePlanPolicyChanges. Rationale: policy code is source-sized; oversized evidence is refused.
 */
const RUNTIME_PLAN_POLICY_BLOB_MAX_BYTES=8*1024*1024;

/** Retain the immutable published baseline used to admit one WinApp candidate.
 * @typedef {{main_sha:string,main_version:string,candidate_version:string,inputs_changed:boolean}} WinappVersionProof
 */

/**
 * Space status requests while awaiting the prepared candidate's BASIC run.
 * Type: number.
 * Units: milliseconds.
 * Scope: one prepared candidate's BASIC qualification.
 * Consumers: waitForPreparedBasic.
 * Rationale: five-second polling observes completion without a tight API loop.
 */
const PREPARED_BASIC_POLL_INTERVAL_MS=5000;

/**
 * Bound waiting for the prepared candidate's BASIC run, including queue time.
 * Type: number.
 * Units: milliseconds.
 * Scope: one prepared candidate's BASIC qualification.
 * Consumers: waitForPreparedBasic.
 * Rationale: fifteen minutes leaves time within the twenty-minute publisher job for setup and evidence validation.
 */
const PREPARED_BASIC_WAIT_TIMEOUT_MS=15*60*1000;
/** Bound transient provider reads while reconciling one BASIC dispatch. Type: number. Units: attempts. Scope: one dispatch and wait. Consumers: prepared BASIC reconciliation. Rationale: delayed Actions indexes recover while a persistent outage fails closed. */
const PREPARED_BASIC_READ_ATTEMPTS=3;
/** Limit run-index discovery before the existing full BASIC wait begins. Type: number. Units: milliseconds. Scope: one post-dispatch run lookup. Consumers: dispatchPreparedBasic. Rationale: two polling intervals recover normal indexing delay without adding a second qualification-sized deadline. */
const PREPARED_BASIC_DISCOVERY_TIMEOUT_MS=15_000;

/** Admit only the owner or GitHub Actions bot as a BASIC workflow actor.
 * @param {unknown} login Provider-reported actor login.
 * @param {string} owner Exact configured repository owner.
 * @returns {boolean} Whether the actor is authorized for a token-triggered candidate run.
 */
function trustedBasicActor(login,owner) {
    return typeof login==='string'
        && [owner.toLowerCase(),'github-actions[bot]'].includes(login.toLowerCase());
}

/** Bound visibility reads and writes after an explicit required-check enforcement rejection.
 * Type: number. Units: attempts. Scope: one exact-candidate develop publication.
 * Consumers: readPublishedRecord and integrateDevelop.
 * Rationale: six attempts allow a short provider propagation window and keep permanent failures bounded.
 */
const REQUIRED_CHECK_PROPAGATION_ATTEMPTS=6;
/** Separate rejected publication attempts while GitHub propagates the required check.
 * Type: number. Units: milliseconds. Scope: one exact-candidate develop publication.
 * Consumers: readPublishedRecord, integrateDevelop and pauseRequiredCheckPropagation.
 * Rationale: two seconds allows provider propagation between bounded reconciliation reads or publication attempts.
 */
const REQUIRED_CHECK_PROPAGATION_DELAY_MS=2000;

/** Identify the installed main-owned integration workflow that may publish protected refs.
 * Type: string. Units: repository-relative workflow path. Scope: one integration run.
 * Consumers: workflow-context validation and retained integration records.
 * Rationale: one explicit path prevents another workflow from presenting the privileged owner identity.
 */
const WORKFLOW_PATH='.github/workflows/develop-integration.yml';
/** Identify the source workflow that produces the original squash's BASIC evidence.
 * Type: string. Units: repository-relative workflow path. Scope: selected source S.
 * Consumers: BASIC run selection, evidence verification and inherited authority validation.
 * Rationale: a fixed producer path excludes unrelated successful checks from BASIC qualification.
 */
const PREPARATION_PATH='.github/workflows/candidate-preparation.yml';
/** Pin every explicit executable BASIC evaluator input to protected develop's inherited content.
 * Type: string[]. Units: repository-relative file paths. Scope: source S compared with develop P.
 * Consumers: requireInheritedBasicWorkflow and its complete source-contract subtree comparison.
 * Rationale: branch-authored evaluator changes must not authenticate their own BASIC result.
 */
const BASIC_AUTHORITY_PATHS=[
    PREPARATION_PATH,
    'scripts/audit.php','scripts/cli_guard.php','scripts/audit_lib.php','scripts/audit_process.php',
    'scripts/audit_performance.php','scripts/audit_source_evidence.php','scripts/audit_route_performance.php',
    'scripts/audit_winapp.php','scripts/runtime_plan_metrics.php','scripts/audit_registry.php','scripts/audit_php_registry.php',
    'scripts/audit_performance_registry.php','scripts/audit_route_probe_registry.php',
    'scripts/source_contract_debt_baseline.json','scripts/check_source_documentation.php',
    'scripts/source_contracts/debt_ratchet.php','scripts/source_contracts/inventory.php',
    'scripts/source_contracts/php.php','scripts/source_contracts/javascript.php',
    'scripts/source_contracts/python.php','scripts/source_contracts/scripts.php',
    'scripts/source_contracts/changes.php','scripts/source_contracts/python_scan.py',
];
/** Limit the finite parallel-CI evaluator transition while all actual scanner implementations remain inherited.
 * Type: Map<string,string>. Units: exact repository-relative paths and regular-file Git blob SHAs. Scope: owner-dispatched protected-develop installation.
 * Consumers: inherited authority comparison after the workflow installation is independently authenticated.
 * Rationale: the evaluator transition is bound to independently qualified blobs while scanner implementations remain inherited.
 */
const AUTHORITY_UPDATE_PATHS=new Map([
    [PREPARATION_PATH,'fd4d95e7ad7d8a4494c29016b17b7c6b65ae82de'],
    ['scripts/audit.php','b09c00f41800de806f91a86477999921966e4419'],
    ['scripts/audit_lib.php','10fa4f72de1a624125221f8c4a05db6e8908b8c5'],
    ['scripts/audit_source_evidence.php','3881cc132866ccecc83cca1059f32b0070cd54f4'],
    ['scripts/audit_registry.php','4fb229c0be42dfd5d086c948a47f1b7e25dca398'],
    ['scripts/audit_php_registry.php','783544714d6f918b35e2c09c3a7016bd7a26b82d'],
]);
/** Seal the one generated companion already present in the exact qualified source tree.
 * Type: Map<string,string>. Units: one repository-relative regular-file path and Git blob SHA.
 * Scope: this finite parallel-CI transition only. Consumers: source-tree authentication and stage-2 leaf allowlist.
 * Rationale: the prepared manifest must remain byte-identical after the evaluator is restored, while other generated inputs stay inherited.
 */
const AUTHORITY_UPDATE_GENERATED=new Map([
    ['app/core-manifest.json','42a26c98cb69a39406fb34e7183343c0d65b8d09'],
]);
/** Retain the exact reviewed source and successful hosted run that own this finite evaluator update.
 * Type: Readonly<{source:string,tree:string,run:string,attempt:number,branch:string}>. Units: immutable Git, Actions and source-branch identities.
 * Scope: the single qualified parallel-CI authority transition. Consumers: protected installation authentication.
 * Rationale: the new FULL evaluator must be an independently retained qualified toolchain, not candidate-selected code.
 */
const AUTHORITY_UPDATE_SOURCE=Object.freeze({source:'ebde37ae7bd5c80ad1cb8733b7fb8fd2acb6cac1',
    tree:'4f01e2e5bf24bd5b34137a515075b4105889f87c',run:'38790736942',attempt:2,branch:'feature/ci_parallelization'});
/** Map the three generated artifact entry names to the only permitted candidate-owned paths.
 * Type: Map<string,string>. Units: artifact entry names and repository-relative file paths.
 * Scope: read-only preparation transport and generated-only candidate publication.
 * Consumers: publishPreparedCandidate and exact generated-delta verification.
 * Rationale: the publisher accepts generated data only and cannot install arbitrary source or workflow files.
 */
const GENERATED=new Map([
    ['modules.php','app/runtime/modules.php'],
    ['production-files.json','app/production-files.json'],
    ['core-manifest.json','app/core-manifest.json'],
]);
/** Record the maintainer-requested minimal source gate without functional regression owners.
 * Type: string[]. Units: central audit suite identifiers. Scope: original squash S.
 * Consumers: integration records and downstream release coverage verification.
 * Rationale: syntax and named-declaration checks are the complete approved BASIC contract.
 */
const BASIC_PROFILE=['php-lint-changed','js-lint-changed','source-documentation-changed'];
/** Require every native owner of the existing complete integration matrix.
 * Type: string[]. Units: GitHub Actions job names. Scope: exact prepared integration candidate A.
 * Consumers: validateDevelopIntegration and its recorded successful native owner IDs.
 * Rationale: FULL must retain source, database, browser, package and aggregate owners before develop moves.
 */
const FULL_OWNERS=fullMatrixOwners();

/** Encode one branch ref while preserving its structural slash separators.
 * @param {string} branch Valid complete Git branch name.
 * @returns {string} URL-safe branch ref path.
 */
function encodedBranch(branch) {
    return encodeURIComponent(branch).replace(/%2F/gi,'/');
}

/** Match the installed workflow reference including GitHub's repository-prefixed environment form.
 * @param {string} repository Exact owner/repository configured for this run.
 * @param {string} workflowRef GitHub workflow reference environment value.
 * @param {boolean} [authorityUpdate=false] Whether the independently integrated develop installation owns this run.
 * @param {string} [featureRef=''] Explicit owner-selected feature/main ref for the versioned qualification path.
 * @returns {boolean} True only for the exact selected workflow/ref or the historical protected-develop installation.
 */
function trustedWorkflowRef(repository,workflowRef,authorityUpdate=false,featureRef='') {
    const branch=featureRef ? featureRef.slice('refs/heads/'.length) : (authorityUpdate ? 'develop' : 'main');
    return workflowRef===WORKFLOW_PATH+'@refs/heads/'+branch
        || workflowRef===repository+'/'+WORKFLOW_PATH+'@refs/heads/'+branch;
}

/** Resolve the exact server-selected workflow branch without silently substituting main.
 * @param {WorkflowContext} context Actual workflow ref and qualification mode.
 * @returns {string} Selected feature/main branch, or the historical protected-develop branch.
 */
function integrationBranch(context) {
    return context.featureQualification ? context.ref.slice('refs/heads/'.length) : (context.authorityUpdate ? 'develop' : 'main');
}

/** Admit the owner's selected feature workflow while keeping legacy authority modes explicit.
 * @param {WorkflowContext} context Actual workflow ref and versioned qualification mode.
 * @returns {boolean} Whether the ref belongs to the selected supported integration path.
 */
function trustedIntegrationRef(context) {
    return context.featureQualification
        ? context.ref==='refs/heads/main' || context.ref.startsWith('refs/heads/') && validIntegrationBranch(context.ref.slice(11))
        : context.ref===(context.authorityUpdate ? 'refs/heads/develop' : 'refs/heads/main');
}

/** Require explicit maintainer selection before a feature-authored workflow can publish protected integration.
 * @param {WorkflowContext} context Exact actual workflow identity.
 * @param {Record<string,unknown>} run Independently fetched current run including actor and triggering actor.
 * @param {GithubApi} call Read-only provider adapter.
 * @returns {void} Throws for an unapproved actor or foreign feature workflow; ordinary historical main modes remain supported.
 */
function requireFeatureDispatch(context,run,call) {
    if (!context.featureQualification) return;
    const owner=context.repository.split('/')[0];
    if (run.actor?.login!==owner || run.triggering_actor?.login!==owner
        || !['admin','maintain'].includes(call(`repos/${context.repository}/collaborators/${encodeURIComponent(owner)}/permission`)?.permission)) {
        throw new Error('BLOCKED feature integration requires explicit owner workflow selection.');
    }
}

/** GitHub API adapter supporting exact paths, methods and JSON payloads.
 * @typedef {function(string,string=,(Record<string,unknown>|null)=):Record<string,unknown>} GithubApi
 */
/** Exact successful GitHub check run returned by the native checks endpoint.
 * @typedef {{id:number,name:string,head_sha:string,external_id:string,
 *     status:'completed',conclusion:'success',app:{id:number},
 *     check_suite:{id:number},details_url:string|null}} VerifiedCheckRun
 */
/** Integration request bound to the user-selected feature source and observed develop lease.
 * @typedef {{branch:string,sourceSha:string,candidateSha:string,expectedDevelopSha:string,sourceBase:string,basicRunId:number|string,basicRunAttempt:number|string,integrationCheckId?:number,matrixCheckId?:number,basicArtifactId?:number,basicArtifactDigest?:string,qualifiedRun?:string,branchRun?:string}} IntegrationRequest
 */
/** Retained protocol shared by normal integration and no-ref-write owner recovery.
 * @typedef {{schema_version:1|2,repository:string,source_branch:string,source_sha:string,candidate_sha:string,candidate_tree:string,expected_develop_sha:string,source_base:string,workflow_sha:string,workflow_path:string,run_id:string,run_attempt:string,basic_profile:string[],native_owners:Array<{id:number,name:string,status:string,conclusion:string}>,check_run_id?:number,matrix_check_run_id?:number,matrix_status_id?:number,matrix_status_target_url?:string,winapp_version?:WinappVersionProof,feature_qualification?:import('./feature-qualification.mjs').FeatureQualification,recovery_mode?:'existing-develop',observed_develop_sha?:string,ref_write?:boolean,authority_update?:{anchor:ReturnType<typeof loadIntegrationQualification>,inherited_basic:Record<string,unknown>}}} IntegrationEvidenceRecord
 */
/** Protected workflow identity taken from the current GitHub Actions environment.
 * @typedef {{repository:string,workflowPath:string,workflowRef:string,eventName:string,ref:string,runId:number|string,runAttempt:number|string,headSha:string,authorityUpdate?:boolean,featureQualification?:boolean,hostedEvidence?:boolean,stage?:'execution'|'publication',qualifiedRun?:string,branchRun?:string}} WorkflowContext
 */

/** Require an exact selected branch SHA and current observed develop SHA.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Owner/repository.
 * @param {string} branch Valid exact source branch.
 * @param {string} expectedCandidate Expected currently published candidate SHA A.
 * @param {string} expectedDevelop Expected develop lease SHA P.
 * @returns {{source:string,develop:string}} Current exact branch heads.
 */
function readHeads(call,repository,branch,expectedCandidate,expectedDevelop) {
    const source=call('repos/'+repository+'/git/ref/heads/'+encodedBranch(branch))?.object?.sha;
    const develop=call('repos/'+repository+'/git/ref/heads/develop')?.object?.sha;
    if (source!==expectedCandidate || develop!==expectedDevelop) throw new Error('BLOCKED prepared source or develop ref changed.');
    return {source,develop};
}

/** Read the complete recursive Git tree needed to compare every path without the 300-file commit API limit.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Owner/repository.
 * @param {string} treeSha Exact tree object SHA.
 * @returns {Map<string,string>} Complete leaf-path-to-mode/type/object identity mapping; directory rows are validated but excluded from delta comparison.
 */
function completeTree(call,repository,treeSha) {
    const response=call('repos/'+repository+'/git/trees/'+treeSha+'?recursive=1');
    if (response?.sha!==treeSha || response?.truncated!==false || !Array.isArray(response.tree)) {
        throw new Error('BLOCKED complete recursive Git tree is unavailable or truncated.');
    }
    const entries=new Map(),files=new Map();
    for (const entry of response.tree) {
        const validModeType=(entry?.mode==='040000' && entry?.type==='tree')
            || (['100644','100755','120000'].includes(entry?.mode) && entry?.type==='blob')
            || (entry?.mode==='160000' && entry?.type==='commit');
        if (typeof entry?.path!=='string' || entry.path.length===0 || !/^[a-f0-9]{40}$/.test(entry?.sha ?? '')
            || !validModeType || entries.has(entry.path)) throw new Error('BLOCKED malformed or duplicate Git tree path.');
        entries.set(entry.path,entry);
        // Tree-object SHAs change when a leaf below the directory changes; only leaf identity
        // describes the source delta relevant to allowlisted generated files and BASIC tools.
        if (entry.type!=='tree') files.set(entry.path,entry.mode+':'+entry.type+':'+entry.sha);
    }
    return files;
}

/** Compare complete protected qualification inputs from two immutable trees.
 * @param {GithubApi} call Independent provider reader.
 * @param {string} repository Exact owner/repository.
 * @param {string} originalTree Original workflow commit tree.
 * @param {string} currentTree Current workflow commit tree.
 * @returns {boolean} Whether all workflow and audit paths retain identical identity.
 */
function sameQualificationAuthority(call,repository,originalTree,currentTree) {
    const original=completeTree(call,repository,originalTree);
    const current=completeTree(call,repository,currentTree);
    return [...new Set([...original.keys(),...current.keys()])].every(path=>
        !path.startsWith('.github/') && !path.startsWith('scripts/') || original.get(path)===current.get(path));
}

/** Require reused FULL to match the workflow and audit authority of hosted qualification.
 * @param {Record<string,unknown>} record Authenticated prior execution seal.
 * @param {string} authority Current selected workflow SHA.
 * @param {GithubApi} call Independent provider reader.
 * @returns {void} Throws if the original FULL used different or unverifiable authority.
 */
export function requireMatchingQualificationAuthority(record,authority,call) {
    const repository=record.repository,original=record.feature_qualification.execution.workflow_sha;
    if (original===authority) return;
    const before=call(`repos/${repository}/commits/${original}`);
    const after=call(`repos/${repository}/commits/${authority}`);
    if (before?.sha!==original || after?.sha!==authority
        || !sameQualificationAuthority(call,repository,before.commit?.tree?.sha,after.commit?.tree?.sha)) {
        throw new Error('BLOCKED prior FULL has different qualification authority. Qualify the current candidate.');
    }
}

/**
 * Admit hosted reuse only under the installed workflow and audit authority.
 * @param {Record<string,unknown>} record Authenticated prior execution seal.
 * @param {string} authority Current selected workflow SHA.
 * @param {GithubApi} call Independent provider reader.
 * @param {string} [branch=record.source_branch] Current source branch, also used by hosted authoring.
 * @returns {boolean} Whether the exact original workflow and protected execution inputs allow hosted reuse.
 */
export function canReuseHostedQualification(record,authority,call,branch=record.source_branch) {
    const hosted=record.feature_qualification?.hosted;
    if (!hosted || hosted.workflow_sha!==authority
        || authority!==record.candidate_sha || branch!==record.source_branch) return false;
    const repository=record.repository;
    if (hosted.inputs) {
        const inputs=hosted.inputs;
        if (!matchesHostedInputs(inputs,{candidate:record.candidate_sha,base:record.expected_develop_sha,
            tree:record.candidate_tree})) return false;
        // Exact W and A freeze runner, runtime, fixture, audit and checkout contracts.
        // The independently resolved main ref is the remaining authoring input.
        const main=call(`repos/${repository}/git/ref/heads/main`)?.object?.sha;
        return main===inputs.main_sha;
    }
    // Historical receipts have no captured comparison scope. Keep their narrower rule.
    const base=call(`repos/${repository}/commits/${record.expected_develop_sha}`);
    if (base?.sha!==record.expected_develop_sha) throw new Error('BLOCKED hosted qualification base is unavailable.');
    return sameQualificationAuthority(call,repository,base.commit.tree.sha,record.candidate_tree);
}

/** Select the same tracked WinApp inputs that trigger installer rebuilding.
 * @param {string} path Repository-relative leaf path from a complete Git tree.
 * @returns {boolean} True for WinApp runtime/build/assets/dependencies/version;
 *     tests and the two non-distributed instruction/readme files are excluded.
 */
function isWinappInstallerInput(path) {
    return path.startsWith('winapp/') && !path.startsWith('winapp/tests/')
        && !['winapp/README.md','winapp/AGENTS.md'].includes(path);
}

/** Read and authenticate the complete version blob without the Contents API.
 * @param {GithubApi} call Read-only provider adapter.
 * @param {string} repository Exact owner/repository identity.
 * @param {Map<string,string>} tree Complete path-to-mode/type/blob identities.
 * @returns {string} Canonical numeric X.Y.Z version; missing, malformed, truncated,
 *     non-regular or hash-mismatched evidence throws.
 */
function readWinappVersion(call,repository,tree) {
    const entry=tree.get('winapp/VERSION');
    if (typeof entry!=='string' || !/^100644:blob:[a-f0-9]{40}$/.test(entry)) {
        throw new Error('BLOCKED winapp/VERSION must be a regular tracked file.');
    }
    const sha=entry.split(':')[2],blob=call(`repos/${repository}/git/blobs/${sha}`);
    if (blob?.sha!==sha || blob.encoding!=='base64' || typeof blob.content!=='string'
        || !Number.isSafeInteger(blob.size) || blob.size<1 || blob.size>WINAPP_VERSION_MAX_BYTES) {
        throw new Error('BLOCKED complete winapp/VERSION blob is unavailable.');
    }
    const encoded=blob.content.replace(/[\r\n]/g,''),bytes=Buffer.from(encoded,'base64');
    // Git blob identity includes its object header; decoded length and canonical
    // Base64 also reject partial provider responses before parsing the version.
    const hash=createHash('sha1').update(`blob ${bytes.length}\0`).update(bytes).digest('hex');
    if (bytes.length!==blob.size || bytes.toString('base64')!==encoded || hash!==sha) {
        throw new Error('BLOCKED winapp/VERSION blob is incomplete or has a different identity.');
    }
    const version=bytes.toString('utf8').trim();
    if (!/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/.test(version)) {
        throw new Error('BLOCKED winapp/VERSION must contain canonical numeric X.Y.Z.');
    }
    return version;
}

/** Refuse changed installer inputs without a version above the published main.
 * @param {GithubApi} call Read-only provider adapter; failures remain blocking.
 * @param {string} repository Exact owner/repository identity.
 * @param {string} candidateTree Immutable complete candidate tree SHA.
 * @returns {WinappVersionProof} Exact main SHA, both versions and full installer
 *     delta decision; equal/lower versions with changed inputs throw before FULL.
 */
export function requireWinappVersion(call,repository,candidateTree) {
    const main=call(`repos/${repository}/git/ref/heads/main`)?.object?.sha;
    if (!/^[a-f0-9]{40}$/.test(main ?? '') || !/^[a-f0-9]{40}$/.test(candidateTree ?? '')) {
        throw new Error('BLOCKED exact main/candidate identity is unavailable for WinApp version admission.');
    }
    const baseline=call(`repos/${repository}/commits/${main}`);
    if (baseline?.sha!==main || !/^[a-f0-9]{40}$/.test(baseline.commit?.tree?.sha ?? '')) {
        throw new Error('BLOCKED main tree is unavailable for WinApp version admission.');
    }
    const before=completeTree(call,repository,baseline.commit.tree.sha);
    const after=completeTree(call,repository,candidateTree);
    const mainVersion=readWinappVersion(call,repository,before);
    const candidateVersion=readWinappVersion(call,repository,after);
    const paths=new Set([...before.keys(),...after.keys()]);
    const changed=[...paths].some(path=>isWinappInstallerInput(path) && before.get(path)!==after.get(path));
    const oldParts=mainVersion.split('.').map(BigInt),newParts=candidateVersion.split('.').map(BigInt);
    const firstDifferent=newParts.findIndex((part,index)=>part!==oldParts[index]);
    if (changed && (firstDifferent<0 || newParts[firstDifferent]<oldParts[firstDifferent])) {
        throw new Error(`BLOCKED WinApp installer inputs changed from main ${main}, but winapp/VERSION `
            +`${candidateVersion} must be greater than published ${mainVersion}. Increase the WinApp version before integration.`);
    }
    if (call(`repos/${repository}/git/ref/heads/main`)?.object?.sha!==main) {
        throw new Error('BLOCKED main moved during WinApp version admission; select a fresh baseline.');
    }
    return {main_sha:main,main_version:mainVersion,candidate_version:candidateVersion,inputs_changed:changed};
}

/** Require the source checkout's BASIC workflow and transitive evaluator inputs to match protected develop.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Owner/repository.
 * @param {string} sourceTree Tree SHA for source S.
 * @param {string} baseTree Tree SHA for protected develop P.
 * @param {boolean} [authorityUpdate=false] Permit only the bounded evaluator transition after authenticating protected develop authority.
 * @returns {void} Returns only when all pinned BASIC evaluator files and source-contract leaves match both trees.
 */
function requireInheritedBasicAuthority(call,repository,sourceTree,baseTree,authorityUpdate=false) {
    const source=completeTree(call,repository,sourceTree),base=completeTree(call,repository,baseTree);
    for (const path of BASIC_AUTHORITY_PATHS) {
        if (authorityUpdate && AUTHORITY_UPDATE_PATHS.has(path)
            && source.get(path)==='100644:blob:'+AUTHORITY_UPDATE_PATHS.get(path) && base.has(path)) continue;
        if (!source.has(path) || source.get(path)!==base.get(path)) {
            throw new Error('BLOCKED selected S changes or omits BASIC authority input inherited from protected develop P: '+path);
        }
    }
    const contractPrefix='scripts/source_contracts/';
    const contractPaths=new Set([...source.keys(),...base.keys()].filter(path=>path.startsWith(contractPrefix)));
    for (const path of contractPaths) {
        if (source.get(path)!==base.get(path)) {
            throw new Error('BLOCKED selected S changes BASIC source-contract executable or configuration input inherited from P: '+path);
        }
    }
}

/** Load a bounded complete REST collection while rejecting duplicate IDs and changing totals.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} path Collection endpoint with no page parameter.
 * @param {string} key Response property containing rows.
 * @returns {Record<string,unknown>[]} Complete stable rows.
 */
function completeRows(call,path,key) {
    const rows=[],ids=new Set();let total=null;
    for (let page=1;page<=20;page++) {
        const separator=path.includes('?')?'&':'?';
        const response=call(path+separator+'per_page=100&page='+page);
        if (!Array.isArray(response?.[key]) || !Number.isSafeInteger(response.total_count) || response.total_count<0
            || (total!==null && total!==response.total_count)) throw new Error('BLOCKED complete '+key+' inventory unavailable.');
        total=response.total_count;
        for (const row of response[key]) {
            if (!Number.isSafeInteger(row?.id) || ids.has(row.id)) throw new Error('BLOCKED duplicate or unidentified '+key+' row.');
            ids.add(row.id);rows.push(row);
        }
        if (rows.length===total) return rows;
        if (response[key].length===0 || rows.length>total) throw new Error('BLOCKED truncated or inconsistent '+key+' inventory.');
    }
    throw new Error('BLOCKED '+key+' inventory exceeds the bounded page limit.');
}

/** Compare recursive Git trees by leaf identity, including modes and object types.
 * @param {Array<{path:string,type:string,mode:string,sha:string}>} before Complete base tree entries.
 * @param {Array<{path:string,type:string,mode:string,sha:string}>} after Complete candidate tree entries.
 * @returns {string[]} Sorted changed leaf paths.
 */
function changedQualificationPaths(before,after) {
    const leafMap=entries=>{
        const result=new Map();
        for (const {path,type,mode,sha} of entries) {
            if (type==='tree') continue;
            if (typeof path!=='string' || path==='' || !/^[a-f0-9]{40}$/.test(sha ?? '')
                || !/^(?:100644|100755|120000|160000)$/.test(mode ?? '')
                || !['blob','commit'].includes(type) || result.has(path)) {
                throw new Error('BLOCKED qualification equivalence needs complete canonical Git tree leaves.');
            }
            result.set(path,JSON.stringify([type,mode,sha]));
        }
        return result;
    };
    const oldLeaves=leafMap(before),newLeaves=leafMap(after);
    return [...new Set([...oldLeaves.keys(),...newLeaves.keys()])]
        .filter(path=>oldLeaves.get(path)!==newLeaves.get(path)).sort();
}

/** Prove bounded PHP qualification changes from complete immutable authority and candidate trees.
 * @param {Array<{path:string,type:string,mode:string,sha:string}>} base Protected base tree leaves and directories.
 * @param {Array<{path:string,type:string,mode:string,sha:string}>} candidate Exact qualified candidate tree.
 * @param {function():Array<{path:string,type:string,mode:string,sha:string}>} authority Current workflow tree reader.
 * @param {string[]} policyPaths Independently inventoried changed protected paths.
 * @param {function(string):Buffer|null} readBlob Authenticated immutable blob reader.
 * @param {Buffer} executingPublisher Exact bytes of the publisher currently executing.
 * @returns {boolean} Whether all changes fit the bounded qualification equivalence proof.
 */
export function proveQualificationEquivalence(base,candidate,authority,policyPaths,readBlob,executingPublisher) {
    const manifest='app/core-manifest.json';
    const publisher='.github/scripts/develop-integration.mjs';
    const file=(tree,path)=>tree.find(entry=>entry.path===path && entry.type==='blob' && entry.mode==='100644');
    const changed=changedQualificationPaths(base,candidate).filter(path=>path!==manifest);
    const protectedChanges=changed.filter(path=>RUNTIME_PLAN_POLICY_PATHS.includes(path));
    if (!protectedChanges.length || !isDeepStrictEqual(protectedChanges,policyPaths)
        || !protectedChanges.every(path=>path.endsWith('.php'))) return false;
    const workflow=authority();
    if (![base,candidate,workflow].every(tree=>file(tree,manifest))
        || changedQualificationPaths(workflow,candidate).some(path=>path!==manifest)) return false;
    const trustedPublisher=file(base,publisher);
    const proofPath='.github/scripts/runtime-plan-admission.mjs';
    const trustedProof=file(base,proofPath);
    if (!trustedPublisher || !readBlob(trustedPublisher.sha)?.equals(executingPublisher)
        || !trustedProof || !readBlob(trustedProof.sha)?.equals(readFileSync(new URL('./runtime-plan-admission.mjs',import.meta.url)))) return false;
    const preview='tests/admin_updates_ui_test.php';
    // The audited fixture writes its optional cache output only with the explicit --preview argument.
    const manualPreview=file(base,preview)?.sha==='bd7c1602bf53054fda6c607e5aefc788384ea1b6'
        && file(candidate,preview)?.sha===file(base,preview).sha;
    return changed.every(path=>{
        const before=file(base,path),after=file(candidate,path);
        if (!before || !after) return false;
        if (protectedChanges.includes(path)) {
            const oldBytes=readBlob(before.sha),newBytes=readBlob(after.sha);
            return oldBytes && newBytes && equivalentQualificationTool(path,oldBytes,newBytes,manualPreview);
        }
        // Ordinary regression sources retain their independent native owners.
        return /^tests\/(?:[a-z0-9_]+_test\.php|support\/[a-z0-9_]+\.(?:php|js))$/.test(path);
    });
}

/** Admit new declarative domain roots without changing existing routing or qualification code.
 * @param {Buffer|null} before Original regular-file runtime root declarations.
 * @param {Buffer|null} after Candidate regular-file declarations.
 * @returns {boolean} Whether the only change appends a single new domain module with literal Gallery function roots.
 */
export function addsRuntimeDomainRoot(before,after) {
    if (!before || !after) return false;
    const base=before.toString('latin1'),candidate=after.toString('latin1');
    const envelope="declare(strict_types=1);\n\nreturn [\n    'modules' => [\n";
    const start=base.indexOf(envelope);
    if (start<0 || !/^<\?php\n\n\/\*(?:(?!\*\/)[\s\S])*\*\/\n\n$/.test(base.slice(0,start))) return false;
    const boundary=/^    \],\n(?:    \/\/[^\n]*\n)*    'handler_modules' => \[\n/m.exec(base);
    if (!boundary || boundary.index<=start) return false;
    const offset=boundary.index;
    const addedLength=candidate.length-base.length;
    if (addedLength<=0 || candidate.slice(0,offset)!==base.slice(0,offset)
        || candidate.slice(offset+addedLength)!==base.slice(offset)) return false;
    const addition=candidate.slice(offset,offset+addedLength);
    const module=/^        '(domain-[a-z][a-z0-9]*(?:-[a-z0-9]+)*)' => \[\n(?:            'Gallery(?:\\\\[A-Za-z_][A-Za-z0-9_]*){2,}',\n)+        \],\n$/.exec(addition);
    return module!==null && !base.includes(module[1]);
}

/** Immutable evidence used to validate and, when possible, prove protected policy equivalence.
 * @typedef {{changes:Array<{path:string,base_sha256:string|null,candidate_sha256:string|null}>,source_blobs:Record<string,string|null>,equivalent:function(string):boolean,adds_domain_root:function(string):boolean}} RuntimePlanPolicyEvidence
 */

/** Admit a structural observation after the publisher authenticates the report and policy inputs.
 * @param {{status:string,problems:string[]}} report Verified comparison under the frozen develop policy.
 * @param {Array<{path:string,base_sha256:string|null,candidate_sha256:string|null}>} policyChanges Changed protected inputs independently read from provider trees.
 * @param {boolean} [addsDomainRoot=false] Independently proved additive domain-root declaration under the installed publisher.
 * @returns {boolean} Whether existing owner dispatch and exact qualification suffice for the structural observation.
 */
export function isAutomaticRuntimePlanAdmission(report,policyChanges,addsDomainRoot=false) {
    if (report.problems.length!==0) return false;
    if (policyChanges.length===0) return report.status==='REVIEW_REQUIRED';
    return ['PASS','INFORMATIONAL','REVIEW_REQUIRED'].includes(report.status)
        && policyChanges.length===1 && policyChanges[0].path==='scripts/runtime_module_roots.php' && addsDomainRoot;
}

/** Independently derive exact changed protected policy blobs from immutable provider trees.
 * @param {string} repository Exact owner/repository.
 * @param {string} base Frozen develop commit P.
 * @param {string} candidate Exact prepared commit A.
 * @param {GithubApi} call Authenticated read-only provider adapter.
 * @returns {RuntimePlanPolicyEvidence} Policy blobs and a lazy immutable-tree comparison.
 */
function runtimePlanPolicyChanges(repository,base,candidate,call) {
    const readTree=sha=>{
        const commit=call(`repos/${repository}/commits/${sha}`);
        const treeSha=commit?.commit?.tree?.sha;
        if (!/^[a-f0-9]{40}$/.test(treeSha ?? '')) throw new Error('BLOCKED runtime-plan policy commit tree is unavailable.');
        const tree=call(`repos/${repository}/git/trees/${treeSha}?recursive=1`);
        if (tree?.sha!==treeSha || tree.truncated!==false || !Array.isArray(tree.tree)) {
            throw new Error('BLOCKED runtime-plan policy tree is incomplete.');
        }
        const files=new Map();
        for (const entry of tree.tree) {
            if (![...RUNTIME_PLAN_POLICY_PATHS,'app/runtime/modules.php','scripts/runtime_plan_baseline.json',
                '.github/scripts/develop-integration.mjs']
                .includes(entry?.path)) continue;
            if (entry.type!=='blob' || entry.mode!=='100644' || !/^[a-f0-9]{40}$/.test(entry.sha ?? '')
                || files.has(entry.path)) throw new Error('BLOCKED runtime-plan policy tree contains malformed or duplicate files.');
            files.set(entry.path,entry.sha);
        }
        return {files,entries:tree.tree};
    };
    const readBlob=blob=>{
        if (!blob) return null;
        const value=call(`repos/${repository}/git/blobs/${blob}`);
        if (value?.sha!==blob || value.encoding!=='base64' || typeof value.content!=='string'
            || !Number.isSafeInteger(value.size) || value.size<0 || value.size>RUNTIME_PLAN_POLICY_BLOB_MAX_BYTES) {
            throw new Error('BLOCKED runtime-plan policy blob is unavailable or oversized.');
        }
        const bytes=Buffer.from(value.content.replace(/\s/g,''),'base64');
        if (bytes.length!==value.size) throw new Error('BLOCKED runtime-plan policy blob is truncated.');
        return bytes;
    };
    const readDigest=blob=>blob ? sha256Evidence(readBlob(blob)) : null;
    const baseTree=readTree(base),candidateTree=readTree(candidate);
    const before=baseTree.files,after=candidateTree.files,changes=[];
    for (const path of RUNTIME_PLAN_POLICY_PATHS) {
        const oldBlob=before.get(path)??null,newBlob=after.get(path)??null;
        if (oldBlob!==newBlob) changes.push({path,base_sha256:readDigest(oldBlob),candidate_sha256:readDigest(newBlob)});
    }
    const equivalent=authority=>proveQualificationEquivalence(
        baseTree.entries,candidateTree.entries,
        ()=>authority===candidate ? candidateTree.entries : readTree(authority).entries,
        changes.map(change=>change.path),readBlob,readFileSync(new URL(import.meta.url)),
    );
    const rootPolicy='scripts/runtime_module_roots.php';
    const publisher='.github/scripts/develop-integration.mjs';
    const addsDomainRoot=authority=>changes.length===1 && changes[0].path===rootPolicy
        && !changedQualificationPaths(baseTree.entries,candidateTree.entries).some(path=>
            path!==rootPolicy && (path.startsWith('.github/') || path.startsWith('scripts/')))
        && readBlob(before.get(publisher))?.equals(readFileSync(new URL(import.meta.url)))
        && addsRuntimeDomainRoot(readBlob(before.get(rootPolicy)),readBlob(after.get(rootPolicy)))
        && (authority===candidate || !changedQualificationPaths(baseTree.entries,readTree(authority).entries)
            .some(path=>path!==rootPolicy && (path.startsWith('.github/') || path.startsWith('scripts/'))));
    return {changes,equivalent,adds_domain_root:addsDomainRoot,source_blobs:{
        base_plan:before.get('app/runtime/modules.php')??null,
        candidate_plan:after.get('app/runtime/modules.php')??null,
        base_baseline:before.get('scripts/runtime_plan_baseline.json')??null,
        candidate_baseline:after.get('scripts/runtime_plan_baseline.json')??null,
        base_admission_helper:before.get('.github/scripts/runtime-plan-admission.mjs')??null,
        candidate_admission_helper:after.get('.github/scripts/runtime-plan-admission.mjs')??null,
    }};
}

/** Read the bounded commit-status history because the combined-status API omits creator identity.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Exact owner/repository.
 * @param {string} candidate Exact commit SHA.
 * @returns {Record<string,unknown>[]} All status rows within the bounded provider history.
 * @throws {Error} Rejects malformed, duplicate or unbounded provider history.
 */
function commitStatusHistory(call,repository,candidate) {
    const rows=[],ids=new Set();
    for (let page=1;page<=20;page++) {
        const response=call(`repos/${repository}/commits/${candidate}/statuses?per_page=100&page=${page}`);
        if (!Array.isArray(response)) throw new Error('BLOCKED commit status history is unavailable.');
        for (const row of response) {
            if (!Number.isSafeInteger(row?.id) || ids.has(row.id)) throw new Error('BLOCKED commit status history is duplicate or unidentified.');
            ids.add(row.id);rows.push(row);
        }
        if (response.length<100) return rows;
    }
    throw new Error('BLOCKED commit status history exceeds the bounded page limit.');
}

/** Prove the selected source is exactly one commit above develop and candidate is generated-only.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Owner/repository.
 * @param {string} sourceSha Selected one-commit source S, or final A after automatic squash and fresh BASIC.
 * @param {string} candidateSha Prepared candidate A.
 * @param {string} developSha Observed develop P.
 * @param {boolean} recovery Whether the source is already the exact protected develop candidate; its own authority is then retained.
 * @param {boolean} [authorityUpdate=false] Require inherited scanners while allowing the reviewed evaluator transition.
 * @param {boolean} [featureQualification=false] Use independent main-owned BASIC instead of requiring candidate evaluator identity.
 * @returns {{tree:string}} Candidate tree SHA.
 */
function verifyAncestry(call,repository,sourceSha,candidateSha,developSha,recovery=false,authorityUpdate=false,featureQualification=false) {
    const source=call('repos/'+repository+'/commits/'+sourceSha);
    if (source?.sha!==sourceSha || source.commit?.tree?.sha===undefined
        || source.parents?.length!==1 || source.parents[0]?.sha!==developSha) {
        throw new Error('BLOCKED source S must have develop P as its sole parent.');
    }
    const base=call('repos/'+repository+'/commits/'+developSha);
    if (base?.sha!==developSha || typeof base.commit?.tree?.sha!=='string') throw new Error('BLOCKED develop P tree is unavailable.');
    if (authorityUpdate) {
        const sourceTree=completeTree(call,repository,source.commit.tree.sha);
        const baseTree=completeTree(call,repository,base.commit.tree.sha);
        requireAuthorityUpdateSourcePaths(sourceTree,baseTree);
    }
    // Recovery trusts only the exact already-protected candidate, not a new feature's authority edits.
    if (!featureQualification) requireInheritedBasicAuthority(call,repository,source.commit.tree.sha,recovery ? source.commit.tree.sha : base.commit.tree.sha,authorityUpdate);
    if (candidateSha!==sourceSha) {
        const candidate=call('repos/'+repository+'/commits/'+candidateSha);
        if (candidate?.sha!==candidateSha || candidate.parents?.length!==1 || candidate.parents[0]?.sha!==sourceSha) {
            throw new Error('BLOCKED prepared A must be S or one generated-only child of S.');
        }
        const before=completeTree(call,repository,source.commit.tree.sha),after=completeTree(call,repository,candidate.commit.tree.sha);
        const changed=[];
        for (const path of new Set([...before.keys(),...after.keys()])) if (before.get(path)!==after.get(path)) changed.push(path);
        if (changed.length<1 || changed.length>3 || changed.some(path=>!['app/runtime/modules.php',
            'app/production-files.json','app/core-manifest.json'].includes(path))) {
            throw new Error('BLOCKED generated candidate diff contains missing or non-allowlisted paths.');
        }
    }
    const candidate=call('repos/'+repository+'/commits/'+candidateSha);
    if (candidate?.sha!==candidateSha || typeof candidate.commit?.tree?.sha!=='string') {
        throw new Error('BLOCKED candidate commit tree is unavailable.');
    }
    return {tree:candidate.commit.tree.sha};
}

/** Reject every stage-2 source delta outside the exact sealed evaluator and manifest blobs.
 * @param {Map<string,string>} source Complete leaf path identities for S, including mode, object type and SHA.
 * @param {Map<string,string>} base Complete leaf path identities for protected develop P.
 * @returns {void} Returns only when every changed path is an approved regular-file blob with its sealed identity.
 */
export function requireAuthorityUpdateSourcePaths(source,base) {
    if (!(source instanceof Map) || !(base instanceof Map)) throw new Error('BLOCKED complete authority-update source trees are required.');
    const allowed=new Map([...AUTHORITY_UPDATE_PATHS,...AUTHORITY_UPDATE_GENERATED]);
    for (const path of new Set([...source.keys(),...base.keys()])) {
        if (source.get(path)===base.get(path)) continue;
        if (!allowed.has(path) || !base.has(path) || source.get(path)!=='100644:blob:'+allowed.get(path)) {
            throw new Error('BLOCKED authority-update source changes a path outside its exact sealed evaluator and manifest blobs: '+path);
        }
    }
}

/** Resolve exact native check runs without accepting duplicate or hidden red owners.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Owner/repository.
 * @param {string} sha Exact commit whose checks are required.
 * @param {string} prefix Required current-workflow job prefix.
 * @param {string} externalId Exact check-run external ID.
 * @param {boolean} [allowPendingVisibility=false] Admit an empty result during bounded publisher reconciliation.
 * @returns {VerifiedCheckRun|null} Exact unique successful check run or a pending empty result when explicitly permitted.
 */
function exactCheck(call,repository,sha,prefix,externalId,allowPendingVisibility=false) {
    const checks=completeRows(call,'repos/'+repository+'/commits/'+sha+'/check-runs?filter=all','check_runs');
    const matches=checks.filter(check=>check.name===prefix && check.external_id===externalId);
    if (matches.length===0 && allowPendingVisibility) return null;
    if (matches.length!==1) throw new Error('BLOCKED exact required check is missing or duplicated.');
    const check=/** @type {VerifiedCheckRun} */ (matches[0]);
    if (!Number.isSafeInteger(check.id) || check.id<1 || check.head_sha!==sha
        || check.status!=='completed' || check.conclusion!=='success'
        || check.app?.id!==15368) throw new Error('BLOCKED required check is not a successful GitHub Actions check on the exact SHA.');
    return check;
}

/** Reconcile one provider write through bounded read-only requests.
 * @template T
 * @param {function():T|null} read Independent reader returning null while the expected record is not visible.
 * @param {function(number):void|null} pause Delay between visibility reads in milliseconds, or null for a single read.
 * @param {string} description Operator-facing identity of the expected record.
 * @param {Error|null} writeError Error from an unconfirmed or explicitly refused write.
 * @returns {T} The independently authenticated record.
 * @throws {Error} Rejects conflicting metadata, a definitive provider refusal or an exhausted visibility window.
 */
function readPublishedRecord(read,pause,description,writeError) {
    let lastError=writeError;
    const attempts=pause===null ? 1 : REQUIRED_CHECK_PROPAGATION_ATTEMPTS;
    for (let attempt=1;attempt<=attempts;attempt++) {
        let observed=null;
        try { observed=read(); }
        catch (error) {
            if (!(error instanceof Error) || !/HTTP (?:429|5\d\d)|timed out|ETIMEDOUT|ECONNRESET|fetch failed/i.test(error.message)) throw error;
            lastError=error;
        }
        if (observed) return observed;
        if (writeError instanceof Error && /HTTP (?:400|401|403|404|409|422)/i.test(writeError.message)) throw writeError;
        if (attempt<attempts) pause(REQUIRED_CHECK_PROPAGATION_DELAY_MS);
    }
    throw new Error('BLOCKED '+description+' did not become visible after creation.',{cause:lastError});
}

/** Create one integration check and wait for its unique exact record to become visible.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Exact owner/repository.
 * @param {string} sha Exact candidate commit.
 * @param {string} name Exact required check name.
 * @param {string} externalId Exact publisher run, attempt and candidate identity.
 * @param {string} summary Authenticated factual check summary.
 * @param {function(number):void} [pause=pauseRequiredCheckPropagation] Bounded delay between read-only reconciliation requests.
 * @returns {VerifiedCheckRun} One exact successful Actions check run.
 * @throws {Error} Rejects an ambiguous or unsuccessful write and never replays POST.
 */
function publishIntegrationCheck(call,repository,sha,name,externalId,summary,pause=pauseRequiredCheckPropagation) {
    const path=`repos/${repository}/check-runs`;
    const existing=exactCheck(call,repository,sha,name,externalId,true);
    if (existing) return existing;
    let created=null,writeError=null;
    try {
        created=call(path,'POST',{name,head_sha:sha,external_id:externalId,status:'completed',conclusion:'success',
            output:{title:name,summary}});
    } catch (error) { writeError=error; }
    // GitHub can acknowledge the write before the commit's check listing exposes it.
    // Reconcile the exact external ID using reads only, including after a lost reply.
    return readPublishedRecord(()=>{
        const observed=exactCheck(call,repository,sha,name,externalId,true);
        if (observed && Number.isSafeInteger(created?.id) && observed.id!==created.id) {
            throw new Error('BLOCKED required check identity differs from the acknowledged creation: '+name);
        }
        return observed;
    },pause,'required check '+name,writeError);
}

/** Validate exact-S BASIC check identity and the suite owned by its native run.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Owner/repository.
 * @param {string} branch Exact selected source branch.
 * @param {string} sourceSha Exact source S.
 * @param {string|number} runId Selected candidate-preparation workflow run ID.
 * @param {string|number} attempt Selected latest workflow attempt.
 * @returns {VerifiedCheckRun} Verified exact successful BASIC check run.
 */
function validateBasicEvidence(call,repository,branch,sourceSha,runId,attempt) {
    const run=call('repos/'+repository+'/actions/runs/'+String(runId));
    if (String(run?.id)!==String(runId) || run?.path!==PREPARATION_PATH || run?.head_branch!==branch
        || run?.head_sha!==sourceSha || !['push','workflow_dispatch'].includes(run?.event)
        || run?.status!=='completed' || run?.conclusion!=='success' || String(run?.run_attempt)!==String(attempt)) {
        throw new Error('BLOCKED BASIC run is not the latest completed successful candidate-preparation attempt for S.');
    }
    const basic=exactCheck(call,repository,sourceSha,'Basic source qualification',
        'basic:'+String(runId)+':'+String(attempt)+':'+sourceSha);
    const suite=call('repos/'+repository+'/check-suites/'+basic.check_suite?.id);
    if (!Number.isSafeInteger(run.check_suite_id) || run.check_suite_id<1
        || !Number.isSafeInteger(basic.check_suite?.id) || basic.check_suite.id<1
        || suite?.id!==basic.check_suite?.id) {
        throw new Error('BLOCKED BASIC native or custom check suite identity is unavailable.');
    }
    // GitHub can attach the REST-created check to an earlier suite for the same
    // SHA and App. Validate that suite's identity metadata, but its aggregate
    // result belongs to unrelated jobs and is not BASIC execution evidence.
    const nativeSuite=run.check_suite_id===suite.id ? suite
        : call('repos/'+repository+'/check-suites/'+run.check_suite_id);
    if (!validIntegrationBranch(suite?.head_branch) || suite?.head_sha!==sourceSha || suite?.app?.id!==15368
        || nativeSuite?.id!==run.check_suite_id || nativeSuite?.head_branch!==branch
        || nativeSuite?.head_sha!==sourceSha || nativeSuite?.status!=='completed'
        || nativeSuite?.conclusion!=='success' || nativeSuite?.app?.id!==15368) {
        throw new Error('BLOCKED BASIC native or custom check suite differs from the selected branch and source SHA.');
    }
    const jobs=completeRows(call,'repos/'+repository+'/actions/runs/'+String(runId)
        +'/attempts/'+String(attempt)+'/jobs','jobs');
    const owners=jobs.filter(job=>job.name==='Basic source checks' && job.run_id===Number(runId)
        && job.run_attempt===Number(attempt) && job.workflow_name==='Basic source checks');
    if (owners.length!==1 || owners[0].status!=='completed' || owners[0].conclusion!=='success') {
        throw new Error('BLOCKED native BASIC source job is missing, duplicated or unsuccessful.');
    }
    // A REST-created check can land on a different eligible branch's suite for
    // this SHA. That association carries no authority: bind the publication to
    // the selected native job and its successful live-ref and publication steps.
    if (suite.head_branch!==branch) {
        const steps=owners[0].steps;
        for (const name of ['Reject superseded BASIC source evidence','Publish BASIC source identity without a FULL context']) {
            const matching=Array.isArray(steps) ? steps.filter(step=>step.name===name) : [];
            if (matching.length!==1 || matching[0].conclusion!=='success') {
                throw new Error('BLOCKED cross-branch BASIC association lacks exact native evidence for '+name+'.');
            }
        }
        const liveSource=call('repos/'+repository+'/git/ref/heads/'+encodedBranch(branch));
        if (liveSource?.object?.sha!==sourceSha) {
            throw new Error('BLOCKED cross-branch BASIC association has a moved source ref.');
        }
    }
    return basic;
}

/** Authenticate a protected-develop publisher through its prior successful main-owned installation.
 * @param {WorkflowContext} context Actual server-bound current workflow context.
 * @param {string} repository Exact owner/repository identity.
 * @param {GithubApi} call Authenticated independent provider reader.
 * @returns {ReturnType<typeof loadIntegrationQualification>|null} Original authenticated anchor, or null for ordinary main publication.
 */
function requireAuthorityUpdateInstallation(context,repository,call) {
    if (context.authorityUpdate!==undefined && typeof context.authorityUpdate!=='boolean') {
        throw new Error('BLOCKED CI authority installation mode must be boolean.');
    }
    if (!context.authorityUpdate) return null;
    const owner=repository.split('/')[0];
    const run=call(`repos/${repository}/actions/runs/${context.runId}`);
    const develop=call(`repos/${repository}/git/ref/heads/develop`);
    const permission=call(`repos/${repository}/collaborators/${encodeURIComponent(owner)}/permission`);
    if (context.ref!=='refs/heads/develop' || run?.head_branch!=='develop' || run.head_sha!==context.headSha
        || develop?.object?.sha!==context.headSha || run.actor?.login?.toLowerCase()!==owner.toLowerCase()
        || run.triggering_actor?.login?.toLowerCase()!==owner.toLowerCase()
        || !['admin','maintain'].includes(permission?.permission)) {
        throw new Error('BLOCKED CI authority update requires owner dispatch from the unchanged protected develop installation.');
    }
    requireOwnerRuleset(call,repository,'develop','Reviewed main-to-develop release reconciliation','Complete required CI matrix');
    const anchor=loadIntegrationQualification(repository,context.headSha,{api:path=>call(path)});
    if (Object.hasOwn(anchor.evidence.payload,'authority_update') || anchor.identity.candidate_sha!==context.headSha) {
        throw new Error('BLOCKED CI authority installation must terminate at one main-owned integration anchor.');
    }
    requireCurrentWorkflowOwners(repository,context.headSha,path=>call(path));
    requireAuthorityUpdateSource(repository,call);
    return anchor;
}

/** Authenticate the exact successful maintenance FULL that owns the sealed evaluator input map.
 * @param {string} repository Exact configured repository identity.
 * @param {GithubApi} call Independent GitHub provider reader.
 * @returns {void} Returns only for complete retained exact-source qualification and its immutable evaluator blobs.
 */
export function requireAuthorityUpdateSource(repository,call) {
    if (repository!=='klusik/PHP_gallery') throw new Error('BLOCKED evaluator transition belongs to its original repository only.');
    const selected=AUTHORITY_UPDATE_SOURCE;
    const source=call(`repos/${repository}/commits/${selected.source}`);
    const run=call(`repos/${repository}/actions/runs/${selected.run}/attempts/${selected.attempt}`);
    if (source?.sha!==selected.source || source.commit?.tree?.sha!==selected.tree
        || run?.id!==Number(selected.run) || run.run_attempt!==selected.attempt || run.head_sha!==selected.source
        || run.path!==PREPARATION_PATH || run.event!=='workflow_dispatch' || run.head_branch!==selected.branch
        || run.status!=='completed' || run.conclusion!=='success'
        || run.actor?.login?.toLowerCase()!==repository.split('/')[0].toLowerCase()) {
        throw new Error('BLOCKED sealed evaluator source qualification is missing or inconsistent.');
    }
    const tree=completeTree(call,repository,selected.tree);
    for (const [path,blob] of AUTHORITY_UPDATE_PATHS) {
        if (tree.get(path)!=='100644:blob:'+blob) throw new Error('BLOCKED sealed evaluator blob differs from its qualified source.');
    }
    for (const [path,blob] of AUTHORITY_UPDATE_GENERATED) {
        if (tree.get(path)!=='100644:blob:'+blob) throw new Error('BLOCKED generated companion differs from its qualified source tree.');
    }
    const jobs=completeRows(call,`repos/${repository}/actions/runs/${selected.run}/attempts/${selected.attempt}/jobs`,'jobs');
    for (const name of fullMatrixOwners(3).map(label=>'Full CI for the published prepared SHA / '+label)) {
        const matches=jobs.filter(job=>job.name===name && job.run_id===Number(selected.run) && job.run_attempt===selected.attempt);
        if (matches.length!==1 || matches[0].status!=='completed' || matches[0].conclusion!=='success') {
            throw new Error('BLOCKED sealed evaluator source has a missing or unsuccessful native FULL owner: '+name);
        }
    }
    exactCheck(call,repository,selected.source,'Candidate qualification',
        `candidate:${selected.run}:${selected.attempt}:${selected.source}`);
}

/** Validate inherited central BASIC evidence transported by the current trusted preparation job.
 * @param {import('./trusted-basic.mjs').TrustedBasicEvidence} report Decoded provider-authenticated independent BASIC record.
 * @param {IntegrationRequest|{sourceSha:string,expectedDevelopSha:string}} request Exact source and protected-base identities.
 * @param {WorkflowContext} context Current independently anchored publisher identity.
 * @param {string} tree Original source tree qualified by inherited BASIC.
 * @returns {import('./trusted-basic.mjs').TrustedBasicEvidence} Complete accepted record; unknown, missing or mismatched evidence throws.
 */
export function requireTrustedBasicEvidence(report,request,context,tree) {
    const fields=['schema_version','authority_sha','source_sha','source_tree','comparison_base','profile','suites',
        'successful','report_sha256','root_binding'].sort();
    if (!report || JSON.stringify(Object.keys(report).sort())!==JSON.stringify(fields)
        || report.schema_version!==1 || report.authority_sha!==context.headSha
        || report.source_sha!==request.sourceSha || report.source_tree!==tree
        || report.comparison_base!==request.expectedDevelopSha || !context.featureQualification && report.authority_sha!==request.expectedDevelopSha
        || report.profile!=='basic' || report.successful!==true
        || JSON.stringify(report.suites)!==JSON.stringify(['php-lint','js-lint','source-documentation-changed'])
        || !/^sha256:[a-f0-9]{64}$/.test(report.report_sha256 ?? '')
        || report.root_binding!=='trusted-evaluator-candidate-root-v1') {
        throw new Error('BLOCKED inherited BASIC authority evidence is missing or inconsistent.');
    }
    return report;
}

/** Reload the current attempt's authenticated preparation archive before publishing protected evidence.
 * @param {IntegrationRequest|{sourceSha:string,expectedDevelopSha:string,basicArtifactId?:number,basicArtifactDigest?:string}} request Exact source and independent BASIC provider artifact identities.
 * @param {WorkflowContext} context Independently installed publisher identity.
 * @param {GithubApi} call Authenticated GitHub provider reader.
 * @returns {import('./trusted-basic.mjs').TrustedBasicEvidence & {artifact_id:number,artifact_sha256:string}} Independently successful BASIC report and provider archive bound to source S.
 */
function loadTrustedBasicEvidence(request,context,call) {
    const transport=readCoverageArtifact(context.repository,request.basicArtifactId,String(context.runId),request.basicArtifactDigest,
        'develop-integration-inherited-basic',['trusted-basic.json','trusted-basic.json.report.json',
            'runtime-plan-admission.json','runtime-plan-admission.json.report.json'],{api:path=>call(path)});
    const source=call(`repos/${context.repository}/commits/${request.sourceSha}`);
    const proof=JSON.parse(transport.entries.get('trusted-basic.json').toString('utf8'));
    const bytes=transport.entries.get('trusted-basic.json.report.json');
    const rebuilt=bindTrustedBasicReport(JSON.parse(bytes.toString('utf8')),
        {authority:context.headSha,source:request.sourceSha,tree:source.commit.tree.sha,base:request.expectedDevelopSha},bytes);
    if (JSON.stringify(proof)!==JSON.stringify(rebuilt)) throw new Error('BLOCKED inherited BASIC report bytes differ from retained proof.');
    requireTrustedBasicEvidence(proof,request,context,source.commit.tree.sha);
    const admissionRecord=JSON.parse(transport.entries.get('runtime-plan-admission.json').toString('utf8'));
    const comparatorBytes=transport.entries.get('runtime-plan-admission.json.report.json');
    const admission=verifyRuntimePlanAdmissionRecord(admissionRecord,comparatorBytes,
        {base_sha:request.expectedDevelopSha,candidate_sha:request.sourceSha});
    const baseline=call(`repos/${context.repository}/contents/scripts/runtime_plan_baseline.json?ref=${request.expectedDevelopSha}`);
    if (baseline?.type!=='file' || baseline.encoding!=='base64' || typeof baseline.content!=='string'
        || !Number.isSafeInteger(baseline.size) || baseline.size<1 || baseline.size>RUNTIME_PLAN_BASELINE_MAX_BYTES) {
        throw new Error('BLOCKED trusted runtime-plan historical baseline is unavailable from immutable P.');
    }
    const baselineBytes=Buffer.from(baseline.content.replace(/\s/g,''),'base64');
    if (baselineBytes.length!==baseline.size || sha256Evidence(baselineBytes)!==admission.baseline_sha256) {
        throw new Error('BLOCKED runtime-plan admission does not bind the exact historical baseline from P.');
    }
    const policyEvidence=runtimePlanPolicyChanges(context.repository,request.expectedDevelopSha,
        request.sourceSha,call);
    if (policyEvidence.source_blobs.base_baseline!==policyEvidence.source_blobs.candidate_baseline) {
        throw new Error('BLOCKED historical runtime-plan baseline differs between immutable P and A.');
    }
    const bootstrap=admissionRecord.comparator?.plan?.bootstrap==='legacy-identical-plan';
    if (bootstrap) {
        if (policyEvidence.source_blobs.base_plan!==policyEvidence.source_blobs.candidate_plan
            || policyEvidence.source_blobs.base_admission_helper!==null
            || policyEvidence.source_blobs.candidate_admission_helper===null
            || admission.status!=='PASS' || admission.review!==null) {
            throw new Error('BLOCKED legacy bootstrap lacks identical P/A plan and baseline or exact installed helper transition.');
        }
    } else if (JSON.stringify(admission.policy_changes)!==JSON.stringify(policyEvidence.changes)) {
        throw new Error('BLOCKED runtime-plan policy-change receipt differs from immutable P/A provider trees.');
    }
    if (admission.status==='REVIEW_REQUIRED' && context.stage==='publication' && !admission.review
        && !isAutomaticRuntimePlanAdmission(admissionRecord.comparator,policyEvidence.changes,
            policyEvidence.adds_domain_root(context.headSha))) {
        if (admissionRecord.comparator.status!=='PASS'
            || policyEvidence.source_blobs.base_plan===null
            || policyEvidence.source_blobs.base_plan!==policyEvidence.source_blobs.candidate_plan
            || !policyEvidence.equivalent(context.headSha)) {
            throw new Error('BLOCKED runtime-plan structural review is required before publication.');
        }
        process.stdout.write('Qualification equivalence verified from immutable trees for '
            + request.sourceSha + ' above ' + request.expectedDevelopSha
            + ' (' + admission.report_sha256 + ').\n');
    }
    return {...proof,runtime_plan_admission:admission,artifact_id:request.basicArtifactId,
        artifact_sha256:request.basicArtifactDigest};
}

/** Resolve source and BASIC, admitting WinApp against the published main baseline.
 * @param {string} branch User-selected feature branch name.
 * @param {WorkflowContext} context Current main-owned workflow identity.
 * @param {string} repository Configured owner/repository.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @returns {{branch:string,sourceSha:string,expectedDevelopSha:string,sourceBase:string,basicRunId:string,basicRunAttempt:string,reuseHosted:boolean,reuseBranch?:string,reuseBasic?:{artifactId:number,digest:string}}} Exact selected source and evidence inputs for preparation.
 * @param {boolean} recovery Whether to authenticate owner recovery of an already-qualified, unchanged develop head.
 */
export function selectDevelopIntegration(branch,context,repository,call,recovery=false) {
    if (typeof recovery!=='boolean') throw new Error('BLOCKED recovery mode must be boolean.');
    if (recovery && context?.authorityUpdate) throw new Error('BLOCKED CI authority update cannot be combined with recovery.');
    if (!validIntegrationBranch(branch) || context?.repository!==repository
        || context.workflowPath!==WORKFLOW_PATH || !trustedWorkflowRef(repository,context.workflowRef,context.authorityUpdate,context.featureQualification ? context.ref : '')
        || context.eventName!=='workflow_dispatch' || !trustedIntegrationRef(context)
        || !/^\d+$/.test(String(context.runId)) || !/^\d+$/.test(String(context.runAttempt))
        || !/^[a-f0-9]{40}$/.test(context.headSha)) throw new Error('BLOCKED source selection is outside the main-owned workflow context.');
    const active=call('repos/'+repository+'/actions/runs/'+String(context.runId));
    if (String(active?.id)!==String(context.runId) || active?.path!==WORKFLOW_PATH || active?.head_branch!==integrationBranch(context)
        || active?.head_sha!==context.headSha || active?.event!=='workflow_dispatch' || active?.status!=='in_progress'
        || String(active?.run_attempt)!==String(context.runAttempt)) throw new Error('BLOCKED source selection workflow run is not current and active.');
    requireAuthorityUpdateInstallation(context,repository,call);
    requireFeatureDispatch(context,active,call);
    const sourceSha=call('repos/'+repository+'/git/ref/heads/'+encodedBranch(branch))?.object?.sha;
    const observedDevelopSha=call('repos/'+repository+'/git/ref/heads/develop')?.object?.sha;
    if (recovery) requireRecoveryOwner(call,repository,active,sourceSha,observedDevelopSha);
    const candidate=call('repos/'+repository+'/commits/'+sourceSha);
    const expectedDevelopSha=recovery ? candidate?.parents?.[0]?.sha : observedDevelopSha;
    if (!/^[a-f0-9]{40}$/.test(sourceSha ?? '') || !/^[a-f0-9]{40}$/.test(expectedDevelopSha ?? '')) {
        throw new Error('BLOCKED selected source or develop ref is unavailable.');
    }
    const source=call('repos/'+repository+'/commits/'+sourceSha);
    if (source?.sha!==sourceSha || source.parents?.length!==1 || source.parents[0]?.sha!==expectedDevelopSha) {
        throw new Error('BLOCKED selected source S must be exactly one commit above current develop P.');
    }
    const base=call('repos/'+repository+'/commits/'+expectedDevelopSha);
    if (base?.sha!==expectedDevelopSha || typeof base.commit?.tree?.sha!=='string') throw new Error('BLOCKED current develop P tree is unavailable.');
    if (context.featureQualification) requireWinappVersion(call,repository,source.commit.tree.sha);
    if (context.authorityUpdate) requireAuthorityUpdateSourcePaths(
        completeTree(call,repository,source.commit.tree.sha),completeTree(call,repository,base.commit.tree.sha));
    if (!context.featureQualification) requireInheritedBasicAuthority(call,repository,source.commit.tree.sha,recovery ? source.commit.tree.sha : base.commit.tree.sha,context.authorityUpdate);
    const prior=context.qualifiedRun ? loadFeatureExecution(repository,String(context.qualifiedRun),
        {candidate:sourceSha,tree:source.commit.tree.sha,base:expectedDevelopSha},{api:path=>call(path)}) : null;
    if (prior) requireMatchingQualificationAuthority(prior.record,context.headSha,call);
    const reuseHosted=prior!==null && canReuseHostedQualification(prior.record,context.headSha,call,branch);
    let reuseBranch='';
    if (context.branchRun) {
        if (recovery || context.qualifiedRun || !context.featureQualification) {
            throw new Error('BLOCKED independent recovery requires a standard feature qualification.');
        }
        try {
            const partial=loadIndependentQualification(repository,context.branchRun,
                {candidate:sourceSha,tree:source.commit.tree.sha,base:expectedDevelopSha,branch,workflow:context.headSha},
                {api:path=>call(path)});
            if (partial.branch==='hosted'
                && call(`repos/${repository}/git/ref/heads/main`)?.object?.sha!==partial.hosted.inputs.main_sha) {
                throw new Error('BLOCKED hosted comparison scope changed.');
            }
            reuseBranch=partial.branch;
        } catch (error) {
            process.stdout.write('Independent qualification not reused. Running both branches. '+error.message+'\n');
        }
    }
    const runs=completeRows(call,'repos/'+repository+'/actions/workflows/candidate-preparation.yml/runs?branch='
        +encodeURIComponent(branch)+'&head_sha='+sourceSha,'workflow_runs');
    const exact=runs.filter(run=>run.head_branch===branch && run.head_sha===sourceSha
        && ['push','workflow_dispatch'].includes(run.event)).sort((left,right)=>Number(right.id)-Number(left.id));
    const latest=exact[0];
    if (!latest || !Number.isSafeInteger(latest.run_attempt) || latest.status!=='completed' || latest.conclusion!=='success') {
        throw new Error('BLOCKED selected source has no latest completed successful BASIC workflow run.');
    }
    validateBasicEvidence(call,repository,branch,sourceSha,latest.id,latest.run_attempt);
    if (recovery) requirePreviousFull(call,repository,sourceSha,latest);
    return {branch,sourceSha,expectedDevelopSha,sourceBase:expectedDevelopSha,
        basicRunId:String(latest.id),basicRunAttempt:String(latest.run_attempt),reuseHosted,
        ...(reuseBranch?{reuseBranch}:{}),
        ...(reuseHosted?{reuseBasic:{artifactId:prior.record.feature_qualification.basic.artifact_id,
            digest:prior.record.feature_qualification.basic.artifact_sha256}}:{})};
}

/** Check exact protected-workflow execution context and every required native matrix owner.
 * @param {IntegrationRequest} request Selected source and candidate identity.
 * @param {WorkflowContext} context Current GitHub Actions identity.
 * @param {string} repository Configured repository identity.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @returns {{plan:{branch:string,oldSha:string,newSha:string},record:IntegrationEvidenceRecord}} Validated plan and immutable evidence record.
 * @param {boolean} recovery Whether to validate fresh FULL evidence for existing develop without planning a ref change.
 */
export function validateDevelopIntegration(request,context,repository,call,recovery=false) {
    if (typeof recovery!=='boolean') throw new Error('BLOCKED recovery mode must be boolean.');
    if (recovery && context?.authorityUpdate) throw new Error('BLOCKED CI authority update cannot be combined with recovery.');
    if (!request || !validIntegrationBranch(request.branch)
        || ![request.sourceSha,request.candidateSha,request.expectedDevelopSha,request.sourceBase].every(value=>/^[a-f0-9]{40}$/.test(value))
        || request.sourceBase!==request.expectedDevelopSha || context?.repository!==repository
        || !/^\d+$/.test(String(request.basicRunId)) || !/^\d+$/.test(String(request.basicRunAttempt))
        || context.workflowPath!==WORKFLOW_PATH || !trustedWorkflowRef(repository,context.workflowRef,context.authorityUpdate,context.featureQualification ? context.ref : '')
        || context.eventName!=='workflow_dispatch' || !trustedIntegrationRef(context)
        || !/^[a-f0-9]{40}$/.test(context.headSha) || !/^\d+$/.test(String(context.runId))
        || !/^\d+$/.test(String(context.runAttempt))) throw new Error('BLOCKED untrusted integration workflow identity or request.');
    const runId=String(context.runId),attempt=String(context.runAttempt);
    const currentRun=call('repos/'+repository+'/actions/runs/'+runId);
    if (String(currentRun?.id)!==runId || currentRun?.path!==WORKFLOW_PATH || currentRun?.event!=='workflow_dispatch'
        || currentRun?.head_branch!==integrationBranch(context) || currentRun?.head_sha!==context.headSha
        || currentRun?.status!=='in_progress' || String(currentRun?.run_attempt)!==attempt) {
        throw new Error('BLOCKED current publisher is not the exact active main-owned workflow attempt.');
    }
    const anchor=requireAuthorityUpdateInstallation(context,repository,call);
    requireFeatureDispatch(context,currentRun,call);
    const inheritedBasic=anchor || context.featureQualification ? loadTrustedBasicEvidence(request,context,call) : null;
    if (recovery) {
        requireRecoveryOwner(call,repository,currentRun,request.sourceSha,request.candidateSha);
        if (request.sourceSha!==request.candidateSha) throw new Error('BLOCKED recovery cannot create a generated candidate child.');
    }
    const heads=readHeads(call,repository,request.branch,request.candidateSha,recovery ? request.candidateSha : request.expectedDevelopSha);
    const ancestry=verifyAncestry(call,repository,request.sourceSha,request.candidateSha,request.expectedDevelopSha,recovery,context.authorityUpdate,context.featureQualification);
    const basicRuns=completeRows(call,'repos/'+repository+'/actions/workflows/candidate-preparation.yml/runs?branch='
        +encodeURIComponent(request.branch)+'&head_sha='+request.sourceSha,'workflow_runs');
    const matchingBasicRuns=basicRuns.filter(run=>run.head_branch===request.branch && run.head_sha===request.sourceSha
        && ['push','workflow_dispatch'].includes(run.event));
    const newestBasicRun=matchingBasicRuns.sort((left,right)=>Number(right.id)-Number(left.id))[0];
    if (!newestBasicRun || String(newestBasicRun.id)!==String(request.basicRunId)) {
        throw new Error('BLOCKED BASIC evidence is not from the newest retained run for this branch and S.');
    }
    validateBasicEvidence(call,repository,request.branch,request.sourceSha,request.basicRunId,request.basicRunAttempt);
    if (recovery) requirePreviousFull(call,repository,request.sourceSha,newestBasicRun);
    if (context.featureQualification) return validateFeatureIntegration(request,context,call,ancestry.tree,inheritedBasic,heads.develop);
    const jobs=completeRows(call,'repos/'+repository+'/actions/runs/'+runId+'/attempts/'+attempt+'/jobs','jobs');
    const owners=[];
    const auxiliaryNames=['Select squashed source','Prepare integration artifacts','Publish prepared integration candidate',
        ...(context.authorityUpdate ? ['Inherited BASIC authority'] : [])];
    for (const name of FULL_OWNERS) {
        const matching=jobs.filter(job=>job.name==='Develop integration / '+name
            && job.run_id===Number(runId) && job.run_attempt===Number(attempt)
            && job.workflow_name==='Integrate into develop');
        if (matching.length!==1 || matching[0].status!=='completed' || matching[0].conclusion!=='success') {
            throw new Error('BLOCKED missing, duplicate or unsuccessful native full-matrix owner: '+name);
        }
        owners.push({id:matching[0].id,name:matching[0].name,status:matching[0].status,conclusion:matching[0].conclusion});
    }
    for (const name of auxiliaryNames) {
        const matches=jobs.filter(job=>job.name===name && job.run_id===Number(runId)
            && job.run_attempt===Number(attempt) && job.workflow_name==='Integrate into develop');
        if (matches.length!==1 || matches[0].status!=='completed' || matches[0].conclusion!=='success') {
            throw new Error('BLOCKED integration workflow auxiliary job is missing, duplicated or unsuccessful: '+name);
        }
    }
    const publisher=jobs.filter(job=>job.name==='Publish develop integration'
        && job.run_id===Number(runId) && job.run_attempt===Number(attempt)
        && job.workflow_name==='Integrate into develop');
    if (publisher.length!==1 || !['queued','in_progress'].includes(publisher[0].status)) {
        throw new Error('BLOCKED publisher must be the sole active job in the current integration run.');
    }
    const allowed=new Set([...FULL_OWNERS.map(name=>'Develop integration / '+name),...auxiliaryNames,
        'Publish develop integration','Develop integration / Authoritative release audit','Inherited BASIC authority',
        ...INTEGRATION_OPTIONAL_JOBS,
        ...advisoryMatrixOwners().map(name=>'Develop integration / '+name)]);
    if (jobs.some(job=>!allowed.has(job.name) || job.run_id!==Number(runId)
        || job.run_attempt!==Number(attempt) || job.workflow_name!=='Integrate into develop')
        || jobs.filter(job=>job.name==='Develop integration / Authoritative release audit').some(job=>
            job.status!=='completed' || job.conclusion!=='skipped')
        || INTEGRATION_OPTIONAL_JOBS.some(name=>{
            const optional=jobs.filter(job=>job.name===name);
            return optional.length>1 || optional.some(job=>job.status!=='completed' || job.conclusion!=='skipped');
        })
        || (!context.authorityUpdate && jobs.filter(job=>job.name==='Inherited BASIC authority').some(job=>
            job.status!=='completed' || job.conclusion!=='skipped'))) {
        throw new Error('BLOCKED unexpected integration job or release-only job outcome.');
    }
    const externalId='integration:'+runId+':'+attempt+':'+request.candidateSha;
    if (request.integrationCheckId!==undefined) exactCheck(call,repository,request.candidateSha,
        'Develop integration qualification',externalId);
    if (request.matrixCheckId!==undefined) exactCheck(call,repository,request.candidateSha,'Complete required CI matrix',externalId);
    const record={schema_version:1,repository,source_branch:request.branch,source_sha:request.sourceSha,
        candidate_sha:request.candidateSha,candidate_tree:ancestry.tree,expected_develop_sha:request.expectedDevelopSha,
        source_base:request.sourceBase,workflow_sha:context.headSha,workflow_path:WORKFLOW_PATH,
        run_id:runId,run_attempt:attempt,basic_profile:BASIC_PROFILE,native_owners:owners};
    if (recovery) Object.assign(record,{recovery_mode:'existing-develop',observed_develop_sha:heads.develop,ref_write:false});
    if (anchor) record.authority_update={anchor,inherited_basic:inheritedBasic};
    return {plan:{branch:'develop',oldSha:heads.develop,newSha:request.candidateSha},record};
}

/** Bind independent BASIC and a complete native execution to a separate main-owned publication attempt.
 * @param {IntegrationRequest} request Exact final candidate, base and optional sealed execution run.
 * @param {WorkflowContext} context Current main-owned workflow and execution/publication stage.
 * @param {GithubApi} call Independent GitHub provider reader.
 * @param {string} tree Complete final candidate input tree.
 * @param {import('./feature-qualification.mjs').FeatureBasic} basic Independently reproduced BASIC proof and archive identity.
 * @param {string} develop Observed protected develop lease.
 * @returns {{plan:{branch:string,oldSha:string,newSha:string},record:IntegrationEvidenceRecord}} Versioned feature qualification and guarded publication plan.
 */
function validateFeatureIntegration(request,context,call,tree,basic,develop) {
    if (context.authorityUpdate || request.sourceSha!==request.candidateSha) {
        throw new Error('BLOCKED feature qualification requires the final prepared source and ordinary main authority.');
    }
    const repository=context.repository,runId=String(context.runId),attempt=String(context.runAttempt);
    // Re-evaluate against current main when sealing/recovering publication. A
    // release during FULL cannot turn the earlier admission into stale proof.
    const winappVersion=requireWinappVersion(call,repository,tree);
    const jobs=completeRows(call,`repos/${repository}/actions/runs/${runId}/attempts/${attempt}/jobs`,'jobs');
    let execution={run_id:runId,run_attempt:attempt,workflow_sha:context.headSha};
    let owners=jobs.filter(job=>FULL_OWNERS.some(name=>job.name==='Develop integration / '+name))
        .map(job=>({id:job.id,name:job.name,status:job.status,conclusion:job.conclusion}));
    let runtimeProof=null;
    let prior=null,partial=null;
    if (request.qualifiedRun && request.branchRun) throw new Error('BLOCKED conflicting qualification recovery inputs.');
    if (request.qualifiedRun) {
        prior=loadFeatureExecution(repository,String(request.qualifiedRun),
            {candidate:request.candidateSha,tree,base:request.expectedDevelopSha},{api:path=>call(path)});
        requireMatchingQualificationAuthority(prior.record,context.headSha,call);
        execution=prior.record.feature_qualification.execution;owners=prior.record.native_owners;
    }
    if (request.branchRun) {
        if (!context.hostedEvidence) throw new Error('BLOCKED independent recovery needs the full hosted evidence contract.');
        partial=loadIndependentQualification(repository,request.branchRun,
            {candidate:request.candidateSha,tree,base:request.expectedDevelopSha,
                branch:request.branch,workflow:context.headSha},{api:path=>call(path)});
        if (partial.branch==='full') {
            execution=partial.execution;
            owners=partial.owners;
        } else if (partial.hosted.inputs.main_sha!==winappVersion.main_sha) {
            throw new Error('BLOCKED independent hosted comparison scope changed.');
        }
    }
    verifyFeatureOwners(repository,execution,owners,path=>call(path));
    const runtimeRequired=verifyFeatureBasic(basic,{authority:context.headSha,source:request.sourceSha,tree,
        base:request.expectedDevelopSha,run:runId},repository,{api:path=>call(path)});
    if (runtimeRequired) {
        runtimeProof=partial?.runtimeProof ?? prior?.record.feature_qualification.runtime_proof
            ?? loadFullOwnerRuntimeProof(repository,execution,
                {candidate:request.candidateSha,base:request.expectedDevelopSha},{api:path=>call(path)});
        if (runtimeProof.run_id!==execution.run_id || !Number.isSafeInteger(runtimeProof.artifact_id)
            || !/^sha256:[a-f0-9]{64}$/.test(runtimeProof.artifact_digest ?? '')) {
            throw new Error('BLOCKED runtime-route proof identity does not bind the exact FULL execution.');
        }
    } else if (prior && Object.hasOwn(prior.record.feature_qualification,'runtime_proof')) {
        throw new Error('BLOCKED historical execution has unexpected runtime-route proof schema.');
    }
    const auxiliary=['Select squashed source','Prepare integration artifacts','Publish prepared integration candidate',
        'Inherited BASIC authority',HOSTED_QUALIFICATION_JOB];
    if (context.stage!=='execution') auxiliary.push('Retain integration execution');
    for (const name of auxiliary) {
        const matches=jobs.filter(job=>job.name===name);
        if (matches.length!==1 || matches[0].run_id!==Number(runId) || matches[0].run_attempt!==Number(attempt)
            || matches[0].workflow_name!=='Integrate into develop' || matches[0].status!=='completed'
            || matches[0].conclusion!=='success') throw new Error('BLOCKED unsuccessful feature qualification stage: '+name);
    }
    const stage=context.stage==='execution'?'Retain integration execution':'Publish develop integration';
    const active=jobs.filter(job=>job.name===stage);
    if (active.length!==1 || !['queued','in_progress'].includes(active[0].status)) {
        throw new Error('BLOCKED feature qualification stage is not the current active native job.');
    }
    const allowed=new Set([...auxiliary,stage,'Publish develop integration','Retain integration execution',
        ...FULL_OWNERS.map(name=>'Develop integration / '+name),'Develop integration / Authoritative release audit',
        ...advisoryMatrixOwners().map(name=>'Develop integration / '+name)]);
    if (request.qualifiedRun || partial?.branch==='full') allowed.add('Develop integration');
    verifyFeatureJobInventory(jobs,allowed,Number(runId),Number(attempt));
    if (partial?.branch==='full') {
        const skipped=jobs.filter(job=>job.name==='Develop integration');
        if (skipped.length!==1 || skipped[0].status!=='completed' || skipped[0].conclusion!=='skipped'
            || skipped[0].run_id!==Number(runId) || skipped[0].run_attempt!==Number(attempt)
            || skipped[0].workflow_name!=='Integrate into develop'
            || jobs.some(job=>job.name.startsWith('Develop integration / '))) {
            throw new Error('BLOCKED current FULL work differs from the independent reuse decision.');
        }
    }
    let hosted=null;
    let branchRecovery=partial ? {branch:partial.branch,origin:partial.origin}
        : prior?.record.feature_qualification.branch_recovery;
    if (context.hostedEvidence) {
        const sealedReuse=prior!==null && canReuseHostedQualification(prior.record,context.headSha,call,request.branch);
        if (sealedReuse || partial?.branch==='hosted') {
            if (sealedReuse && basic.report_sha256!==prior.record.feature_qualification.basic.report_sha256) {
                throw new Error('BLOCKED resumed BASIC report differs from the original authenticated bytes.');
            }
            const basicJob=jobs.find(row=>row.name==='Inherited BASIC authority');
            const hostedJob=jobs.find(row=>row.name===HOSTED_QUALIFICATION_JOB);
            const expectedSteps=[
                ...HOSTED_QUALIFICATION_STEPS.map(name=>[hostedJob,name,'skipped']),
                ...((partial?.hosted ?? prior?.record.feature_qualification.hosted)?.inputs
                    ? [[hostedJob,'Retain hosted qualification inputs','skipped']] : []),
                [hostedJob,'Reuse authenticated hosted qualification','success'],
                ...(sealedReuse ? [
                    [basicJob,'Verify candidate and shared qualification contracts','skipped'],
                    [basicJob,'Evaluate source against trusted BASIC authority','skipped'],
                    [basicJob,'Restore authenticated independent BASIC','success'],
                ] : [
                    [basicJob,'Verify candidate and shared qualification contracts','success'],
                    [basicJob,'Evaluate source against trusted BASIC authority','success'],
                    [basicJob,'Restore authenticated independent BASIC','skipped'],
                ]),
            ];
            for (const [job,name,conclusion] of expectedSteps) {
                const steps=job.steps?.filter(step=>step.name===name);
                if (steps?.length!==1 || steps[0].status!=='completed' || steps[0].conclusion!==conclusion) {
                    throw new Error('BLOCKED resumed stage differs from the authenticated reuse decision: '+name);
                }
            }
            hosted=partial?.hosted ?? prior.record.feature_qualification.hosted;
        } else {
            const receipt=hostedQualificationReceipt(repository,{run_id:runId,run_attempt:attempt,
                workflow_sha:context.headSha},jobs,call);
            if (receipt.inputs && (receipt.inputs.candidate_sha!==request.candidateSha
                || receipt.inputs.base_sha!==request.expectedDevelopSha || receipt.inputs.tree_sha!==tree)) {
                throw new Error('BLOCKED fresh hosted qualification scope differs from candidate inputs.');
            }
            // A new hosted execution replaces any independently recovered hosted branch.
            if (branchRecovery?.branch==='hosted') branchRecovery=undefined;
            if (!prior || branchRecovery?.branch==='full') hosted=receipt;
        }
    }
    const record={schema_version:2,repository,source_branch:request.branch,source_sha:request.sourceSha,
        candidate_sha:request.candidateSha,candidate_tree:tree,expected_develop_sha:request.expectedDevelopSha,
        source_base:request.sourceBase,workflow_sha:context.headSha,workflow_path:WORKFLOW_PATH,
        run_id:runId,run_attempt:attempt,basic_profile:BASIC_PROFILE,native_owners:owners,
        feature_qualification:{schema_version:branchRecovery?2:1,input_tree:tree,basic,execution,
            ...(branchRecovery?{branch_recovery:branchRecovery}:{}),
            ...(runtimeProof?{runtime_proof:runtimeProof}:{}),...(hosted?{hosted}:{})},
        winapp_version:winappVersion};
    if (branchRecovery && context.stage==='publication') {
        const sealed=readFeatureExecutionArchive(repository,runId,{api:path=>call(path)});
        if (!isDeepStrictEqual(record,sealed.record)) {
            throw new Error('BLOCKED independent branch evidence differs from the current complete execution seal.');
        }
    }
    return {plan:{branch:'develop',oldSha:develop,newSha:request.candidateSha},record};
}

/** Require explicit repository-owner recovery of the exact already-protected source candidate.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Exact owner/repository.
 * @param {{actor?:{login?:string},triggering_actor?:{login?:string}}} run Current server-owned workflow actor and triggering actor identities.
 * @param {string} source Exact retained source branch candidate.
 * @param {string} develop Current protected develop candidate.
 * @returns {void} Throws for unauthorized dispatch or any source/develop divergence.
 */
function requireRecoveryOwner(call,repository,run,source,develop) {
    const owner=repository.split('/')[0];
    if (source!==develop || run.actor?.login?.toLowerCase()!==owner.toLowerCase()
        || run.triggering_actor?.login?.toLowerCase()!==owner.toLowerCase()) {
        throw new Error('BLOCKED recovery requires owner dispatch and source exactly equal to existing develop.');
    }
    const permission=call('repos/'+repository+'/collaborators/'+encodeURIComponent(owner)+'/permission');
    if (!['admin','maintain'].includes(permission?.permission)) throw new Error('BLOCKED recovery owner permission is unavailable.');
}

/** Authenticate all mandatory native owners of the newest exact-source maintenance FULL run.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {string} repository Exact owner/repository.
 * @param {string} candidate Existing protected candidate, also the original source event SHA.
 * @param {{id:number,run_attempt:number,head_branch:string}} retained Newest successful source workflow identity, independently reread by attempt.
 * @returns {void} Throws when the full source workflow, native owners or retained attempt is incomplete or red.
 */
function requirePreviousFull(call,repository,candidate,retained) {
    const run=call(`repos/${repository}/actions/runs/${retained.id}/attempts/${retained.run_attempt}`);
    if (run.id!==retained.id || run.run_attempt!==retained.run_attempt || run.head_sha!==candidate
        || run.head_branch!==retained.head_branch || run.path!=='.github/workflows/candidate-preparation.yml'
        || run.event!=='workflow_dispatch' || run.status!=='completed' || run.conclusion!=='success') {
        throw new Error('BLOCKED recovery needs the newest exact-candidate successful maintenance FULL attempt.');
    }
    const jobs=completeRows(call,`repos/${repository}/actions/runs/${run.id}/attempts/${run.run_attempt}/jobs`,'jobs');
    for (const name of [...FULL_OWNERS.map(label=>'Full CI for the published prepared SHA / '+label),
        'Basic source checks','Prepare source candidate at event SHA','Reject superseded qualification']) {
        const matches=jobs.filter(job=>job.name===name);
        if (matches.length!==1 || matches[0].run_id!==run.id || matches[0].run_attempt!==run.run_attempt
            || matches[0].status!=='completed' || matches[0].conclusion!=='success') {
            throw new Error('BLOCKED recovery maintenance FULL owner is missing, duplicate or red: '+name);
        }
    }
    for (const name of ['Candidate qualification','Complete required CI matrix']) {
        exactCheck(call,repository,candidate,name,`candidate:${run.id}:${run.run_attempt}:${candidate}`);
    }
}

/** Publish freshly qualified integration metadata for existing develop without writing any Git ref.
 * @param {IntegrationRequest} request Exact existing source candidate and recorded historical parent.
 * @param {WorkflowContext} context Current main-owned workflow identity.
 * @param {string} repository Exact owner/repository.
 * @param {GithubApi} call Authenticated GitHub API adapter permitting check metadata, never ref mutation.
 * @returns {{state:'existing_success',branch:string,sha:string,record:IntegrationEvidenceRecord}} Fresh exact-candidate checks and backward-compatible retained evidence.
 */
export function recoverDevelop(request,context,repository,call) {
    const checked=validateDevelopIntegration(request,context,repository,call,true);
    const externalId=`integration:${context.runId}:${context.runAttempt}:${request.candidateSha}`;
    const ids=[];
    for (const name of ['Develop integration qualification','Complete required CI matrix']) {
        readHeads(call,repository,request.branch,request.candidateSha,request.candidateSha);
        const check=publishIntegrationCheck(call,repository,request.candidateSha,name,externalId,
            'Owner recovery: existing develop independently qualified by fresh main-owned FULL; no Git ref was written.');
        ids.push(check.id);
    }
    readHeads(call,repository,request.branch,request.candidateSha,request.candidateSha);
    return {state:'existing_success',branch:'develop',sha:request.candidateSha,record:{...checked.record,check_run_id:ids[0],matrix_check_run_id:ids[1]}};
}

/** Wait for GitHub to propagate required publication metadata.
 * @param {number} milliseconds Delay between checks of the provider's publication state.
 * @returns {void} Resumes the synchronous publisher after the bounded delay.
 */
function pauseRequiredCheckPropagation(milliseconds) {
    console.warn('Waiting '+milliseconds+' ms for GitHub required-check propagation before revalidating publication.');
    Atomics.wait(new Int32Array(new SharedArrayBuffer(4)),0,0,milliseconds);
}

/** Publish the standard required status for independently verified exact-candidate qualification.
 * @param {string} repository Validated owner/repository identity.
 * @param {string} candidate Exact immutable qualified source or equivalent reviewed release-tree commit SHA.
 * @param {string} runId Actual verified integration workflow run ID.
 * @param {GithubApi} call Publisher's GitHub Actions provider with statuses:write.
 * @param {string} [description='All required native FULL owners verified for this exact commit.'] Factual verified qualification description; release synchronization identifies assembly instead of claiming new FULL execution.
 * @param {Array<string>} priorRunIds Exact earlier publisher run IDs authenticated by the sealed execution, or an empty array by default.
 * @param {function(number):void|null} [pause=null] Integration delay between status visibility reads; other callers keep their single read.
 * @returns {{id:number,targetUrl:string}} Confirmed Actions-created status identity and its bound original workflow URL; unavailable or altered creation throws.
 */
export function publishIntegrationStatus(repository,candidate,runId,call,description='All required native FULL owners verified for this exact commit.',priorRunIds=[],pause=null) {
    if (!/^[\w.-]+\/[\w.-]+$/.test(repository) || !/^[a-f0-9]{40}$/.test(candidate)
        || !/^[1-9]\d*$/.test(runId)) throw new Error('BLOCKED invalid integration status identity.');
    const targetUrl=`https://github.com/${repository}/actions/runs/${runId}`;
    // Dispatch check suites can be visible through Checks REST without entering the branch-rule rollup.
    // Publish the same real qualification through Commit Statuses; neither representation runs or replaces FULL.
    const path=`repos/${repository}/statuses/${candidate}`;
    const context='Complete required CI matrix';
    const combinedPath=`repos/${repository}/commits/${candidate}/status`;
    const current=()=>completeRows(call,combinedPath,'statuses').filter(status=>status.context===context);
    const authenticate=(status,target=targetUrl)=>Number.isSafeInteger(status?.id) && status.id>0
        && status.creator?.login==='github-actions[bot]' && status.state==='success'
        && status.context===context && status.target_url===target;
    // A previous attempt may have completed the POST before its runner lost
    // the reply. The rollup identifies the latest row; history authenticates
    // its creator, which the combined endpoint omits.
    const prior=current();
    if (prior.length) {
        const history=commitStatusHistory(call,repository,candidate);
        const priorHistory=history.filter(row=>row.id===prior[0].id);
        if (prior.length!==1 || priorHistory.length!==1) throw new Error('BLOCKED existing integration status is ambiguous or unauthenticated.');
        const existing={...prior[0],creator:priorHistory[0].creator};
        const allowedTargets=[targetUrl,...priorRunIds.map(id=>`https://github.com/${repository}/actions/runs/${id}`)];
        if (allowedTargets.some(target=>authenticate(existing,target) && authenticate(priorHistory[0],target))) {
            return {id:prior[0].id,targetUrl:existing.target_url};
        }
    }
    let created=null,postError=null;
    try {
        created=call(path,'POST',{state:'success',context,target_url:targetUrl,description});
    } catch (error) { postError=error; }
    // POST is never replayed. Whether its response arrived or not, accept only
    // a latest exact row backed by creator-authenticated status history.
    return readPublishedRecord(()=>{
        const after=current();
        if (after.length>1) throw new Error('BLOCKED integration status read-after-write is duplicated.');
        const observed=after[0];
        if (!observed || observed.id===prior[0]?.id) return null;
        if (observed.target_url!==targetUrl || (Number.isSafeInteger(created?.id) && observed.id!==created.id)) {
            throw new Error('BLOCKED integration status read-after-write has a different publisher or identity.');
        }
        const written=commitStatusHistory(call,repository,candidate).filter(row=>row.id===observed.id);
        if (written.length===0) return null;
        if (written.length!==1 || !authenticate(written[0]) || !authenticate({...observed,creator:written[0].creator})) {
            throw new Error('BLOCKED integration status read-after-write is altered or unauthenticated.');
        }
        return {id:observed.id,targetUrl:observed.target_url};
    },pause,'integration status',postError);
}

/** Require the original successful Actions commit status before each protected ref update.
 * @param {string} repository Exact owner/repository identity.
 * @param {string} candidate Exact qualified commit whose combined status is read.
 * @param {{id:number,targetUrl:string}} expected Original status ID and immutable workflow link.
 * @param {GithubApi} call Independently read current provider metadata.
 * @returns {void} Returns only for the unchanged unique latest Actions-created status ID, successful state and workflow URL; missing or altered status throws.
 */
export function requireIntegrationStatus(repository,candidate,expected,call) {
    const statuses=completeRows(call,`repos/${repository}/commits/${candidate}/status`,'statuses')
        .filter(status=>status.context==='Complete required CI matrix');
    const history=commitStatusHistory(call,repository,candidate).filter(status=>status.id===expected.id);
    // Combined Status omits creator; independently bind its immutable row to
    // the authenticated Commit Status history record.
    if (statuses.length!==1 || statuses[0].id!==expected.id || statuses[0].state!=='success'
        || statuses[0].target_url!==expected.targetUrl || history.length!==1
        || history[0].creator?.login!=='github-actions[bot]'
        || history[0].state!=='success' || history[0].context!=='Complete required CI matrix'
        || history[0].target_url!==expected.targetUrl) {
        throw new Error('BLOCKED integration commit status is missing, stale, failed or from another publisher.');
    }
}

/** Authenticate an existing status owner in the same sealed execution lineage.
 * @param {string} repository Exact owner/repository of the protected workflow.
 * @param {{candidate:string,tree:string,base:string}} selected Current immutable candidate, tree and base.
 * @param {{run_id:string,run_attempt:string,workflow_sha:string}} execution The already authenticated native FULL execution.
 * @param {string} targetUrl Immutable link attached to the existing status.
 * @param {GithubApi} call Read-only GitHub provider for seal and check evidence.
 * @param {typeof loadFeatureExecution} [readExecution=loadFeatureExecution] Authenticated retained seal adapter.
 * @returns {string} The earlier publisher whose exact status can be retained.
 */
export function authenticatePriorStatusRun(repository,selected,execution,targetUrl,call,readExecution=loadFeatureExecution) {
    const prefix=`https://github.com/${repository}/actions/runs/`;
    const owner=typeof targetUrl==='string' && targetUrl.startsWith(prefix) ? targetUrl.slice(prefix.length) : '';
    if (!/^[1-9]\d*$/.test(owner) || !execution) {
        throw new Error('BLOCKED prior required status has no authenticated publisher identity.');
    }
    const {record}=readExecution(repository,owner,selected,{api:path=>call(path)});
    const original=record.feature_qualification.execution;
    if (original.run_id!==execution.run_id || original.run_attempt!==execution.run_attempt
        || original.workflow_sha!==execution.workflow_sha) {
        throw new Error('BLOCKED prior publisher belongs to a different FULL execution.');
    }
    const identity=`integration:${owner}:${record.run_attempt}:${selected.candidate}`;
    exactCheck(call,repository,selected.candidate,'Develop integration qualification',identity);
    exactCheck(call,repository,selected.candidate,'Complete required CI matrix',identity);
    return owner;
}

/** Delete an integrated feature ref only from an authenticated exact publication record.
 * @param {IntegrationEvidenceRecord} record Retained record produced by the protected publisher for this exact source and candidate.
 * @param {WorkflowContext} context Current owner dispatched cleanup-only workflow identity.
 * @param {string} repository Exact owner/repository.
 * @param {GithubApi} call Authenticated GitHub API adapter with ref deletion permission.
 * @param {function(string,string):void} leasedDelete Atomic Git lease deletion adapter receiving the exact feature branch and candidate SHA.
 * @returns {{state:'cleanup_complete'|'cleanup_failed',branch:string,sha:string}} Machine-readable cleanup outcome; failed outcomes carry no authority to alter develop.
 * @throws {Error} Rejects an unauthenticated record, moved ref, invalid branch, or unconfirmed deletion.
 */
export function cleanupIntegratedBranch(record,context,repository,call,leasedDelete) {
    const branch=record?.source_branch,candidate=record?.candidate_sha;
    if (!record || record.schema_version!==2 || record.repository!==repository
        || !validIntegrationBranch(branch)
        || !/^[a-f0-9]{40}$/.test(candidate||'')
        || (record.observed_develop_sha!==undefined && record.observed_develop_sha!==candidate)
        || record.ref_write===false || !record.matrix_status_id
        || !/^[1-9]\d*$/.test(String(record.run_id)) || !/^[1-9]\d*$/.test(String(record.run_attempt))
        || context.repository!==repository || context.workflowPath!==WORKFLOW_PATH
        || context.eventName!=='workflow_dispatch' || context.ref!=='refs/heads/develop'
        || context.headSha!==candidate
        || ![WORKFLOW_PATH+'@refs/heads/develop',repository+'/'+WORKFLOW_PATH+'@refs/heads/develop'].includes(context.workflowRef)
        || !/^[a-f0-9]{40}$/.test(record.workflow_sha||'') || typeof leasedDelete!=='function') {
        throw new Error('BLOCKED cleanup requires the exact retained successful publication record and an exact lease delete adapter.');
    }
    const owner=repository.split('/')[0];
    if (context.runId===undefined || context.runAttempt===undefined) {
        throw new Error('BLOCKED cleanup workflow attempt identity is unavailable.');
    }
    const run=call(`repos/${repository}/actions/runs/${context.runId}/attempts/${context.runAttempt}`);
    if (run?.id!==Number(context.runId) || String(run?.run_attempt)!==String(context.runAttempt)
        || run?.head_sha!==candidate || run?.head_branch!=='develop' || run?.path!==WORKFLOW_PATH
        || run?.event!=='workflow_dispatch' || run?.status!=='in_progress') {
        throw new Error('BLOCKED cleanup must run in its exact active protected workflow attempt.');
    }
    if (run.actor?.login?.toLowerCase()!==owner.toLowerCase()
        || run.triggering_actor?.login?.toLowerCase()!==owner.toLowerCase()) {
        throw new Error('BLOCKED cleanup requires an explicit repository-owner dispatch.');
    }
    const permission=call(`repos/${repository}/collaborators/${encodeURIComponent(owner)}/permission`);
    if (!['admin','maintain'].includes(permission?.permission)) throw new Error('BLOCKED cleanup owner permission is unavailable.');
    const publicationRun=call(`repos/${repository}/actions/runs/${record.run_id}/attempts/${record.run_attempt}`);
    if (publicationRun?.id!==Number(record.run_id) || String(publicationRun?.run_attempt)!==String(record.run_attempt)
        || publicationRun?.head_sha!==record.workflow_sha || publicationRun?.path!==WORKFLOW_PATH
        || publicationRun?.status!=='completed' || publicationRun?.conclusion!=='success') {
        throw new Error('BLOCKED retained publication run is not the exact successful workflow attempt.');
    }
    const externalId=`integration:${record.run_id}:${record.run_attempt}:${candidate}`;
    const integration=exactCheck(call,repository,candidate,'Develop integration qualification',externalId);
    const matrix=exactCheck(call,repository,candidate,'Complete required CI matrix',externalId);
    const statusTarget=record.matrix_status_target_url
        || `https://github.com/${repository}/actions/runs/${record.run_id}`;
    if (statusTarget!==`https://github.com/${repository}/actions/runs/${record.run_id}`) {
        authenticatePriorStatusRun(repository,{candidate,tree:record.candidate_tree,base:record.expected_develop_sha},
            record.feature_qualification?.execution,statusTarget,call);
    }
    requireIntegrationStatus(repository,candidate,{id:record.matrix_status_id,
        targetUrl:statusTarget},call);
    if (!integration || !matrix) throw new Error('BLOCKED exact publication checks are unavailable.');
    if (call(`repos/${repository}/git/ref/heads/develop`)?.object?.sha!==candidate) {
        throw new Error('BLOCKED cleanup requires the exact published candidate to remain current develop.');
    }
    const refPath=`repos/${repository}/git/ref/heads/${encodedBranch(branch)}`;
    const readSource=()=>{
        try { return call(refPath)?.object?.sha; }
        catch (error) {
            if (error instanceof Error && /^BLOCKED_API_NOT_FOUND(?:: |$)/.test(error.message)) return undefined;
            throw error;
        }
    };
    const current=readSource();
    if (current===undefined) return {state:'cleanup_complete',branch,sha:candidate};
    if (current!==candidate) throw new Error('BLOCKED source branch moved after publication; cleanup refused.');
    try { leasedDelete(branch,candidate); }
    catch (error) {
        // The adapter uses git's atomic --force-with-lease. A failed or lost
        // response is reconciled by reading the ref; this helper never retries.
        const after=readSource();
        if (after===undefined) return {state:'cleanup_complete',branch,sha:candidate};
        return {state:'cleanup_failed',branch,sha:candidate};
    }
    const after=readSource();
    if (after!==undefined) return {state:'cleanup_failed',branch,sha:candidate};
    return {state:'cleanup_complete',branch,sha:candidate};
}

/** Publish exact-candidate checks/status and retry only explicit propagation rejection with fresh evidence.
 * @param {IntegrationRequest} request Selected source and candidate identity.
 * @param {WorkflowContext} context Current protected workflow identity.
 * @param {string} repository Configured repository.
 * @param {GithubApi} call Authenticated GitHub API adapter.
 * @param {function(number):void} [pause=pauseRequiredCheckPropagation] Synchronous delay accepting milliseconds; fixtures inject an inert implementation.
 * @returns {{state:'published',branch:string,sha:string,record:IntegrationEvidenceRecord}} Completed synchronization and attached integration proof.
 * @throws {Error} Rejects stale or invalid evidence, changed refs/checks, unconfirmed writes, other API failures or exhausted propagation retries.
 */
export function integrateDevelop(request,context,repository,call,pause=pauseRequiredCheckPropagation) {
    let checked=validateDevelopIntegration(request,context,repository,call);
    const runId=String(context.runId),attempt=String(context.runAttempt),externalId='integration:'+runId+':'+attempt+':'+request.candidateSha;
    const integrationCheck=publishIntegrationCheck(call,repository,request.candidateSha,
        'Develop integration qualification',externalId,'Exact source, ancestry and mandatory native owner evidence verified.',pause);
    const matrixCheck=publishIntegrationCheck(call,repository,request.candidateSha,
        'Complete required CI matrix',externalId,'Exact source, ancestry and mandatory native owner evidence verified.',pause);
    const integrationId=integrationCheck.id,matrixId=matrixCheck.id;
    const priorRunIds=[];
    if (request.qualifiedRun) {
        const latest=completeRows(call,`repos/${repository}/commits/${request.candidateSha}/status`,'statuses')
            .filter(status=>status.context==='Complete required CI matrix');
        if (latest.length===1 && latest[0].target_url!==`https://github.com/${repository}/actions/runs/${runId}`) {
            priorRunIds.push(authenticatePriorStatusRun(repository,{
                candidate:request.candidateSha,tree:checked.record.candidate_tree,base:request.expectedDevelopSha,
            },checked.record.feature_qualification?.execution,latest[0].target_url,call));
        }
    }
    const matrixStatus=publishIntegrationStatus(repository,request.candidateSha,runId,call,
        'All required native FULL owners verified for this exact commit.',priorRunIds,pause);
    for (let attempt=1;attempt<=REQUIRED_CHECK_PROPAGATION_ATTEMPTS;attempt++) {
        if (attempt>1) checked=validateDevelopIntegration(request,context,repository,call);
        for (const [name,id] of [['Develop integration qualification',integrationId],['Complete required CI matrix',matrixId]]) {
            const current=exactCheck(call,repository,request.candidateSha,name,externalId);
            if (current.id!==id) throw new Error('BLOCKED required check identity changed before publication.');
        }
        requireIntegrationStatus(repository,request.candidateSha,matrixStatus,call);
        const fresh=readHeads(call,repository,request.branch,request.candidateSha,request.expectedDevelopSha);
        if (fresh.develop!==checked.plan.oldSha) throw new Error('BLOCKED develop changed before fast-forward write.');
        if (checked.record.winapp_version
            && call(`repos/${repository}/git/ref/heads/main`)?.object?.sha!==checked.record.winapp_version.main_sha) {
            throw new Error('BLOCKED main moved after WinApp version qualification; no develop write is permitted.');
        }
        const confirmPublication=()=>{
            if (call(`repos/${repository}/git/ref/heads/develop`)?.object?.sha!==request.candidateSha
                || call(`repos/${repository}/git/ref/heads/${encodedBranch(request.branch)}`)?.object?.sha!==request.candidateSha) {
                throw new Error('BLOCKED ambiguous develop write did not publish the exact candidate under its source lease.');
            }
            for (const [name,id] of [['Develop integration qualification',integrationId],['Complete required CI matrix',matrixId]]) {
                if (exactCheck(call,repository,request.candidateSha,name,externalId).id!==id) {
                    throw new Error('BLOCKED required check identity changed during develop publication.');
                }
            }
            requireIntegrationStatus(repository,request.candidateSha,matrixStatus,call);
            if (checked.record.winapp_version
                && call(`repos/${repository}/git/ref/heads/main`)?.object?.sha!==checked.record.winapp_version.main_sha) {
                throw new Error('BLOCKED main moved during WinApp publication reconciliation.');
            }
            return true;
        };
        let updated;
        try {
            updated=call('repos/'+repository+'/git/refs/heads/develop','PATCH',{sha:request.candidateSha,force:false});
        } catch (error) {
            // Only the observed, sole missing-context rejection proves no ref write occurred.
            // Mixed rule violations, transport failures and ambiguous responses remain fatal.
            const propagation=error instanceof Error && /^GitHub API request failed: gh: Repository rule violations found\s+Required status check "Complete required CI matrix" is expected\.\s+\(HTTP 422\)\s*$/.test(error.message);
            if (propagation && attempt<REQUIRED_CHECK_PROPAGATION_ATTEMPTS) {
                readHeads(call,repository,request.branch,request.candidateSha,request.expectedDevelopSha);
                pause(REQUIRED_CHECK_PROPAGATION_DELAY_MS);
                continue;
            }
            const ambiguous=error instanceof Error
                && /timed out|timeout|ECONNRESET|ECONNABORTED|EPIPE|socket hang up|fetch failed|HTTP 5\d\d/i.test(error.message);
            if (ambiguous) {
                try { confirmPublication(); }
                catch (confirmationError) {
                    if (call(`repos/${repository}/git/ref/heads/develop`)?.object?.sha===request.expectedDevelopSha) throw error;
                    throw confirmationError;
                }
                const record={...checked.record,check_run_id:integrationId,matrix_check_run_id:matrixId,
                    matrix_status_id:matrixStatus.id,matrix_status_target_url:matrixStatus.targetUrl,
                    observed_develop_sha:request.candidateSha,ref_write:true};
                return {state:'published',branch:'develop',sha:request.candidateSha,record};
            }
            throw error;
        }
        if (updated?.object?.sha!==request.candidateSha) {
            try { confirmPublication(); }
            catch (error) { throw new Error('BLOCKED GitHub did not confirm the non-forced develop fast-forward.',{cause:error}); }
        }
        const after=call('repos/'+repository+'/git/ref/heads/develop');
        if (after?.object?.sha!==request.candidateSha) throw new Error('BLOCKED develop moved after fast-forward publication.');
        const record={...checked.record,check_run_id:integrationId,matrix_check_run_id:matrixId,matrix_status_id:matrixStatus.id,
            matrix_status_target_url:matrixStatus.targetUrl,
            observed_develop_sha:request.candidateSha,ref_write:true};
        return {state:'published',branch:'develop',sha:request.candidateSha,record};
    }
    throw new Error('BLOCKED required-check propagation attempts exhausted.');
}

/** Validate prepared artifacts and publish a prepared feature candidate.
 * @param {{repository:string,branch:string,sourceSha:string,expectedDevelopSha:string,artifactId:number,artifactDigest:string,runId:number|string,autoSquashGenerated?:boolean,basicArtifactId?:number,basicArtifactDigest?:string}} request Exact selected S/P, generated metadata and independent BASIC archive for authority updates. autoSquashGenerated=true creates a prepared commit directly above expectedDevelopSha; omitted/false retains a child of sourceSha.
 * @param {WorkflowContext} context Main-owned publisher identity.
 * @param {GithubApi} call Authenticated synchronous GitHub API adapter.
 * @param {{api?:function(string):Record<string,unknown>,download?:function(string,number):Buffer}} adapters Optional independent provider and archive transports for inert fixtures.
 * @returns {{candidateSha:string,candidateTree:string,artifactId:number,artifactDigest:string}} Published candidate identity.
 * @throws {Error} Rejects invalid inputs, unsupported squash modes, missing source metadata or failed publication checks.
 */
export function publishPreparedCandidate(request,context,call,adapters={}) {
    if (context?.repository!==request?.repository || context.workflowPath!==WORKFLOW_PATH || !trustedWorkflowRef(request.repository,context.workflowRef,context.authorityUpdate,context.featureQualification ? context.ref : '')
        || context.eventName!=='workflow_dispatch' || !trustedIntegrationRef(context)
        || String(request?.runId)!==String(context.runId) || !Number.isSafeInteger(request.artifactId)
        || !/^sha256:[a-f0-9]{64}$/.test(request.artifactDigest) || !validIntegrationBranch(request.branch)
        || !/^[a-f0-9]{40}$/.test(request.sourceSha)
        || !/^[a-f0-9]{40}$/.test(request.expectedDevelopSha)) throw new Error('BLOCKED artifact publisher is outside the trusted main workflow context.');
    const {repository,branch,sourceSha}=request;
    const ownRun=call('repos/'+repository+'/actions/runs/'+String(context.runId));
    if (String(ownRun?.id)!==String(context.runId) || ownRun?.path!==WORKFLOW_PATH || ownRun?.head_branch!==integrationBranch(context)
        || ownRun?.head_sha!==context.headSha || ownRun?.event!=='workflow_dispatch' || ownRun?.status!=='in_progress'
        || String(ownRun?.run_attempt)!==String(context.runAttempt)) {
        throw new Error('BLOCKED candidate publisher is not this active main-owned workflow run.');
    }
    requireAuthorityUpdateInstallation(context,request.repository,call);
    requireFeatureDispatch(context,ownRun,call);
    const artifactAdapters={api:adapters.api ?? (path=>call(path))};
    if (adapters.download) artifactAdapters.download=adapters.download;
    const transport=readCoverageArtifact(repository,request.artifactId,String(request.runId),request.artifactDigest,
        'develop-integration-prepared-state',[...GENERATED.keys()],artifactAdapters);
    const entries=transport.entries;
    const ref=call('repos/'+repository+'/git/ref/heads/'+encodedBranch(branch));
    if (ref?.object?.sha!==sourceSha) throw new Error('BLOCKED selected source branch changed before generated publication.');
    const observedDevelop=call('repos/'+repository+'/git/ref/heads/develop');
    if (observedDevelop?.object?.sha!==request.expectedDevelopSha) throw new Error('BLOCKED develop changed before generated publication.');
    const source=call('repos/'+repository+'/commits/'+sourceSha);
    if (source?.sha!==sourceSha || source.parents?.length!==1 || source.parents[0]?.sha!==request.expectedDevelopSha) {
        throw new Error('BLOCKED source S is not exactly one commit above expected develop P.');
    }
    const baseTree=source.commit?.tree?.sha;
    if (request.autoSquashGenerated!==undefined
        && typeof request.autoSquashGenerated!=='boolean') {
        throw new Error('BLOCKED automatic squash flag must be a boolean.');
    }

    const autoSquashGenerated=request.autoSquashGenerated===true;

    if (autoSquashGenerated && context.authorityUpdate) {
        throw new Error('BLOCKED automatic squash is unavailable during a CI authority update.');
    }

    if (autoSquashGenerated
        && (typeof source.commit?.message!=='string'
            || source.commit.message.trim()==='')) {
        throw new Error('BLOCKED original source commit message is unavailable.');
    }
    if (typeof baseTree!=='string') throw new Error('BLOCKED source tree unavailable.');
    if (context.authorityUpdate) {
        const base=call(`repos/${repository}/commits/${request.expectedDevelopSha}`);
        if (base?.sha!==request.expectedDevelopSha || typeof base.commit?.tree?.sha!=='string') {
            throw new Error('BLOCKED authority-update develop base tree is unavailable.');
        }
        requireAuthorityUpdateSourcePaths(completeTree(call,repository,baseTree),completeTree(call,repository,base.commit.tree.sha));
        requireInheritedBasicAuthority(call,repository,baseTree,base.commit.tree.sha,true);
        loadTrustedBasicEvidence({...request},context,call);
    }
    const additions=[];
    for (const [archiveName,path] of GENERATED) {
        const bytes=entries.get(archiveName);
        if (!bytes) throw new Error('BLOCKED generated artifact omitted '+archiveName+'.');
        const blob=call('repos/'+repository+'/git/blobs','POST',{content:bytes.toString('base64'),encoding:'base64'});
        if (!/^[a-f0-9]{40}$/.test(blob?.sha ?? '')) throw new Error('BLOCKED generated data blob creation failed.');
        additions.push({path,mode:'100644',type:'blob',sha:blob.sha});
    }
    const tree=call('repos/'+repository+'/git/trees','POST',{base_tree:baseTree,tree:additions});
    if (!/^[a-f0-9]{40}$/.test(tree?.sha ?? '')) throw new Error('BLOCKED generated candidate tree creation failed.');
    if (tree.sha===baseTree) return {candidateSha:sourceSha,candidateTree:baseTree,
        artifactId:request.artifactId,artifactDigest:request.artifactDigest};
    const parentSha=autoSquashGenerated
        ? request.expectedDevelopSha
        : sourceSha;

    const commitMessage=autoSquashGenerated
        ? `${source.commit.message}\n\nPrepared-From: ${sourceSha}`
        : 'Prepare generated state for develop integration';

    const commit=call('repos/'+repository+'/git/commits','POST',{
        message:commitMessage,
        tree:tree.sha,
        parents:[parentSha],
    });
    if (!/^[a-f0-9]{40}$/.test(commit?.sha ?? '')) throw new Error('BLOCKED generated candidate commit creation failed.');
    const latest=call('repos/'+repository+'/git/ref/heads/'+encodedBranch(branch));
    if (latest?.object?.sha!==sourceSha) throw new Error('BLOCKED source branch moved before generated candidate publication.');
    const latestDevelop=call('repos/'+repository+'/git/ref/heads/develop');
    if (latestDevelop?.object?.sha!==request.expectedDevelopSha) throw new Error('BLOCKED develop moved before generated candidate publication.');
    const update=(path,method,payload)=>{
        try { return call(path,method,payload); }
        catch (error) {
            const message=error instanceof Error ? error.message : '';
            if (!/BLOCKED_API_PROVIDER|HTTP 5\d\d|timed out|ETIMEDOUT|ECONNRESET|socket hang up|fetch failed/i.test(message)) throw error;
            // The one leased mutation may have succeeded. Confirm only its
            // exact known commit and base, without repeating the request.
            readHeads(call,repository,branch,commit.sha,request.expectedDevelopSha);
            return null;
        }
    };
    if (autoSquashGenerated) {
        const repositoryInfo=call('repos/'+repository);
        if (repositoryInfo?.full_name!==repository
            || typeof repositoryInfo.node_id!=='string'
            || repositoryInfo.node_id.trim()==='') {
            throw new Error('BLOCKED repository identity is unavailable.');
        }

        const mutationId='prepared:'+String(context.runId)
            +':'+String(context.runAttempt)+':'+commit.sha;

        const result=update('graphql','POST',{
            query:'mutation ($input: UpdateRefsInput!) { updateRefs(input: $input) { clientMutationId } }',
            variables:{
                input:{
                    repositoryId:repositoryInfo.node_id,
                    clientMutationId:mutationId,
                    refUpdates:[{
                        name:'refs/heads/'+branch,
                        beforeOid:sourceSha,
                        afterOid:commit.sha,
                        force:true,
                    }],
                },
            },
        });

        const errors=result?.errors;
        if ((errors!==undefined
                && (!Array.isArray(errors) || errors.length>0))
            || (result!==null && result?.data?.updateRefs?.clientMutationId!==mutationId)) {
            throw new Error('BLOCKED conditional feature branch update was not confirmed.');
        }
    } else {
        const written=update('repos/'+repository+'/git/refs/heads/'+encodedBranch(branch),'PATCH',{sha:commit.sha,force:false});
        if (written!==null && written?.object?.sha!==commit.sha) {
            throw new Error('BLOCKED generated candidate branch update failed.');
        }
    }
    const verified=call('repos/'+repository+'/git/ref/heads/'+encodedBranch(branch));
    if (verified?.object?.sha!==commit.sha) throw new Error('BLOCKED generated candidate branch changed after publication.');
    const verifiedDevelop=call('repos/'+repository+'/git/ref/heads/develop');
    if (verifiedDevelop?.object?.sha!==request.expectedDevelopSha) throw new Error('BLOCKED develop changed after generated candidate publication.');
    return {candidateSha:commit.sha,candidateTree:tree.sha,artifactId:request.artifactId,artifactDigest:request.artifactDigest};
}

/**
 * Select exact existing BASIC evidence or dispatch and reconcile a fresh run.
 * @param {{repository:string,branch:string,candidateSha:string,expectedDevelopSha:string}} request Repository, feature branch, prepared commit and observed develop parent.
 * @param {WorkflowContext} context Exact active main-owned integration workflow context.
 * @param {GithubApi} call Authenticated GitHub API transport.
 * @param {function():number} [now] Monotonic millisecond clock for the bounded provider reconciliation deadline.
 * @param {function(number):Promise<void>} [pause] Delay accepting the requested milliseconds between provider visibility reads.
 * @returns {Promise<string>} Decimal ID of the exact authorized existing or newly dispatched BASIC workflow run.
 * @throws {Error} Rejects untrusted context, stale heads, invalid ancestry or authority, terminal failure, ambiguous identity or unreconciled dispatch.
 */
export async function dispatchPreparedBasic(request,context,call,now=()=>performance.now(),pause=milliseconds=>new Promise(resolve=>setTimeout(resolve,milliseconds))) {
    if (!request || !context) {
        throw new Error('BLOCKED prepared BASIC request or context is missing.');
    }

    const {repository,branch,candidateSha,expectedDevelopSha}=request;
    if (!validIntegrationBranch(branch)
        || context.repository!==repository || context.workflowPath!==WORKFLOW_PATH
        || !trustedWorkflowRef(repository,context.workflowRef,false,context.featureQualification ? context.ref : '')
        || context.eventName!=='workflow_dispatch' || !trustedIntegrationRef(context)
        || context.authorityUpdate
        || ![candidateSha,expectedDevelopSha,context.headSha].every(value=>/^[a-f0-9]{40}$/.test(value))
        || !/^\d+$/.test(String(context.runId))
        || !/^\d+$/.test(String(context.runAttempt))) {
        throw new Error('BLOCKED prepared BASIC dispatch is outside the trusted integration context.');
    }

    const active=call('repos/'+repository+'/actions/runs/'+String(context.runId));
    if (String(active?.id)!==String(context.runId)
        || active.path!==WORKFLOW_PATH || active.event!=='workflow_dispatch'
        || active.head_branch!==integrationBranch(context) || active.head_sha!==context.headSha
        || active.status!=='in_progress'
        || String(active.run_attempt)!==String(context.runAttempt)) {
        throw new Error('BLOCKED prepared BASIC dispatcher is not the active main-owned run.');
    }

    readHeads(call,repository,branch,candidateSha,expectedDevelopSha);
    verifyAncestry(call,repository,candidateSha,candidateSha,expectedDevelopSha,false,false,context.featureQualification);

    const listPath='repos/'+repository+'/actions/workflows/candidate-preparation.yml/runs?branch='
        +encodeURIComponent(branch)+'&head_sha='+candidateSha;
    const owner=repository.split('/')[0];
    const existingRows=completeRows(call,listPath,'workflow_runs');
    const prior=existingRows.filter(run=>run.head_branch===branch && run.head_sha===candidateSha
        && run.path===PREPARATION_PATH && ['push','workflow_dispatch'].includes(run.event));
    if (prior.some(run=>!trustedBasicActor(run.actor?.login,owner)
        || !trustedBasicActor(run.triggering_actor?.login,owner))) {
        throw new Error('BLOCKED prepared BASIC candidate has an unauthorized actor.');
    }
    prior.sort((left,right)=>Number(right.id)-Number(left.id));
    if (prior.length) {
        const latest=prior[0];
        if (latest.run_attempt!==1) throw new Error('BLOCKED prepared BASIC attempt changed.');
        if (latest.status==='completed' && latest.conclusion!=='success')
            throw new Error('BLOCKED prepared BASIC candidate is terminal: '+String(latest.conclusion));
        if (latest.status==='completed' && latest.conclusion==='success'
            || ['queued','in_progress','waiting','pending','requested'].includes(latest.status)) {
            return String(latest.id);
        }
        throw new Error('BLOCKED prepared BASIC candidate returned an unsupported run state.');
    }

    let response,postError;
    try {
        response=call('repos/'+repository+'/actions/workflows/candidate-preparation.yml/dispatches','POST',{
            ref:branch,inputs:{maintenance_full:false},return_run_details:true,
        });
    } catch (error) {
        const message=error instanceof Error ? error.message : '';
        if (!/BLOCKED_API_PROVIDER|HTTP 5\d\d|timed out|ETIMEDOUT|ECONNRESET|socket hang up|fetch failed/i.test(message)) throw error;
        postError=error;
    }
    const knownId=Number.isSafeInteger(response?.workflow_run_id) && response.workflow_run_id>0
        ? String(response.workflow_run_id) : null;
    if (!postError && knownId===null && response!==undefined && response!==null) {
        throw new Error('BLOCKED prepared BASIC dispatch returned a malformed run identity.');
    }
    const deadline=now()+PREPARED_BASIC_DISCOVERY_TIMEOUT_MS;
    let transientReads=0;
    for (let read=0; read<PREPARED_BASIC_READ_ATTEMPTS && now()<deadline; read++) {
        try {
            readHeads(call,repository,branch,candidateSha,expectedDevelopSha);
            const rows=completeRows(call,listPath,'workflow_runs');
            const allExact=rows.filter(run=>run.head_branch===branch && run.head_sha===candidateSha
                && run.path===PREPARATION_PATH && ['push','workflow_dispatch'].includes(run.event));
            if (allExact.some(run=>!trustedBasicActor(run.actor?.login,owner)
                || !trustedBasicActor(run.triggering_actor?.login,owner))) {
                throw new Error('BLOCKED prepared BASIC candidate has an unauthorized actor.');
            }
            const exact=allExact.filter(run=>run.event==='workflow_dispatch')
                .sort((left,right)=>Number(right.id)-Number(left.id));
            const attemptRows=exact.filter(run=>run.run_attempt===1);
            if (!knownId && exact.length>1) throw new Error('BLOCKED prepared BASIC dispatch reconciliation is ambiguous.');
            const candidate=knownId ? attemptRows.find(run=>String(run.id)===knownId) : attemptRows[0];
            if (candidate) {
                if (allExact.some(run=>String(run.id)!==String(candidate.id) && Number(run.id)>Number(candidate.id)))
                    throw new Error('BLOCKED prepared BASIC attempt was superseded.');
                if (candidate.run_attempt!==1) throw new Error('BLOCKED prepared BASIC attempt changed.');
                if (candidate.status==='completed' && candidate.conclusion!=='success')
                    throw new Error('BLOCKED prepared BASIC candidate is terminal: '+String(candidate.conclusion));
                return String(candidate.id);
            }
            transientReads=0;
        } catch (error) {
            if (!/BLOCKED_API_(?:NOT_FOUND|PROVIDER)|HTTP (?:404|5\d\d)|timed out|ETIMEDOUT|ECONNRESET|fetch failed/i.test(error instanceof Error ? error.message : '')) throw error;
            transientReads++;
            if (transientReads>=PREPARED_BASIC_READ_ATTEMPTS) throw new Error('BLOCKED prepared BASIC dispatch outcome could not be reconciled.',{cause:error});
        }
        await pause(PREPARED_BASIC_POLL_INTERVAL_MS);
    }
    throw new Error('BLOCKED prepared BASIC dispatch outcome was not visible within the bounded discovery window'
        +(postError ? ': '+postError.message : '.'));
}

/**
 * Queue independent macOS packaging without waiting for its runner or outcome.
 *
 * The caller already published the leased prepared candidate. This dispatch
 * selects that feature's workflow and gives its read-only advisory run the same
 * immutable commit/base. Provider refusal is a visible advisory receipt and
 * never changes required qualification or writes any Git ref.
 *
 * @param {{repository:string,branch:string,candidateSha:string,expectedDevelopSha:string,fresh?:boolean}} request Prepared feature identity, immutable comparison base and optional deliberate fresh dispatch.
 * @param {WorkflowContext} context Authenticated integration publisher context.
 * @param {GithubApi} call Authenticated provider transport; only the dispatch is a mutation.
 * @returns {{queued:boolean,runId?:string,reason:string}} Confirmed or reused run identity, or a bounded nonblocking dispatch refusal.
 * @throws {Error} Rejects malformed or foreign inputs before any provider write.
 */
export function dispatchAdvisoryMacos(request,context,call) {
    if (!request || !context || context.repository!==request.repository
        || context.workflowPath!==WORKFLOW_PATH
        || context.eventName!=='workflow_dispatch' || !trustedIntegrationRef(context)
        || !trustedWorkflowRef(request.repository,context.workflowRef,false,
            context.featureQualification ? context.ref : '')
        || !validIntegrationBranch(request.branch)
        || ![request.candidateSha,request.expectedDevelopSha,context.headSha]
            .every(value=>/^[a-f0-9]{40}$/.test(value ?? ''))
        || context.authorityUpdate) {
        throw new Error('BLOCKED advisory macOS dispatch has no trusted prepared feature.');
    }
    try {
        const head=call(`repos/${request.repository}/git/ref/heads/${encodedBranch(request.branch)}`);
        if (head?.object?.sha!==request.candidateSha) {
            return {queued:false,reason:'source_moved'};
        }
        const commit=call(`repos/${request.repository}/git/commits/${request.candidateSha}`);
        if (commit?.sha!==request.candidateSha || !Array.isArray(commit.parents)
            || commit.parents.length!==1 || commit.parents[0]?.sha!==request.expectedDevelopSha) {
            return {queued:false,reason:'base_mismatch'};
        }
        if (request.fresh!==true) {
            const response=call(`repos/${request.repository}/actions/workflows/gallery-workflows.yml/runs?branch=${encodeURIComponent(request.branch)}&head_sha=${request.candidateSha}&event=workflow_dispatch&per_page=100`);
            if (!Array.isArray(response?.workflow_runs)) return {queued:false,reason:'dispatch_unavailable'};
            if (!Number.isSafeInteger(response.total_count)
                || response.total_count!==response.workflow_runs.length) {
                return {queued:false,reason:'duplicate_ambiguous'};
            }
            const eligible=[];
            for (const run of response.workflow_runs) {
                if (!run || run.head_sha!==request.candidateSha) {
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
                if (!Number.isSafeInteger(run.id) || run.id<1
                    || !Number.isSafeInteger(run.run_attempt) || run.run_attempt<1
                    || run.repository?.full_name!==request.repository
                    || run.head_repository?.full_name!==request.repository
                    || run.path!=='.github/workflows/gallery-workflows.yml'
                    || run.event!=='workflow_dispatch' || run.head_branch!==request.branch) {
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
                const actor=run.actor?.login,trigger=run.triggering_actor?.login;
                const repositoryOwner=request.repository.split('/')[0];
                const knownActors=['github-actions[bot]',repositoryOwner];
                if (!knownActors.includes(actor) || !knownActors.includes(trigger)) {
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
                if (actor===repositoryOwner && trigger===repositoryOwner) continue;
                if (actor!=='github-actions[bot]' || trigger!=='github-actions[bot]') {
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
                const exactTitle=`Advisory macOS package ${request.candidateSha} | base ${request.expectedDevelopSha}`;
                if (run.display_title!==exactTitle) {
                    if (['queued','in_progress'].includes(run.status)) {
                        return {queued:false,reason:'duplicate_ambiguous'};
                    }
                    if (run.status==='completed'
                        && ['failure','cancelled','timed_out','action_required','startup_failure','stale','skipped','neutral'].includes(run.conclusion)) continue;
                    if (run.status==='completed' && run.conclusion==='success') {
                        return {queued:false,reason:'duplicate_ambiguous'};
                    }
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
                if (['completed'].includes(run.status)
                    && ['failure','cancelled','timed_out','action_required','startup_failure','stale','skipped','neutral'].includes(run.conclusion)) continue;
                if (!['queued','in_progress','completed'].includes(run.status)
                    || (['queued','in_progress'].includes(run.status) && run.conclusion!==null)
                    || (run.status==='completed' && !['success','failure','cancelled','timed_out','action_required','startup_failure','stale','skipped','neutral'].includes(run.conclusion))) {
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
                if (run.status==='completed' && run.conclusion!=='success') continue;

                const jobs=call(`repos/${request.repository}/actions/runs/${run.id}/attempts/${run.run_attempt}/jobs?per_page=100`);
                if (!Array.isArray(jobs?.jobs) || !Number.isSafeInteger(jobs.total_count)
                    || jobs.total_count!==jobs.jobs.length) {
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
                const jobIds=new Set();
                for (const job of jobs.jobs) {
                    if (!Number.isSafeInteger(job?.id) || job.id<1 || jobIds.has(job.id)
                        || String(job?.run_id)!==String(run.id)
                        || (job.run_attempt!==undefined && String(job.run_attempt)!==String(run.run_attempt))
                        || typeof job?.name!=='string' || job.name.length===0
                        || !['queued','in_progress','completed'].includes(job?.status)
                        || (job.status==='completed' && typeof job.conclusion!=='string')) {
                        return {queued:false,reason:'duplicate_ambiguous'};
                    }
                    jobIds.add(job.id);
                }
                const advisory=jobs.jobs.filter(job=>job.name==='Advisory macOS production package');
                if (['queued','in_progress'].includes(run.status) && jobs.jobs.length===0) {
                    eligible.push({...run,advisory_state:'active'});
                    continue;
                }
                if (advisory.length!==1) return {queued:false,reason:'duplicate_ambiguous'};
                const macos=advisory[0];
                if (run.status==='completed' && run.conclusion==='success') {
                    if (macos.status!=='completed' || macos.conclusion!=='success'
                        || jobs.jobs.some(job=>job.status!=='completed')) {
                        return {queued:false,reason:'duplicate_ambiguous'};
                    }
                    eligible.push(run);
                } else if (['queued','in_progress'].includes(run.status)
                    && (['queued','in_progress'].includes(macos.status)
                        || macos.status==='completed' && macos.conclusion==='success')) {
                    eligible.push({...run,advisory_state:'active'});
                } else {
                    return {queued:false,reason:'duplicate_ambiguous'};
                }
            }
            if (eligible.length>1) return {queued:false,reason:'duplicate_ambiguous'};
            if (eligible.length===1) return {queued:true,runId:String(eligible[0].id),
                reason:eligible[0].advisory_state==='active'?'already_active':'already_qualified'};
        }
        const result=call(`repos/${request.repository}/actions/workflows/gallery-workflows.yml/dispatches`,'POST',{
            ref:request.branch,
            inputs:{advisory_macos:true,checkout_ref:request.candidateSha,
                source_base:request.expectedDevelopSha},
            return_run_details:true,
        });
        if (!Number.isSafeInteger(result?.workflow_run_id) || result.workflow_run_id<1) {
            return {queued:false,reason:'run_unconfirmed'};
        }
        return {queued:true,runId:String(result.workflow_run_id),reason:'queued'};
    } catch {
        return {queued:false,reason:'dispatch_unavailable'};
    }
}

/**
 * Await the dispatched BASIC run and authenticate the final one-commit selection.
 * @param {{repository:string,branch:string,candidateSha:string,expectedDevelopSha:string,basicRunId:string,startedAt?:number}} request Exact repository, feature branch, prepared commit, develop parent, BASIC run ID and optional original monotonic dispatch time in milliseconds.
 * @param {WorkflowContext} context Active main-owned integration context authenticated during final selection.
 * @param {GithubApi} call Authenticated GitHub API transport.
 * @param {function(number):Promise<void>} pause Delay implementation; defaults to a timer and accepts the requested milliseconds.
 * @param {function():number} now Monotonic millisecond clock; defaults to performance.now and permits deterministic fixture timing.
 * @returns {Promise<{branch:string,sourceSha:string,expectedDevelopSha:string,sourceBase:string,basicRunId:string,basicRunAttempt:string}>} Authenticated final source and BASIC evidence after successful completion.
 * @throws {Error} Rejects invalid inputs, moved heads, mismatched or unsuccessful runs, superseded evidence, untrusted final selection or timeout.
 */
export async function waitForPreparedBasic(
    request,
    context,
    call,
    pause=milliseconds=>new Promise(resolve=>setTimeout(resolve,milliseconds)),
    now=()=>performance.now()
) {
    if (!request || !context) {
        throw new Error('BLOCKED prepared BASIC wait request or context is missing.');
    }

    const {repository,branch,candidateSha,expectedDevelopSha,basicRunId}=request;
    if (context.repository!==repository || context.authorityUpdate
        || !validIntegrationBranch(branch)
        || ![candidateSha,expectedDevelopSha].every(value=>/^[a-f0-9]{40}$/.test(value))
        || typeof basicRunId!=='string' || !/^\d+$/.test(basicRunId)
        || !Number.isSafeInteger(Number(basicRunId)) || Number(basicRunId)<1) {
        throw new Error('BLOCKED prepared BASIC wait inputs are invalid.');
    }

    const observed=now();
    const started=request.startedAt ?? observed;
    if (!Number.isFinite(started) || started<0 || started>observed) {
        throw new Error('BLOCKED prepared BASIC deadline is invalid.');
    }
    const deadline=started+PREPARED_BASIC_WAIT_TIMEOUT_MS;
    let transientReads=0;
    let lastStatus='not yet visible';
    while (now()<deadline) {
        let run;
        try {
            readHeads(call,repository,branch,candidateSha,expectedDevelopSha);
            run=call('repos/'+repository+'/actions/runs/'+basicRunId);
        } catch (error) {
            const message=error instanceof Error ? error.message : '';
            if (/BLOCKED_API_NOT_FOUND|HTTP 404/.test(message)) {
                // Actions can accept dispatch before its run ID is readable.
                // Preserve the original deadline and exact ID while polling.
                await pause(PREPARED_BASIC_POLL_INTERVAL_MS);
                continue;
            }
            if (!/BLOCKED_API_PROVIDER|HTTP 5\d\d|timed out|ETIMEDOUT|ECONNRESET|fetch failed/i.test(message)) throw error;
            if (++transientReads>=PREPARED_BASIC_READ_ATTEMPTS) throw new Error('BLOCKED prepared BASIC run could not be read reliably.',{cause:error});
            await pause(PREPARED_BASIC_POLL_INTERVAL_MS);
            continue;
        }
        transientReads=0;
        lastStatus=String(run?.status ?? 'unknown');
        if (String(run?.id)!==basicRunId
            || run.path!==PREPARATION_PATH
            || !['push','workflow_dispatch'].includes(run.event)
            || run.head_branch!==branch
            || run.head_sha!==candidateSha
            || run.run_attempt!==1) {
            throw new Error('BLOCKED prepared BASIC run identity or attempt changed.');
        }

        if (run.status==='completed') {
            if (run.conclusion!=='success') {
                throw new Error('BLOCKED prepared BASIC did not succeed: '+String(run.conclusion));
            }

            const owner=repository.split('/')[0];
            if (!trustedBasicActor(run.actor?.login,owner)
                || !trustedBasicActor(run.triggering_actor?.login,owner)) {
                throw new Error('BLOCKED prepared BASIC actor identity changed.');
            }

            const selected=selectDevelopIntegration(branch,context,repository,call);
            if (selected.sourceSha!==candidateSha
                || selected.expectedDevelopSha!==expectedDevelopSha
                || selected.basicRunId!==basicRunId
                || selected.basicRunAttempt!==String(run.run_attempt)) {
                throw new Error('BLOCKED prepared BASIC evidence or selected source was superseded.');
            }

            return selected;
        }

        if (!['queued','in_progress','waiting','pending','requested'].includes(run.status)) {
            throw new Error('BLOCKED prepared BASIC returned an unsupported run status.');
        }

        await pause(PREPARED_BASIC_POLL_INTERVAL_MS);
    }

    throw new Error(`BLOCKED timed out waiting for prepared BASIC run ${basicRunId} on ${candidateSha} (last status ${lastStatus}).`);
}
