/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/issue-476-portable-experiment.mjs
 * Module Type: CI Diagnostic Runner
 * Purpose: Compare the existing portable WinApp owner with its complete partitioned suite.
 * Responsibilities:
 *   - Run portable tests from immutable candidate A using the workflow tools from W
 *   - Retain exact A/P/W identities, environment details and central audit evidence
 *   - Fail when any required Node or WinApp command fails or the candidate changes
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {appendFileSync,copyFileSync,mkdirSync,readFileSync,writeFileSync} from 'node:fs';
import {spawnSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {join,resolve} from 'node:path';
import {performance} from 'node:perf_hooks';

/** Bound one issue 476 diagnostic sample label.
 * Type: number. Units: characters. Scope: one Issue 476 experiment dispatch.
 * Consumers: main and report identity validation.
 * Rationale: match the workflow's 48-character sample bound used for readable
 * run titles and stable concurrency keys.
 */
const EXPERIMENT_SAMPLE_ID_MAX_LENGTH=48;

/** Pin complete canonical WinApp identities observed on the exact candidate.
 * Type: string. Units: SHA-256 hex digest. Scope: candidate A dbd6fc4 and P ca497e1.
 * Consumers: verifyPortableEvidence for both the monolithic and partitioned suites.
 * Rationale: FULL run #607 attempt 1 artifact 15949338607 retained the successful
 * 2,230-ID inventory; hashing avoids maintaining a second test-name registry.
 */
const WINAPP_BASELINE_INVENTORY_SHA256='49cda1a44e4e8e528279fc5622108ccd2de9c134041bd95cf6dbe8fe875e8195';

/** Pin only the observed A-specific environment skip IDs and exact reasons.
 * Type: string. Units: SHA-256 hex digest. Scope: A dbd6fc4ad3629bd36e0066857136dc7e52f5e606 on the portable Ubuntu/Python environment.
 * Consumers: verifyPortableEvidence for monolithic and partitioned WinApp runs.
 * Rationale: the same successful #607 artifact had 447 allowed environment skips;
 * any added, removed or changed skip blocks comparison pending explicit review.
 */
const WINAPP_BASELINE_SKIP_SHA256='6ffc83d7d86ea3964002219044ec104d04579e9366878bebe138b8763725352d';

/** Bind the reviewed portable evidence to the exact successful FULL source pair.
 * Type: string. Units: Git commit SHA. Scope: Issue #476 portable comparison baseline.
 * Consumers: main before either WinApp variant starts.
 * Rationale: run #607 attempt 1 is the latest verifiable FULL on this A/P pair;
 * another candidate requires independently reviewed identity and skip evidence.
 */
const WINAPP_BASELINE_CANDIDATE_SHA='dbd6fc4ad3629bd36e0066857136dc7e52f5e606';
/** Keep the candidate's immutable direct parent paired with its frozen skip evidence.
 * Type: string. Units: Git commit SHA. Scope: Issue #476 portable comparison baseline.
 * Consumers: main and preflight admission.
 * Rationale: run #607 qualified A directly above this observed develop base P.
 */
const WINAPP_BASELINE_SOURCE_BASE='ca497e1ef6c86ce517e1e614bafba170ced82ed5';

/** One canonical WinApp child outcome retained by the central audit.
 * @typedef {{partition:number,test_count:number,exit_code:number|null,timed_out:boolean,duration_seconds:number,report_present:boolean,report_valid:boolean,report_successful:boolean|null,coverage_complete:boolean,expected_test_ids:string[],observed_test_ids:string[]}} PortablePartitionChild
 */

/** Complete partition proof emitted by scripts/audit.php for the central suite.
 * @typedef {{partition_count:number,complete:boolean,exact_union:boolean,expected_test_ids:string[],observed_test_ids:string[],total_duration_seconds:number}} PortablePartitionProof
 */

/** One normalized Node or WinApp test result retained in a report summary.
 * @typedef {{id:string,status:string,reason:string|null,exit_code:number|null,timed_out:boolean,subtests:Array<{id:string,status:string,reason:string}>}} PortableAuditTest
 */

/** One fixture setup skip retained by the central audit.
 * @typedef {{phase:string,id:string,reason:string}} PortableFixtureSkip
 */

/** Compact task evidence retained beside the complete original audit JSON.
 * @typedef {{id:string,status:string,duration_seconds:number,counts:Record<string,number>,summary:string,partition_proof:PortablePartitionProof|null,partition_processes:PortablePartitionChild[],tests:PortableAuditTest[],fixture_skips:PortableFixtureSkip[]}} PortableAuditTask
 */

/**
 * Read a required environment value and reject missing input before running tests.
 * @param {string} name Name of the required environment variable.
 * @returns {string} Nonempty environment value.
 */
function required(name) {
    const value=process.env[name];
    if (!value) throw new Error('BLOCKED missing experiment input '+name+'.');
    return value;
}

/**
 * Run one bounded metadata command and return its normalized output.
 * @param {string} command Executable available to this hosted runner.
 * @param {string[]} args Exact argument list passed without a shell.
 * @param {string} cwd Working directory for the process.
 * @param {Record<string,string>} env Runner environment for the process.
 * @returns {string} Standard output, or an empty string after a failed optional probe.
 */
function capture(command,args,cwd,env) {
    const result=spawnSync(command,args,{cwd,env,encoding:'utf8',shell:false});
    return result.status===0 ? result.stdout.trim() : '';
}

/**
 * Run an identity command whose failure must block the experiment.
 * @param {string} command Required executable available to this hosted runner.
 * @param {string[]} args Exact argument list passed without a shell.
 * @param {string} cwd Working directory for the process.
 * @param {Record<string,string>} env Runner environment for the process.
 * @returns {string} Standard output from a successful identity command.
 */
function requireCommand(command,args,cwd,env) {
    const result=spawnSync(command,args,{cwd,env,encoding:'utf8',shell:false});
    if (result.error || result.status!==0) {
        throw new Error('BLOCKED identity command failed: '+command+' '+args.join(' '));
    }
    return result.stdout.trim();
}

/**
 * Summarize one retained central audit report and preserve its original bytes.
 * @param {string} sourceDir Immutable A checkout used by the audit command.
 * @param {string} toolsDir W checkout that stores report snapshots.
 * @param {string} label Stable report snapshot label.
 * @returns {{path:string,sha256:string,status:string,profile:string,tasks:PortableAuditTask[]}} Exact audit report identity and compact owner outcomes.
 */
function retainAuditReport(sourceDir,toolsDir,label) {
    const reportPath=join(sourceDir,'cache/test-audit/latest.json');
    const bytes=readFileSync(reportPath);
    const report=JSON.parse(bytes.toString('utf8'));
    const snapshot=join(toolsDir,'issue-476-'+label+'.json');
    mkdirSync(toolsDir,{recursive:true});
    copyFileSync(reportPath,snapshot);
    const tasks=Array.isArray(report.tasks) ? report.tasks.map(task=>({
        id:task.id,
        status:task.status,
        duration_seconds:task.duration_seconds,
        counts:task.counts,
        summary:task.summary,
        partition_proof:task.details?.partition_proof ?? null,
        tests:(task.details?.tests ?? []).map(test=>({
            id:test.id ?? test.name,
            status:test.status,
            reason:test.reason ?? null,
            exit_code:test.exit_code ?? null,
            timed_out:test.timed_out ?? false,
            subtests:(test.subtests ?? []).map(subtest=>({
                id:subtest.id,
                status:subtest.status,
                reason:subtest.reason,
            })),
        })),
        fixture_skips:task.details?.fixture_skips ?? [],
        partition_processes:(task.details?.partition_processes ?? []).map(partition=>({
            partition:partition.partition,
            test_count:partition.test_count,
            exit_code:partition.exit_code,
            timed_out:partition.timed_out,
            duration_seconds:partition.duration_seconds,
            report_present:partition.report_present,
            report_valid:partition.report_valid,
            report_successful:partition.report_successful,
            coverage_complete:partition.coverage_complete,
            expected_test_ids:partition.expected_test_ids,
            observed_test_ids:partition.observed_test_ids,
        })),
    })) : [];
    return {
        path:'issue-476-'+label+'.json',
        sha256:createHash('sha256').update(bytes).digest('hex'),
        status:report.status,
        profile:report.profile,
        tasks,
    };
}

/**
 * Require Node and WinApp central owners to pass and verify their exact identities when partitioned.
 * @param {string} variant Selected portable execution shape.
 * @param {{tasks:PortableAuditTask[]}} report Parsed central audit report.
 * @returns {{node_test_count:number,winapp_test_count:number,winapp_inventory_sha256:string,winapp_skip_sha256:string,winapp_skip_count:number,partition_count:number|null}} Verified owner and partition identity summary.
 */
function verifyPortableEvidence(variant,report) {
    const requiredIds=variant==='monolithic'
        ? ['node-full','winapp']
        : ['node-full','winapp-partitioned'];
    const tasks=requiredIds.map(id=>report.tasks.find(task=>task.id===id));
    if (tasks.some(task=>!task || task.status!=='PASS')) {
        throw new Error('BLOCKED a required portable Node or WinApp audit owner is missing or unsuccessful.');
    }
    const nodeTask=tasks[0];
    if (!Array.isArray(nodeTask.tests) || nodeTask.tests.length===0
        || nodeTask.counts.total!==nodeTask.tests.length
        || nodeTask.counts.passed!==nodeTask.tests.length
        || nodeTask.counts.failed!==0 || nodeTask.counts.skipped!==0
        || nodeTask.counts.blocked!==0
        || nodeTask.tests.some(test=>test.status!=='PASS'
            || test.exit_code!==0 || test.timed_out)) {
        throw new Error('BLOCKED Node coverage contains a skipped, missing or unsuccessful registered test.');
    }
    const winapp=verifyWinappEvidence(tasks[1],variant);
    return {node_test_count:nodeTask.tests.length,...winapp};
}

/**
 * Verify full WinApp IDs and the exact previously observed platform skip set.
 * @param {PortableAuditTask} task Complete central WinApp task evidence.
 * @param {string} variant Monolithic or partitioned owner shape.
 * @returns {{winapp_test_count:number,winapp_inventory_sha256:string,winapp_skip_sha256:string,winapp_skip_count:number,partition_count:number|null}} Verified inventory, skip and partition summary.
 */
function verifyWinappEvidence(task,variant) {
    if (!Array.isArray(task.tests) || task.tests.length===0
        || task.counts.total!==task.tests.length
        || task.fixture_skips.length!==0
        || task.counts.fixture_skips!==0 || task.counts.fixture_errors!==0
        || task.counts.subtest_skips!==0 || task.counts.subtest_errors!==0
        || task.counts.subtest_failures!==0
        || task.counts.failed!==0 || task.counts.errors!==0
        || task.counts.expected_failures!==0
        || task.counts.unexpected_successes!==0
        || task.tests.some(test=>!['PASS','SKIP'].includes(test.status)
            || test.subtests.some(subtest=>subtest.status==='SKIP'))
        || task.tests.some(test=>test.subtests.some(subtest=>subtest.status!=='PASS'))) {
        throw new Error('BLOCKED WinApp evidence contains an adverse or unclassified test outcome.');
    }
    const inventory=task.tests.map(test=>test.id).sort();
    if (new Set(inventory).size!==inventory.length
        || createHash('sha256').update(JSON.stringify(inventory)).digest('hex')
            !==WINAPP_BASELINE_INVENTORY_SHA256) {
        throw new Error('BLOCKED WinApp inventory differs from the exact A-specific baseline.');
    }
    const skips=task.tests.filter(test=>test.status==='SKIP')
        .map(test=>({id:test.id,status:test.status,reason:test.reason}))
        .sort((left,right)=>left.id<right.id?-1:left.id>right.id?1:0);
    const skipHash=createHash('sha256').update(JSON.stringify(skips)).digest('hex');
    const passCount=task.tests.filter(test=>test.status==='PASS').length;
    if (task.counts.skipped!==skips.length
        || task.counts.passed!==passCount
        || skipHash!==WINAPP_BASELINE_SKIP_SHA256) {
        throw new Error('BLOCKED WinApp skips differ from the exact A-specific environment baseline.');
    }
    if (variant!=='partitioned') {
        return {winapp_test_count:inventory.length,
            winapp_inventory_sha256:WINAPP_BASELINE_INVENTORY_SHA256,
            winapp_skip_sha256:skipHash,winapp_skip_count:skips.length,partition_count:null};
    }
    const proof=task.partition_proof;
    const partitions=task.partition_processes;
    if (!proof?.complete || !proof?.exact_union || !Array.isArray(partitions)
        || partitions.length!==proof.partition_count
        || !Array.isArray(proof.expected_test_ids)
        || !Array.isArray(proof.observed_test_ids)) {
        throw new Error('BLOCKED the WinApp partition report does not prove a complete canonical union.');
    }
    const expected=[...proof.expected_test_ids].sort();
    const observed=[...proof.observed_test_ids].sort();
    const partitionIds=[];
    for (const partition of partitions) {
        if (partition.exit_code!==0 || partition.timed_out
            || !partition.report_present || !partition.report_valid
            || !partition.report_successful || !partition.coverage_complete
            || !Array.isArray(partition.expected_test_ids)
            || !Array.isArray(partition.observed_test_ids)) {
            throw new Error('BLOCKED a WinApp child is failed, timed out or missing complete report evidence.');
        }
        const childExpected=[...partition.expected_test_ids].sort();
        const childObserved=[...partition.observed_test_ids].sort();
        if (new Set(childExpected).size!==childExpected.length
            || JSON.stringify(childExpected)!==JSON.stringify(childObserved)) {
            throw new Error('BLOCKED a WinApp child identity set is duplicated or incomplete.');
        }
        partitionIds.push(...childObserved);
    }
    const partitionUnion=[...partitionIds].sort();
    if (new Set(partitionIds).size!==partitionIds.length
        || JSON.stringify(partitionUnion)!==JSON.stringify(expected)
        || JSON.stringify(expected)!==JSON.stringify(observed)
        || JSON.stringify(inventory)!==JSON.stringify(expected)) {
        throw new Error('BLOCKED WinApp children do not form the complete disjoint canonical test identity set.');
    }
    return {winapp_test_count:inventory.length,
        winapp_inventory_sha256:WINAPP_BASELINE_INVENTORY_SHA256,
        winapp_skip_sha256:skipHash,winapp_skip_count:skips.length,
        partition_count:proof.partition_count};
}

/**
 * Require the production source checkout to retain the selected A/P identity and a clean tracked tree.
 * @param {string} sourceDir Candidate A checkout path.
 * @param {string} candidate Expected immutable candidate SHA.
 * @param {string} base Expected immutable direct parent P.
 * @param {Record<string,string>} env Runner environment for local Git verification.
 * @returns {void} Throws if A, P or tracked source bytes have changed.
 */
function verifyCandidate(sourceDir,candidate,base,env) {
    const head=requireCommand('git',['rev-parse','HEAD'],sourceDir,env);
    const parent=requireCommand('git',['rev-parse','HEAD^'],sourceDir,env);
    const dirty=requireCommand('git',['status','--porcelain','--untracked-files=all'],sourceDir,env);
    if (head!==candidate || parent!==base || dirty!=='') {
        throw new Error('BLOCKED portable experiment changed candidate identity or tracked source bytes.');
    }
}

/**
 * Require the helper checkout to match the workflow revision selected by the owner.
 * @param {string} toolsDir Workflow W checkout path.
 * @param {string} workflow Expected immutable W SHA.
 * @param {Record<string,string>} env Runner environment for local Git verification.
 * @returns {void} Throws if workflow helper bytes do not come from W.
 */
function verifyWorkflow(toolsDir,workflow,env) {
    const head=requireCommand('git',['rev-parse','HEAD'],toolsDir,env);
    if (head!==workflow) throw new Error('BLOCKED workflow tools checkout does not match W.');
}

/**
 * Run the selected portable owner shape and emit immutable evidence for the diagnostic run.
 * @returns {void} Writes the experiment record and step summary, then exits nonzero for any failed required command.
 */
function main() {
    const variant=required('PHP_GALLERY_EXPERIMENT_VARIANT');
    const candidate=required('PHP_GALLERY_EXPERIMENT_CANDIDATE');
    const base=required('PHP_GALLERY_EXPERIMENT_BASE');
    const workflow=required('PHP_GALLERY_EXPERIMENT_WORKFLOW');
    const workflowRef=required('PHP_GALLERY_EXPERIMENT_WORKFLOW_REF');
    const sampleId=required('PHP_GALLERY_EXPERIMENT_SAMPLE_ID');
    const event=required('GITHUB_EVENT_NAME');
    const repository=required('GITHUB_REPOSITORY');
    const ref=required('GITHUB_REF');
    const refType=required('GITHUB_REF_TYPE');
    const eventSha=required('GITHUB_SHA');
    const sourceDir=resolve(required('PHP_GALLERY_EXPERIMENT_CANDIDATE_DIR'));
    const toolsDir=resolve(required('PHP_GALLERY_EXPERIMENT_TOOLS_DIR'));
    if (!['monolithic','partitioned'].includes(variant)
        || !/^[a-f0-9]{40}$/.test(candidate)
        || !/^[a-f0-9]{40}$/.test(base)
        || candidate!==WINAPP_BASELINE_CANDIDATE_SHA
        || base!==WINAPP_BASELINE_SOURCE_BASE
        || !/^[a-f0-9]{40}$/.test(workflow)
        || !/^[A-Za-z0-9._-]+$/.test(sampleId)
        || sampleId.length>EXPERIMENT_SAMPLE_ID_MAX_LENGTH
        || event!=='workflow_dispatch'
        || repository!=='klusik/PHP_gallery'
        || refType!=='branch'
        || !/^refs\/heads\/feature\/.+/.test(ref)
        || eventSha!==workflow
        || !workflowRef.endsWith('@'+ref)) {
        throw new Error('BLOCKED portable experiment requires a known variant and exact A/P/W commits.');
    }
    const env={...process.env,
        PHP_GALLERY_AUDIT_CANDIDATE:candidate,
        PHP_GALLERY_SOURCE_BASE:base,
        PHP_GALLERY_PORTABLE_OWNER:'portable-node-winapp',
        PHP_GALLERY_BROWSER:'disabled',
        GALLERY_WORKFLOW_BROWSER:'disabled',
        PHP_GALLERY_REQUIRE_PILLOW:'1',
    };
    verifyCandidate(sourceDir,candidate,base,env);
    verifyWorkflow(toolsDir,workflow,env);
    const commands=variant==='monolithic'
        ? [['--profile=portable']]
        : [['--suite=node-full'],['--suite=winapp-partitioned']];
    const outcomes=[];
    let failed=false;
    let combinedTasks=[];
    for (let index=0;index<commands.length;index++) {
        const command=commands[index];
        const started=performance.now();
        const child=spawnSync('php',['scripts/audit.php',...command],{
            cwd:sourceDir,
            env:{...env,PHP_GALLERY_PYTHON:required('PHP_GALLERY_PYTHON')},
            stdio:'inherit',
            shell:false,
        });
        const status=child.error ? 1 : child.status ?? 1;
        const duration=(performance.now()-started)/1000;
        failed ||= status!==0;
        const label=variant+'-'+String(index+1);
        let report=null;
        try {
            report=retainAuditReport(sourceDir,toolsDir,label);
        } catch (error) {
            failed=true;
            outcomes.push({command,status,duration_seconds:duration,
                report_error:String(error)});
            continue;
        }
        combinedTasks.push(...report.tasks);
        outcomes.push({command,status,duration_seconds:duration,report});
    }
    let coverage=null;
    try {
        coverage=verifyPortableEvidence(variant,{tasks:combinedTasks});
    } catch (error) {
        failed=true;
        outcomes.push({evidence_error:String(error)});
    }
    verifyCandidate(sourceDir,candidate,base,env);
    const metadata={
        schema_version:1,
        experiment:'issue-476-portable-winapp',
        scope:'portable-only diagnostic; this is not FULL qualification',
        variant,
        candidate_sha:candidate,
        source_base:base,
        workflow_sha:workflow,
        workflow_ref:workflowRef,
        sample_id:sampleId,
        repository,
        run_id:process.env.GITHUB_RUN_ID ?? '',
        run_attempt:process.env.GITHUB_RUN_ATTEMPT ?? '',
        ref:process.env.GITHUB_REF ?? '',
        runner:{os:process.env.RUNNER_OS ?? '',image_os:process.env.ImageOS ?? '',image_version:process.env.ImageVersion ?? ''},
        tools:{php:capture('php',['-v'],sourceDir,env).split('\n')[0],
            node:capture('node',['--version'],toolsDir,env),
            python:capture(required('PHP_GALLERY_PYTHON'),['--version'],sourceDir,env),
            python_cache:capture(required('PHP_GALLERY_PYTHON'),['-m','pip','cache','info'],sourceDir,env)},
        node_tests_required:true,
        verified_coverage:coverage,
        outcomes,
    };
    const reportPath=join(toolsDir,'issue-476-portable-experiment.json');
    writeFileSync(reportPath,JSON.stringify(metadata,null,2)+'\n');
    appendFileSync(process.env.GITHUB_STEP_SUMMARY,
        '## Issue 476 portable WinApp experiment\n\n'
        +'Scope: portable diagnostic only; not FULL qualification.\n\n'
        +`- Variant: ${variant}\n- A: ${candidate}\n- P: ${base}\n- W: ${workflow}\n`
        +`- Workflow run/attempt: ${metadata.run_id}/${metadata.run_attempt}\n`
        +`- Sample: ${sampleId}\n`
        +`- Verified coverage signatures: ${JSON.stringify(coverage)}\n`
        +`- Required commands: ${outcomes.map(outcome=>outcome.command.join(' ')+` (exit ${outcome.status})`).join('; ')}\n`
        +`- Evidence: experiment-tools/issue-476-portable-experiment.json\n`);
    if (failed) process.exitCode=1;
}

main();
