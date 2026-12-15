/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/log_capacity_incident_replay.mjs
 * Module Type: Manual Read-only Incident Replay
 * Purpose: Replay historical capacity applicability decisions under immutable authorities.
 * Responsibilities:
 *   - Re-evaluate the exact original, retry and registry-only sources without hosted calls
 *   - Prove archive/export input equivalence while retaining per-path evidence
 *   - Optionally verify recorded provider run and artifact metadata from a supplied evidence directory
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {copyFileSync,existsSync,readFileSync,mkdtempSync,mkdirSync,rmSync,writeFileSync} from 'node:fs';
import {resolve,join} from 'node:path';
import {tmpdir} from 'node:os';
import {spawnSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {
    qualifyLogCapacity,
    readCapacityImpact,
    readEquivalentCapacityInputs,
} from '../.github/scripts/develop-log-capacity.mjs';

/** Immutable commits and provider runs for the original incident and repaired retry.
 * Type: Object with one base commit and a list of typed incident scenario records.
 * Units: Git SHA-1 commit IDs, decimal GitHub run/artifact IDs, and conclusion labels.
 * Scope: Exact historical cases consumed only by this manual read-only replay.
 * Consumers: verifyHistoricalScenario and replayScenario.
 * Rationale: Keep the exact original/retry identities in the harness, not in production policy.
 * @type {{base:string,scenarios:Array<{name:string,candidate:string,integrationRun:string,capacityRun:string,impactArtifact:string,integrationConclusion:string}>}}
 */
const INCIDENT=Object.freeze({
    base:'04008c5feee1cb00b70816dac218df2a85abbb1e',
    scenarios:Object.freeze([
        Object.freeze({name:'original',candidate:'61e520462b42730def479d40cf84b40b01242e2d',
            integrationRun:'48637917190',capacityRun:'48638618518',impactArtifact:'16453098223',
            integrationConclusion:'failure'}),
        Object.freeze({name:'retry',candidate:'2b9d8d46302cfeba3a3edca6cf2c6cc0eb6fe896',
            integrationRun:'48642810507',capacityRun:'48643245099',impactArtifact:'16456492109',
            integrationConclusion:'success'}),
    ]),
});

/** Complete mandatory owner and database-engine set for the historical capacity runs.
 * Type: string array of owner/engine identity pairs.
 * Units: One owner and one database engine per entry; engine labels include version.
 * Scope: The six retained artifacts in each original capacity run.
 * Consumers: verifyHistoricalScenario.
 * Rationale: Detect missing or duplicate owner/engine evidence in the historical matrix.
 * @type {string[]}
 */
const CAPACITY_MATRIX=Object.freeze([
    'archive/mariadb:10.11','archive/mariadb:11.4','archive/mysql:8.4',
    'export/mariadb:10.11','export/mariadb:11.4','export/mysql:8.4',
]);

/** Maximum uncompressed original artifact entry captured by this manual replay.
 * Type: Safe-integer Node.js output-buffer ceiling.
 * Units: Bytes (8 MiB).
 * Scope: Original Actions ZIP entries parsed by the read-only incident replay.
 * Consumers: unzipEntry.
 * Rationale: The retained impact report exceeds Node's default child-process output buffer.
 * @type {number}
 */
const INCIDENT_ZIP_ENTRY_MAX_BYTES=8*1024*1024;

/** Maximum JSON selection emitted by a classifier subprocess.
 * Type: Safe-integer Node.js output-buffer ceiling.
 * Units: Bytes (4 MiB).
 * Scope: Temporary immutable-base and synthetic-candidate classifier replays.
 * Consumers: evaluateClassifier.
 * Rationale: Preserve complete changed-path evidence from the classifier.
 * @type {number}
 */
const INCIDENT_REPLAY_OUTPUT_MAX_BYTES=4*1024*1024;

/** Parse optional historical provider-evidence directories and issue 490 mode.
 * @param {string[]} argv Command-line arguments following the script path.
 * @returns {{evidenceDir:string|null,issue490EvidenceDir:string|null,issue490OriginalOnly:boolean,help:boolean}} Evidence paths, replay mode and help request.
 */
function parseArguments(argv) {
    let evidenceDir=null;
    let issue490EvidenceDir=null;
    let issue490OriginalOnly=false;
    let help=false;
    for (let index=0;index<argv.length;index++) {
        const argument=argv[index];
        if (argument==='--help' || argument==='-h') {
            help=true;
            continue;
        }
        if (argument==='--evidence-dir' && typeof argv[index+1]==='string'
            && !argv[index+1].startsWith('-')) {
            if (evidenceDir!==null) throw new Error('BLOCKED --evidence-dir may be supplied only once.');
            evidenceDir=resolve(argv[++index]);
            continue;
        }
        if (argument==='--issue-490-evidence-dir' && typeof argv[index+1]==='string'
            && !argv[index+1].startsWith('-')) {
            if (issue490EvidenceDir!==null) throw new Error('BLOCKED --issue-490-evidence-dir may be supplied only once.');
            issue490EvidenceDir=resolve(argv[++index]);
            continue;
        }
        if (argument==='--issue-490-original-only') {
            if (issue490OriginalOnly) throw new Error('BLOCKED --issue-490-original-only may be supplied only once.');
            issue490OriginalOnly=true;
            continue;
        }
        throw new Error('BLOCKED unsupported incident replay argument: '+argument+'.');
    }
    if (issue490OriginalOnly && issue490EvidenceDir===null) {
        throw new Error('BLOCKED --issue-490-original-only requires --issue-490-evidence-dir.');
    }
    return {evidenceDir,issue490EvidenceDir,issue490OriginalOnly,help};
}

/** Read one required evidence file as a JSON object.
 * @param {string} path Absolute path to a supplied JSON transport file.
 * @returns {Record<string,unknown>} Parsed JSON object.
 */
function readJson(path) {
    const value=JSON.parse(readFileSync(path,'utf8'));
    if (!value || typeof value!=='object' || Array.isArray(value)) {
        throw new Error('BLOCKED historical incident evidence is not a JSON object: '+path+'.');
    }
    return value;
}

/** Extract one named member from an original artifact ZIP without shell evaluation.
 * @param {string} path Absolute path to one downloaded provider ZIP.
 * @param {string} entry Exact expected ZIP entry.
 * @returns {string} UTF-8 entry contents.
 */
function unzipEntry(path,entry) {
    const result=spawnSync('unzip',['-p',path,entry],{encoding:'utf8',
        maxBuffer:INCIDENT_ZIP_ENTRY_MAX_BYTES});
    if (result.error || result.status!==0 || typeof result.stdout!=='string') {
        throw new Error('BLOCKED historical provider artifact entry is unavailable: '+entry+'.');
    }
    return result.stdout;
}

/** Verify an original provider artifact's bytes against its REST artifact digest.
 * @param {string} evidenceDir Absolute directory containing actions-metadata.json and artifacts/.
 * @param {Record<string,unknown>} artifact Provider artifact metadata with id and digest.
 * @returns {string} Absolute path to the digest-verified ZIP.
 */
function verifyArtifactZip(evidenceDir,artifact) {
    const id=String(artifact.id ?? '');
    if (!/^[1-9]\d*$/.test(id) || !/^sha256:[a-f0-9]{64}$/.test(String(artifact.digest ?? ''))) {
        throw new Error('BLOCKED provider artifact ID or digest is malformed.');
    }
    const path=resolve(evidenceDir,'artifacts',id+'.zip');
    const actual='sha256:'+createHash('sha256').update(readFileSync(path)).digest('hex');
    if (actual!==artifact.digest) throw new Error('BLOCKED provider artifact digest mismatch: '+id+'.');
    return path;
}

/** Find one exact Actions run in the recorded REST response collection.
 * @param {Record<string,unknown>} metadata Parsed actions-metadata.json object.
 * @param {string} runId Immutable GitHub Actions run ID.
 * @returns {Record<string,unknown>} Run metadata, jobs and selected artifacts.
 */
function findRun(metadata,runId) {
    const runs=Array.isArray(metadata.runs) ? metadata.runs : [];
    const value=runs.find(row=>String(row?.run?.id ?? '')===runId);
    if (!value) throw new Error('BLOCKED provider metadata is missing run '+runId+'.');
    return value;
}

/** Return whole elapsed seconds only for an actually started and completed job.
 * @param {Record<string,unknown>} job Original Actions job metadata.
 * @returns {number|null} Nonnegative elapsed seconds, or null for a skipped placeholder.
 */
function jobSeconds(job) {
    const start=Date.parse(String(job.started_at ?? ''));
    const end=Date.parse(String(job.completed_at ?? ''));
    if (!Number.isFinite(start) || !Number.isFinite(end) || end<start) return null;
    return Math.round((end-start)/1000);
}

/** Build the retained timing and source record for one historical provider attempt.
 * @param {Record<string,unknown>} metadata Complete bounded Actions REST metadata.
 * @param {{name:string,candidate:string,integrationRun:string,capacityRun:string,impactArtifact:string,integrationConclusion:string}} scenario Exact incident scenario descriptor.
 * @param {string} evidenceDir Directory containing provider artifacts downloaded earlier.
 * @returns {Record<string,unknown>} Verified historical outcomes, path report and elapsed/job timing.
 */
function verifyHistoricalScenario(metadata,scenario,evidenceDir) {
    const integration=findRun(metadata,scenario.integrationRun);
    const capacity=findRun(metadata,scenario.capacityRun);
    const integrationRun=integration.run;
    const capacityRun=capacity.run;
    assert.equal(integrationRun.head_sha,INCIDENT.base,'trusted integration workflow revision');
    assert.equal(integrationRun.conclusion,scenario.integrationConclusion,'historical integration conclusion');
    assert.equal(integrationRun.attempt,1,'historical integration attempt');
    assert.equal(capacityRun.head_sha,scenario.candidate,'historical capacity candidate');
    assert.equal(capacityRun.conclusion,'success','historical capacity run conclusion');
    assert.equal(capacityRun.attempt,1,'historical capacity attempt');
    assert.equal(capacityRun.event,'workflow_dispatch','historical capacity dispatch event');

    const integrationArtifacts=Array.isArray(integration.artifacts) ? integration.artifacts : [];
    const impactArtifact=integrationArtifacts.find(row=>String(row.id)===scenario.impactArtifact);
    assert.ok(impactArtifact,'historical impact artifact identity');
    assert.equal(impactArtifact.expired,false,'historical decision artifact retention');
    const impactZip=verifyArtifactZip(evidenceDir,impactArtifact);
    const impactReport=JSON.parse(unzipEntry(impactZip,'log-capacity-impact.json'));
    const analysis=impactReport.analysis;
    const receipt=impactReport.receipt;
    assert.equal(analysis.base_sha,INCIDENT.base,'historical impact base');
    assert.equal(analysis.candidate_sha,scenario.candidate,'historical impact candidate');
    assert.deepEqual(analysis.decisions,{archive:'required',export:'required'},'original classifier decision');
    assert.equal(receipt.workflow_run,scenario.capacityRun,'selected provider capacity run');
    assert.equal(receipt.workflow_attempt,'1','selected provider capacity attempt');
    assert.equal(receipt.impact.dispatch,'new_run','historical capacity evidence disposition');
    assert.equal(receipt.impact.capacity_jobs_dispatched,6,'historical capacity dispatch count');

    const capacityArtifacts=Array.isArray(capacity.artifacts) ? capacity.artifacts : [];
    const profileArtifacts=capacityArtifacts.filter(row=>String(row.name ?? '').startsWith('log-capacity-'));
    assert.equal(profileArtifacts.length,6,'complete historical owner and engine artifact set');
    const identities=new Set();
    const capacityProofs=[];
    for (const artifact of profileArtifacts) {
        assert.equal(artifact.expired,false,'historical raw capacity artifact retention');
        const path=verifyArtifactZip(evidenceDir,artifact);
        const latest=JSON.parse(unzipEntry(path,'latest.json'));
        const attestation=JSON.parse(unzipEntry(path,'log-capacity-attestation.json'));
        const task=latest.tasks?.[0];
        const identity=attestation.owner+'/'+attestation.engine;
        identities.add(identity);
        assert.equal(attestation.workflow_run,scenario.capacityRun,'capacity attestation run');
        assert.equal(attestation.workflow_attempt,'1','capacity attestation attempt');
        assert.equal(attestation.source_sha,scenario.candidate,'capacity attestation candidate');
        assert.equal(attestation.base_sha,INCIDENT.base,'capacity attestation base');
        assert.equal(attestation.status,'PASS','capacity attestation status');
        // Historical structural literal: the issue's retained full-scale workload.
        assert.equal(attestation.workload,200000,'full-scale workload identity');
        assert.equal(latest.status,'PASS','original central audit report status');
        assert.equal(task?.status,'PASS','original capacity task status');
        // Historical structural literal: count of the rows accounted by that original test.
        assert.equal(task?.details?.tests?.[0]?.metrics?.verified_capacity_rows,200000,
            'original test row accounting');
        assert.deepEqual(task?.details?.execution_inventory?.[0]?.arguments,['--capacity'],
            'original capacity invocation');
        capacityProofs.push({artifact_id:artifact.id,name:artifact.name,owner:attestation.owner,
            engine:attestation.engine,artifact_sha256:artifact.digest,artifact_sha256_verified:true,
            report_sha256:attestation.report_sha256,test:task.details.tests[0].name,
            test_seconds:task.details.tests[0].duration_seconds});
    }
    assert.equal(identities.size,CAPACITY_MATRIX.length,'unique archive/export engines');
    assert.deepEqual([...identities].sort(),[...CAPACITY_MATRIX].sort(),'complete six-owner engine matrix');

    const jobs=Array.isArray(integration.jobs) ? integration.jobs : [];
    const gate=jobs.find(job=>job.name==='Verify applicable log capacity');
    const full=jobs.find(job=>String(job.name).includes('Complete required CI matrix'));
    assert.ok(gate && full,'historical integration gate and matrix jobs');
    assert.equal(gate.conclusion,'success','historical capacity gate conclusion');
    assert.equal(full.conclusion,scenario.integrationConclusion==='failure'?'failure':'success',
        'historical ordinary required matrix conclusion');
    const gateSeconds=jobSeconds(gate),fullSeconds=jobSeconds(full);
    assert.ok(gateSeconds!==null && fullSeconds!==null,'historical job timing');
    const capacityJobs=(Array.isArray(capacity.jobs) ? capacity.jobs : [])
        .filter(job=>String(job.name).startsWith('Log capacity archive /')
            || String(job.name).startsWith('Log capacity export /'));
    assert.equal(capacityJobs.length,6,'historical capacity job matrix');
    assert.ok(capacityJobs.every(job=>job.conclusion==='success'),'all original capacity jobs passed');
    const capacityRunnerSeconds=capacityJobs.map(jobSeconds).filter(value=>value!==null)
        .reduce((sum,value)=>sum+value,0);
    const validation=capacity.jobs.find(job=>job.name==='Validate isolated capacity dispatch');
    const validationSeconds=validation ? jobSeconds(validation) : null;
    const matrixFinish=Date.parse(String(full.completed_at));
    const gateFinish=Date.parse(String(gate.completed_at));
    const runStart=Date.parse(String(integrationRun.run_started_at));
    const runEnd=Date.parse(String(integrationRun.updated_at));
    return {
        scenario:scenario.name,
        provenance:'recorded_api_metadata_and_original_zip_sha256_verified',
        provenance_note:'Artifact bytes match the digests in the supplied recorded API metadata; the replay itself performs no hosted reads.',
        source:{base_sha:analysis.base_sha,candidate_sha:analysis.candidate_sha},
        integration:{run_id:scenario.integrationRun,attempt:integrationRun.attempt,
            conclusion:integrationRun.conclusion,impact_artifact_id:impactArtifact.id,
            impact_artifact_sha256:impactArtifact.digest,
            old_decisions:analysis.decisions,old_capacity_run_id:receipt.workflow_run,
            old_capacity_dispatch:receipt.impact.dispatch,
            capacity_jobs_dispatched:receipt.impact.capacity_jobs_dispatched,
            per_path:analysis.changes,
            gate_job:{id:gate.id,elapsed_seconds:gateSeconds},
            full_matrix_job:{id:full.id,elapsed_seconds:fullSeconds},
            delay_after_matrix_seconds:Math.max(0,Math.round((gateFinish-matrixFinish)/1000)),
            elapsed_seconds:Math.round((runEnd-runStart)/1000)},
        capacity:{run_id:scenario.capacityRun,attempt:capacityRun.attempt,
            conclusion:capacityRun.conclusion,job_ids:capacityJobs.map(job=>job.id),
            capacity_runner_seconds:capacityRunnerSeconds,
            validation_job:{id:validation?.id ?? null,elapsed_seconds:validationSeconds},
            proofs:capacityProofs},
    };
}

/** Read the tracked issue 490 audit fixture.
 * @returns {Record<string,unknown>} Exact historical bases, candidates, provider runs and artifact commitments.
 */
function readIssue490Fixture() {
    const scriptDirectory=fileURLToPath(new URL('.',import.meta.url));
    const fixture=readJson(resolve(scriptDirectory,'fixtures/log_capacity_490_history.json'));
    assert.equal(fixture.repository,'klusik/PHP_gallery','issue 490 evidence repository');
    assert.equal(fixture.schema_version,1,'issue 490 evidence fixture version');
    return fixture;
}

/** Keep only capacity-relevant and unresolved changed paths in replay output.
 * @param {Array<Record<string,unknown>>} changes Full immutable base/candidate change report.
 * @returns {Array<{path:string,classification:string,reason:string,owners:string[]}>} Relevant path evidence.
 */
function relevantImpactPaths(changes) {
    return changes.filter(change=>change.classification==='classified'
        || change.classification==='unknown').map(change=>({path:change.path,
        classification:change.classification,reason:change.reason,owners:change.owners}));
}

/** Verify one retained issue 490 impact report and its six matrix artifacts.
 * @param {Record<string,unknown>} scenario Tracked historical run, decision and lane commitments.
 * @param {string} evidenceDir Directory containing original artifacts/<id>.zip provider bytes.
 * @returns {Record<string,unknown>} Authenticated decision, dispatch, lane and timing observations.
 */
function verifyIssue490Scenario(scenario,evidenceDir) {
    const integration=scenario.integration;
    if (scenario.name==='issue-519') {
        const artifact=integration.impact_artifact;
        const planZip=verifyArtifactZip(evidenceDir,{id:artifact.id,digest:artifact.provider_digest});
        const raw=JSON.parse(unzipEntry(planZip,'log-capacity-impact.json'));
        assert.equal(raw.analysis.base_sha,scenario.base_sha,'issue-519 plan base SHA');
        assert.equal(raw.analysis.candidate_sha,scenario.candidate_sha,'issue-519 plan candidate SHA');
        assert.deepEqual(raw.analysis.decisions,integration.impact_decisions,'issue-519 plan confirms frozen owner decisions');
        assert.deepEqual(raw.analysis.unresolved_paths,[],'issue-519 plan has no unresolved paths');
        assert.deepEqual(raw.analysis.required_owners,['archive','export'],'issue-519 plan identifies both original owners');
        assert.equal(raw.observations.new_capacity_runs,0,'issue-519 plan predates dispatch');
        assert.deepEqual(raw.analysis.changes.filter(change=>change.owners?.length).map(change=>[change.path,change.reason]),
            Object.entries(integration.original_reasons),'issue-519 original plan records the exact four frozen classifier reasons');
        return {scenario:scenario.name,source:'digest-verified provider plan',plan_sha256:artifact.provider_digest,
            decisions:raw.analysis.decisions,unresolved_paths:raw.analysis.unresolved_paths,
            plan_time_capacity_runs:raw.observations.new_capacity_runs,
            cancelled_integration_capacity_runs:integration.capacity_runs};
    }
    assert.equal(integration.event,'workflow_dispatch',scenario.name+' integration provider event');
    assert.equal(integration.status,'completed',scenario.name+' integration provider status');
    assert.equal(integration.conclusion,'success',scenario.name+' integration provider conclusion');
    assert.equal(integration.attempt,1,scenario.name+' integration provider attempt');
    const impactArtifact=integration.impact_artifact;
    const impactZip=verifyArtifactZip(evidenceDir,{id:impactArtifact.id,digest:impactArtifact.provider_digest});
    assert.equal(impactArtifact.expired,false,scenario.name+' impact artifact retained');
    assert.equal(impactArtifact.provider_digest,'sha256:'+impactArtifact.verified_sha256,
        scenario.name+' impact provider digest matches downloaded bytes');
    assert.equal(readFileSync(impactZip).byteLength,impactArtifact.size_bytes,
        scenario.name+' impact provider byte size');
    const impact=JSON.parse(unzipEntry(impactZip,'log-capacity-impact.json'));
    assert.equal(impact.analysis.base_sha,scenario.base_sha,scenario.name+' historical base');
    assert.equal(impact.analysis.candidate_sha,scenario.candidate_sha,scenario.name+' historical candidate');
    assert.deepEqual(impact.analysis.decisions,integration.impact_decisions,
        scenario.name+' original raw classifier decisions');
    assert.deepEqual(impact.analysis.unresolved_paths,integration.unresolved_paths,
        scenario.name+' original unresolved path set');
    assert.deepEqual(impact.analysis.changes.filter(change=>change.classification==='classified'
        || change.classification==='unknown').map(change=>({path:change.path,
        classification:change.classification,reason:change.reason,owners:change.owners})),
    integration.changed_paths,scenario.name+' original selected and unresolved paths');
    assert.equal(impact.receipt.decision,'verified',scenario.name+' capacity receipt verified');
    assert.equal(impact.receipt.impact.capacity_jobs_dispatched,6,
        scenario.name+' original dispatched capacity jobs');
    assert.equal(impact.receipt.impact.sha256,integration.receipt.sha256,
        scenario.name+' original impact receipt digest');
    assert.deepEqual(impact.receipt.results.map(result=>result.owner),['archive','export'],
        scenario.name+' original owner results');
    assert.deepEqual(impact.receipt.results.map(result=>({owner:result.owner,
        decision:result.decision,method:result.method,input_fingerprint:result.input_fingerprint,
        workflow_run:String(result.origin.workflow_run),workflow_attempt:Number(result.origin.workflow_attempt),
        workflow_sha:result.origin.workflow_sha,workflow_path:result.origin.workflow_path,
        event:result.origin.event,artifact_ids:result.origin.artifacts.map(row=>String(row.artifact_id))})),
    integration.receipt.results,scenario.name+' provider receipt and original dispatch metadata');

    const dispatchRuns=new Set();
    const matrixIdentities=new Set();
    const matrixJobIds=new Set();
    const jobSeconds=[];
    const proofs=[];
    assert.equal(scenario.capacity.length,6,scenario.name+' six retained lane records');
    for (const lane of scenario.capacity) {
        const run=lane.workflow_run;
        const identity=lane.owner+'/'+lane.engine;
        dispatchRuns.add(run);
        assert.equal(lane.artifact.expired,false,scenario.name+' lane artifact retained');
        assert.equal(lane.artifact.provider_digest,'sha256:'+lane.artifact.verified_sha256,
            scenario.name+' lane provider digest matches downloaded bytes');
        const zip=verifyArtifactZip(evidenceDir,{id:lane.artifact.id,digest:lane.artifact.provider_digest});
        assert.equal(readFileSync(zip).byteLength,lane.artifact.size_bytes,
            identity+' original provider byte size');
        const attestation=JSON.parse(unzipEntry(zip,'log-capacity-attestation.json'));
        const latest=JSON.parse(unzipEntry(zip,'latest.json'));
        const task=latest.tasks?.[0];
        const test=task?.details?.tests?.[0];
        matrixIdentities.add(identity);
        matrixJobIds.add(lane.job.id);
        assert.equal(lane.job.conclusion,'success',identity+' provider job result');
        assert.ok(lane.job.name.startsWith('Log capacity '+lane.owner+' /'),
            identity+' exact owner/engine job name');
        assert.equal(attestation.owner,lane.owner,identity+' attested owner');
        assert.equal(attestation.engine,lane.engine,identity+' attested engine');
        assert.equal(String(attestation.workflow_run),run,identity+' attested run');
        assert.equal(Number(attestation.workflow_attempt),lane.workflow_attempt,identity+' attested attempt');
        assert.equal(attestation.source_sha,scenario.candidate_sha,identity+' exact candidate');
        assert.equal(attestation.base_sha,scenario.base_sha,identity+' exact base');
        assert.equal(attestation.status,'PASS',identity+' original attestation result');
        assert.equal(attestation.workload,200000,identity+' original full workload');
        assert.equal(latest.status,'PASS',identity+' original audit report');
        assert.equal(task?.status,'PASS',identity+' original test result');
        assert.equal(test?.metrics?.verified_capacity_rows,200000,identity+' verified row count');
        assert.deepEqual(task?.details?.execution_inventory?.[0]?.arguments,['--capacity'],
            identity+' explicit capacity invocation');
        assert.equal(test?.duration_seconds,lane.report.test_seconds,identity+' measured test seconds');
        assert.equal(test?.name,lane.report.test_name,identity+' test owner');
        assert.equal(attestation.report_sha256,lane.report.report_sha256,identity+' report digest');
        assert.equal(lane.job.id.length>0,true,identity+' provider job identity');
        jobSeconds.push(lane.job.elapsed_seconds);
        proofs.push({owner:lane.owner,engine:lane.engine,run_id:run,job_id:lane.job.id,
            artifact_id:lane.artifact.id,artifact_sha256:lane.artifact.verified_sha256,
            test_seconds:test.duration_seconds,job_seconds:lane.job.elapsed_seconds,
            verified_rows:test.metrics.verified_capacity_rows});
    }
    assert.equal(matrixIdentities.size,CAPACITY_MATRIX.length,scenario.name+' complete six-lane set');
    assert.equal(matrixJobIds.size,6,scenario.name+' six distinct matrix jobs');
    assert.deepEqual([...matrixIdentities].sort(),[...CAPACITY_MATRIX].sort(),
        scenario.name+' archive/export engine matrix');
    assert.equal(dispatchRuns.size,integration.distinct_capacity_workflow_dispatches,
        scenario.name+' distinct dispatched workflow runs');
    assert.equal(dispatchRuns.size,2,scenario.name+' two owner workflow dispatches');
    assert.equal(scenario.capacity_runs.length,2,scenario.name+' two capacity workflow run records');
    for (const run of scenario.capacity_runs) {
        assert.equal(run.event,'workflow_dispatch',scenario.name+' capacity provider dispatch event');
        assert.equal(run.status,'completed',scenario.name+' capacity workflow completion');
        assert.equal(run.conclusion,'success',scenario.name+' capacity workflow conclusion');
        assert.equal(run.attempt,1,scenario.name+' capacity workflow attempt');
        assert.equal(run.head_sha,scenario.candidate_sha,scenario.name+' capacity workflow candidate');
    }
    assert.equal([...dispatchRuns].sort().join(','),integration.dispatched_capacity_runs.sort().join(','),
        scenario.name+' gate receipt and provider run IDs agree');
    assert.deepEqual([...new Set(impact.receipt.results.map(result=>String(result.origin.workflow_run)))].sort(),
        [...dispatchRuns].sort(),scenario.name+' authenticated receipt runs match provider dispatches');
    for (const result of impact.receipt.results) {
        const laneIds=scenario.capacity.filter(lane=>lane.owner===result.owner
            && lane.workflow_run===String(result.origin.workflow_run))
            .map(lane=>lane.artifact.id).sort();
        assert.deepEqual(result.origin.artifacts.map(artifact=>String(artifact.artifact_id)).sort(),laneIds,
            scenario.name+' '+result.owner+' receipt artifact and owner lane identities');
    }
    assert.equal(integration.gate_job.conclusion,'success',scenario.name+' integration capacity gate');
    assert.equal(integration.required_matrix_job.conclusion,'success',scenario.name+' required FULL matrix');
    return {scenario:scenario.name,base_sha:scenario.base_sha,candidate_sha:scenario.candidate_sha,
        impact_zip_sha256:impactArtifact.verified_sha256,decisions:impact.analysis.decisions,
        unresolved_paths:impact.analysis.unresolved_paths,capacity_jobs_dispatched:6,
        distinct_capacity_workflow_dispatches:dispatchRuns.size,
        lane_job_seconds:jobSeconds.reduce((total,seconds)=>total+seconds,0),proofs};
}

/** Authenticate the retained positive reuse observation without calling it a new PASS.
 * @param {Record<string,unknown>} fixture Tracked issue 490 evidence fixture.
 * @param {string} evidenceDir Directory containing immutable issue 510/513 original ZIP bytes.
 * @returns {Record<string,unknown>} Verified reuse origin, zero-dispatch observation and provenance.
 */
function verifyIssue490Reuse(fixture,evidenceDir) {
    const reuse=fixture.positive_reuse;
    const artifact=reuse.impact_artifact;
    assert.equal(reuse.integration.status,'completed','positive reuse integration provider status');
    assert.equal(reuse.integration.conclusion,'success','positive reuse integration provider conclusion');
    assert.equal(reuse.integration.attempt,1,'positive reuse integration provider attempt');
    assert.equal(artifact.expired,false,'positive reuse artifact retained');
    assert.equal(artifact.provider_digest,'sha256:'+artifact.verified_sha256,
        'positive reuse provider digest matches downloaded bytes');
    const zip=verifyArtifactZip(evidenceDir,{id:artifact.id,digest:artifact.provider_digest});
    const impact=JSON.parse(unzipEntry(zip,'log-capacity-impact.json'));
    assert.equal(impact.analysis.base_sha,reuse.base_sha,'positive reuse immutable base');
    assert.equal(impact.analysis.candidate_sha,reuse.candidate_sha,'positive reuse sibling candidate');
    assert.deepEqual(impact.analysis.decisions,reuse.impact_decisions,'positive reuse raw classifier decisions');
    assert.equal(readFileSync(zip).byteLength,artifact.size_bytes,'positive reuse artifact byte size');
    assert.equal(impact.receipt.impact.capacity_jobs_dispatched,0,'positive reuse new dispatch count');
    assert.equal(impact.receipt.impact.sha256,reuse.receipt.sha256,'positive reuse receipt digest');
    assert.equal(reuse.capacity_workflow_dispatches,0,'positive reuse provider dispatch count');
    assert.deepEqual(impact.receipt.results.map(result=>result.decision),
        ['applicable_reused','applicable_reused'],'positive reuse owner decisions');
    assert.ok(impact.receipt.results.every(result=>result.method==='retained'),
        'positive reuse retained-evidence method');
    assert.deepEqual(impact.receipt.results.map(result=>({owner:result.owner,decision:result.decision,
        method:result.method,input_fingerprint:result.input_fingerprint,
        origin_candidate_sha:result.origin.candidate_sha,origin_base_sha:result.origin.base_sha,
        workflow_run:String(result.origin.workflow_run),workflow_attempt:Number(result.origin.workflow_attempt),
        artifact_ids:result.origin.artifacts.map(row=>String(row.artifact_id))})),reuse.receipt.results,
    'positive reuse original provenance and artifact links');
    assert.ok(reuse.jobs.dispatch_validation.conclusion==='skipped'
        && reuse.jobs.capacity_matrix_placeholder.conclusion==='skipped',
    'positive reuse did not create an integration capacity matrix');
    return {candidate_sha:reuse.candidate_sha,decision:'applicable_reused',new_capacity_workflow_dispatches:0,
        origin_capacity_runs:[...new Set(impact.receipt.results.map(result=>result.origin.workflow_run))],
        new_pass:false,impact_zip_sha256:artifact.verified_sha256};
}

/** Prepare a temporary repository whose checked-out source is one immutable Git archive.
 * @param {string} repositoryRoot Working repository root supplying its immutable Git object database.
 * @param {string} baseSha Exact base commit to archive and use as the temporary HEAD.
 * @returns {{temporaryRoot:string,sourceRoot:string}} Temporary repository and archived source paths.
 */
function prepareArchivedBase(repositoryRoot,baseSha) {
    const temporaryRoot=mkdtempSync(join(tmpdir(),'php-gallery-490-base-'));
    const archive=join(temporaryRoot,'base.tar');
    const run=(command,args,options={})=>{
        const result=spawnSync(command,args,{cwd:temporaryRoot,encoding:'utf8',...options});
        if (result.error || result.status!==0) {
            throw new Error('BLOCKED immutable base replay command failed: '+command+' '+args.join(' '));
        }
        return result.stdout ?? '';
    };
    try {
        const archived=spawnSync('git',['archive','--format=tar','--output',archive,baseSha],
            {cwd:repositoryRoot,encoding:'utf8'});
        if (archived.error || archived.status!==0) throw new Error('BLOCKED immutable base archive failed.');
        mkdirSync(join(temporaryRoot,'source'));
        run('tar',['-xf',archive,'-C',join(temporaryRoot,'source')]);
        const sourceRoot=join(temporaryRoot,'source');
        run('git',['init','-q'],{cwd:sourceRoot});
        const objects=resolve(repositoryRoot,run('git',['rev-parse','--git-path','objects'],
            {cwd:repositoryRoot}).trim());
        mkdirSync(join(sourceRoot,'.git','objects','info'),{recursive:true});
        writeFileSync(join(sourceRoot,'.git','objects','info','alternates'),objects+'\n');
        // Alternates share objects, but Git still needs the originating
        // checkout's shallow boundaries to walk the available history.
        const shallow=resolve(repositoryRoot,run('git',['rev-parse','--git-path','shallow'],
            {cwd:repositoryRoot}).trim());
        if (existsSync(shallow)) copyFileSync(shallow,join(sourceRoot,'.git','shallow'));
        run('git',['update-ref','refs/heads/immutable-base',baseSha],{cwd:sourceRoot});
        run('git',['symbolic-ref','HEAD','refs/heads/immutable-base'],{cwd:sourceRoot});
        return {temporaryRoot,sourceRoot};
    } catch (error) {
        rmSync(temporaryRoot,{recursive:true,force:true});
        throw error;
    }
}

/** Run one classifier module in a selected temporary Git repository.
 * @param {string} modulePath Absolute or cwd-relative ES module path exporting readCapacityImpact.
 * @param {string} workingDirectory Git repository where base and candidate commits exist.
 * @param {string} baseSha Exact base commit argument.
 * @param {string} candidateSha Exact candidate commit argument.
 * @returns {Record<string,unknown>} Serialized capacity impact selection.
 */
function evaluateClassifier(modulePath,workingDirectory,baseSha,candidateSha) {
    const source=`const {readCapacityImpact}=await import(${JSON.stringify(modulePath)});
const [base,candidate]=process.argv.slice(1);
const selection=readCapacityImpact(base,candidate);
process.stdout.write(JSON.stringify({owners:selection.owners,impact:{base_sha:selection.impact.base_sha,
candidate_sha:selection.impact.candidate_sha,decisions:selection.impact.decisions,
unresolved_paths:selection.impact.unresolved_paths,changes:selection.impact.changes}}));`;
    const result=spawnSync(process.execPath,['--input-type=module','-e',source,baseSha,candidateSha],
        {cwd:workingDirectory,encoding:'utf8',maxBuffer:INCIDENT_REPLAY_OUTPUT_MAX_BYTES});
    if (result.error || result.status!==0) {
        throw new Error('BLOCKED classifier replay failed for '+baseSha+'..'+candidateSha+': '
            +String(result.stderr || result.error?.message || 'unknown error').trim()
            +' (status '+String(result.status)+', signal '+String(result.signal)+').');
    }
    return JSON.parse(result.stdout);
}

/** Replay the trusted classifier source from an immutable archived base commit.
 * @param {string} repositoryRoot Working repository root supplying its immutable Git object database.
 * @param {string} baseSha Exact commit whose classifier source is evaluated.
 * @param {string} candidateSha Exact candidate commit analyzed by that source.
 * @returns {Record<string,unknown>} The archived base classifier's capacity selection.
 */
function replayImmutableBase(repositoryRoot,baseSha,candidateSha) {
    const {temporaryRoot,sourceRoot}=prepareArchivedBase(repositoryRoot,baseSha);
    try {
        return evaluateClassifier('./.github/scripts/develop-log-capacity.mjs',sourceRoot,
            baseSha,candidateSha);
    } finally {
        rmSync(temporaryRoot,{recursive:true,force:true});
    }
}

/** Build the exact #513 registry-only sibling and replay it under frozen and corrected classifiers.
 * @param {string} repositoryRoot Working repository root with immutable issue 513 commits.
 * @param {Record<string,unknown>} record Tracked exact registry path, blob IDs and historical decisions.
 * @param {boolean} originalOnly Whether to return frozen results without corrected-policy assertions.
 * @returns {Record<string,unknown>} Synthetic commit identity and both classifier selections.
 */
function replayRegistryOnlyDelta(repositoryRoot,record,originalOnly) {
    const base=record.base_sha,candidate=record.candidate_sha,path=record.source;
    const before=spawnSync('git',['rev-parse',base+':'+path],{cwd:repositoryRoot,encoding:'utf8'});
    const after=spawnSync('git',['rev-parse',candidate+':'+path],{cwd:repositoryRoot,encoding:'utf8'});
    assert.equal(before.stdout.trim(),record.base_blob,'#513 registry base blob identity');
    assert.equal(after.stdout.trim(),record.candidate_blob,'#513 registry candidate blob identity');
    const {temporaryRoot,sourceRoot}=prepareArchivedBase(repositoryRoot,base);
    try {
        const content=spawnSync('git',['show',candidate+':'+path],{cwd:repositoryRoot,encoding:'utf8'});
        if (content.error || content.status!==0) throw new Error('BLOCKED immutable candidate registry bytes are unavailable.');
        const registryPath=resolve(sourceRoot,path);
        writeFileSync(registryPath,content.stdout);
        const run=(args,options={})=>{
            const result=spawnSync('git',args,{cwd:sourceRoot,encoding:'utf8',...options});
            if (result.error || result.status!==0) {
                throw new Error('BLOCKED registry-only sibling command failed: git '+args.join(' '));
            }
            return result.stdout.trim();
        };
        run(['read-tree',base]);
        run(['add','--',path]);
        const tree=run(['write-tree']);
        const fixedTime='2026-12-13T00:00:00Z';
        const environment={...process.env,GIT_AUTHOR_NAME:'Issue 490 Replay',
            GIT_AUTHOR_EMAIL:'issue-490-replay@example.invalid',GIT_COMMITTER_NAME:'Issue 490 Replay',
            GIT_COMMITTER_EMAIL:'issue-490-replay@example.invalid',
            GIT_AUTHOR_DATE:fixedTime,GIT_COMMITTER_DATE:fixedTime};
        const synthetic=run(['commit-tree',tree,'-p',base,'-m','Issue 490 registry-only replay fixture'],
            {env:environment});
        const changed=run(['diff','--name-only',base,synthetic]);
        assert.equal(changed,path,'registry-only synthetic candidate path set');
        const diffStats=run(['diff','--numstat',base,synthetic]);
        assert.equal(diffStats,record.immutable_diff.added_lines+'\t'
            +record.immutable_diff.deleted_lines+'\t'+path,'registry-only immutable line delta');
        const frozen=evaluateClassifier('./.github/scripts/develop-log-capacity.mjs',sourceRoot,base,synthetic);
        const working=originalOnly ? null : evaluateClassifier(
            resolve(repositoryRoot,'.github/scripts/develop-log-capacity.mjs'),sourceRoot,base,synthetic);
        assert.deepEqual(frozen.impact.decisions,record.historical_decisions,
            'frozen registry-only classifier decisions');
        assert.deepEqual(frozen.impact.unresolved_paths,[],
            'registry-only delta has no unresolved path dependencies');
        if (working) {
            assert.deepEqual(working.impact.decisions,{archive:'not_applicable',export:'not_applicable'},
                'corrected registry-only classifier decisions');
            assert.deepEqual(working.owners,[],'corrected registry-only classifier owners');
            const change=working.impact.changes.find(row=>row.path===path);
            assert.equal(change?.reason,'equivalent-owner-input-projection',
                'The registry remains in the capacity graph and its projected owner inputs match.');
            for (const owner of ['archive','export']) {
                const proof=change.owner_evidence[owner];
                assert.equal(proof.semantic_proof,'projected',owner+' retained registry input proof');
                assert.match(proof.before,/^sha256:[a-f0-9]{64}$/,owner+' base effective registry identity');
                assert.equal(proof.before,proof.after,owner+' equal effective registry identities');
            }
        }
        return {path,base_blob:record.base_blob,candidate_blob:record.candidate_blob,
            synthetic_candidate_sha:synthetic,synthetic_parent_sha:base,changed_paths:[changed],
            frozen:{decisions:frozen.impact.decisions,owners:frozen.owners,
                unresolved_paths:frozen.impact.unresolved_paths},
            working:working ? {decisions:working.impact.decisions,owners:working.owners,
                unresolved_paths:working.impact.unresolved_paths} : {status:'not_evaluated_original_only'}};
    } finally {
        rmSync(temporaryRoot,{recursive:true,force:true});
    }
}

/** Compare an original read-only plan and corrected policy for an immutable incident.
 * @param {string} repositoryRoot Working repository root containing the exact source trees.
 * @param {{name:string,base_sha:string,candidate_sha:string,frozen_decisions:Record<string,string>,frozen_unresolved_paths:string[],frozen_relevant_paths?:Record<string,string>,impact_artifact?:{id:string,digest:string},projection_check?:{path:string,retained_symbol:string,unreached_symbols:string[]}}} record Tracked provider and Git identities and optional closure assertions.
 * @param {string|null} evidenceDir Directory for optional verification of original provider ZIP bytes.
 * @param {boolean} originalOnly Whether to evaluate only the installed historical authority.
 * @returns {Record<string,unknown>} Frozen decision, corrected selection and optional provider authentication.
 */
function replayApplicabilityPlan(repositoryRoot,record,evidenceDir,originalOnly) {
    const frozen=replayImmutableBase(repositoryRoot,record.base_sha,record.candidate_sha);
    const checkOriginal=impact=>{
        assert.deepEqual(impact.decisions,record.frozen_decisions,record.name+' original decisions');
        assert.deepEqual(impact.unresolved_paths,record.frozen_unresolved_paths,record.name+' original unresolved paths');
        if (record.frozen_relevant_paths) {
            assert.deepEqual(Object.fromEntries(impact.changes.filter(change=>change.owners.length)
                .map(change=>[change.path,change.reason])),record.frozen_relevant_paths,record.name+' original relevance reasons');
        }
    };
    checkOriginal(frozen.impact);
    if (evidenceDir && record.impact_artifact) {
        const zip=verifyArtifactZip(evidenceDir,record.impact_artifact);
        const provider=JSON.parse(unzipEntry(zip,'log-capacity-impact.json')).analysis;
        assert.equal(provider.base_sha,record.base_sha,record.name+' provider base SHA');
        assert.equal(provider.candidate_sha,record.candidate_sha,record.name+' provider candidate SHA');
        checkOriginal(provider);
    }
    const working=originalOnly ? null : readCapacityImpact(record.base_sha,record.candidate_sha);
    if (working) {
        assert.deepEqual(working.impact.decisions,{archive:'not_applicable',export:'not_applicable'},record.name+' corrected decisions');
        assert.deepEqual(working.owners,[],record.name+' corrected owner selection');
        assert.deepEqual(working.impact.unresolved_paths,[],record.name+' corrected unresolved paths');
        for (const owner of ['archive','export']) {
            const fingerprint=working.before.inputs[owner].fingerprint;
            assert.match(fingerprint,/^sha256:[a-f0-9]{64}$/,record.name+' '+owner+' complete before fingerprint');
            assert.equal(working.after.inputs[owner].fingerprint,fingerprint,record.name+' '+owner+' unchanged effective inputs');
            if (record.projection_check) {
                const {path,retained_symbol,unreached_symbols}=record.projection_check;
                for (const tree of [working.before,working.after]) {
                    const runtime=tree.runtime[owner];
                    assert.ok(runtime.paths.has(path),record.name+' '+owner+' still loads '+path);
                    assert.ok(runtime.reachableSymbols.get(retained_symbol)?.has(path),
                        record.name+' '+owner+' reaches unchanged '+retained_symbol);
                    assert.ok(unreached_symbols.every(symbol=>!runtime.reachableSymbols.get(symbol)?.has(path)),
                        record.name+' '+owner+' does not reach the edited declarations');
                }
            }
        }
    }
    return {
        name:record.name,base_sha:record.base_sha,candidate_sha:record.candidate_sha,
        frozen:frozen.impact.decisions,working:working?.impact.decisions??null,
        provider_verified:Boolean(evidenceDir && record.impact_artifact),
    };
}

/** Run exact-base and current-tree issue 490 replays with no hosted API or dispatch adapters.
 * @param {string} repositoryRoot Root of the checked-out repository and immutable object database.
 * @param {string} evidenceDir Directory containing the original Actions ZIPs, or an empty string in replay-only mode.
 * @param {boolean} originalOnly Whether to omit the expected corrected-policy assertion for a checkpoint run.
 * @returns {Record<string,unknown>} Historical authentication, frozen selections and current classifier decisions.
 */
function replayIssue490(repositoryRoot,evidenceDir,originalOnly) {
    const started=performance.now();
    const fixture=readIssue490Fixture();
    assert.deepEqual(fixture.unavailable_artifacts,[],
        'all required issue 490 impact and capacity artifacts were obtained');
    const historical=evidenceDir ? fixture.scenarios.map(scenario=>
        verifyIssue490Scenario(scenario,evidenceDir)) : [];
    const reuse=evidenceDir ? verifyIssue490Reuse(fixture,evidenceDir) : null;
    const scenarios=[];
    for (const scenario of fixture.scenarios) {
        const frozenStarted=performance.now();
        const frozen=replayImmutableBase(repositoryRoot,scenario.base_sha,scenario.candidate_sha);
        const frozenElapsedMs=Math.round(performance.now()-frozenStarted);
        assert.deepEqual(frozen.impact.decisions,scenario.integration.impact_decisions,
            scenario.name+' immutable frozen decisions match provider report');
        if (scenario.integration.original_reasons) {
            assert.deepEqual(frozen.impact.unresolved_paths,scenario.integration.unresolved_paths,
                scenario.name+' immutable unresolved paths');
            assert.deepEqual(Object.fromEntries(frozen.impact.changes.filter(change=>change.owners.length)
                .map(change=>[change.path,change.reason])),scenario.integration.original_reasons,
                scenario.name+' exact original relevant paths and reasons');
        }
        const workingStarted=performance.now();
        const current=originalOnly ? null : readCapacityImpact(scenario.base_sha,scenario.candidate_sha);
        const workingElapsedMs=originalOnly ? null : Math.round(performance.now()-workingStarted);
        if (current) {
            assert.deepEqual(current.impact.decisions,{archive:'not_applicable',export:'not_applicable'},
                scenario.name+' corrected working policy decision');
            assert.deepEqual(current.owners,[],scenario.name+' corrected working policy selected owners');
            assert.deepEqual(current.impact.unresolved_paths,[],scenario.name+' corrected unresolved path set');
        }
        if (scenario.integration.original_reasons && current) {
            assert.deepEqual(current.impact.changes.filter(change=>change.owners.length),[],
                scenario.name+' corrected classifier has no capacity-relevant changed paths');
            for (const owner of ['archive','export']) {
                const fingerprint=current.before.inputs[owner].fingerprint;
                assert.match(fingerprint,/^sha256:[a-f0-9]{64}$/,scenario.name+' '+owner+' full input fingerprint');
                assert.equal(current.after.inputs[owner].fingerprint,fingerprint,
                    scenario.name+' '+owner+' unchanged effective inputs');
            }
        }
        scenarios.push({name:scenario.name,source:{base_sha:scenario.base_sha,candidate_sha:scenario.candidate_sha},
            timing:{frozen_replay_ms:frozenElapsedMs,working_replay_ms:workingElapsedMs},
            frozen:{decisions:frozen.impact.decisions,owners:frozen.owners,
                unresolved_paths:frozen.impact.unresolved_paths,
                changed_paths:relevantImpactPaths(frozen.impact.changes)},
            working:current ? {decisions:current.impact.decisions,owners:current.owners,
                unresolved_paths:current.impact.unresolved_paths,
                changed_paths:relevantImpactPaths(current.impact.changes)} : {status:'not_evaluated_original_only'}});
    }
    const registryOnly=replayRegistryOnlyDelta(repositoryRoot,fixture.registry_only_delta,originalOnly);
    const plans=[fixture.deployment_entry_preflight,fixture.archive_view_preflight,fixture.public_tag_preflight]
        .map(record=>replayApplicabilityPlan(repositoryRoot,record,evidenceDir,originalOnly));
    return {mode:originalOnly?'issue_490_original_only':'issue_490_historical_and_working_policy',
        elapsed_ms:Math.round(performance.now()-started),evidence:historical,reuse,scenarios,
        registry_only_delta:registryOnly,applicability_plans:plans,unavailable_artifacts:fixture.unavailable_artifacts,
        not_collected_artifacts:fixture.not_collected_artifacts,hosted_api_calls:0,
        workflow_dispatch_calls:0,working_repository_git_mutations:0};
}

/** Re-evaluate one exact candidate with isolated API and dispatch tripwires.
 * @param {{name:string,candidate:string,integrationRun:string,capacityRun:string,impactArtifact:string,integrationConclusion:string}} scenario Exact incident scenario descriptor.
 * @param {string} retainedCandidate Original capacity-qualified sibling candidate.
 * @returns {Promise<Record<string,unknown>>} Current classifier evidence and observed zero-dispatch gate result.
 */
async function replayScenario(scenario,retainedCandidate) {
    const startedAt=new Date().toISOString();
    const started=performance.now();
    const selection=readCapacityImpact(INCIDENT.base,scenario.candidate);
    assert.deepEqual(selection.impact.decisions,{archive:'not_applicable',export:'not_applicable'},
        scenario.name+' current path-level capacity decision');
    assert.deepEqual(selection.owners,[],scenario.name+' current selected owners');
    assert.deepEqual(selection.impact.unresolved_paths,[],scenario.name+' unresolved-path proof');

    const equivalenceStarted=performance.now();
    const equivalence=readEquivalentCapacityInputs(
        INCIDENT.base,retainedCandidate,scenario.candidate,
    );
    const equivalenceElapsedMs=Math.round(performance.now()-equivalenceStarted);
    for (const owner of ['archive','export']) {
        assert.equal(equivalence[owner]?.equivalent,true,scenario.name+' '+owner+' input equivalence');
        assert.equal(equivalence[owner]?.retained?.length>0,true,scenario.name+' '+owner+' retained fingerprint');
        assert.equal(equivalence[owner]?.target?.length>0,true,scenario.name+' '+owner+' target fingerprint');
        assert.deepEqual(equivalence[owner]?.reasons,[],scenario.name+' '+owner+' equivalence reasons');
    }

    let apiCalls=0,dispatchCalls=0;
    const env={REPOSITORY:'klusik/PHP_gallery',SOURCE_BRANCH:'feature/description-overlay-fix',
        CANDIDATE_SHA:scenario.candidate,DEVELOP_SHA:INCIDENT.base};
    const gate=await qualifyLogCapacity(env,{
        api:()=>{apiCalls++;throw new Error('unexpected hosted API access in incident replay');},
        dispatch:()=>{dispatchCalls++;throw new Error('unexpected capacity dispatch in incident replay');},
    });
    assert.equal(gate.decision,'not_applicable',scenario.name+' read-only gate result');
    assert.deepEqual(gate.owners,[],scenario.name+' gate owner set');
    assert.equal(gate.impact.capacity_jobs_dispatched,0,scenario.name+' gate dispatch count');
    assert.equal(apiCalls,0,scenario.name+' hosted API tripwire');
    assert.equal(dispatchCalls,0,scenario.name+' workflow dispatch tripwire');

    return {
        scenario:scenario.name,
        source:{base_sha:INCIDENT.base,candidate_sha:scenario.candidate},
        timing:{measurement:'local_read_only_classifier_execution_ms',started_at:startedAt,
            classifier_and_gate_elapsed_ms:Math.round(performance.now()-started),
            equivalence_elapsed_ms:equivalenceElapsedMs},
        decision:{owners:selection.owners,decisions:selection.impact.decisions,
            unresolved_paths:selection.impact.unresolved_paths,per_path:selection.impact.changes},
        equivalence,
        gate:{decision:gate.decision,owners:gate.owners,
            capacity_jobs_dispatched:gate.impact.capacity_jobs_dispatched,
            api_calls:apiCalls,dispatch_calls:dispatchCalls},
    };
}

/** Run the read-only replay and optionally reconcile original provider artifacts.
 * @returns {Promise<void>} Writes one JSON evidence report to stdout or exits on a failed assertion.
 */
async function main() {
    const {evidenceDir,issue490EvidenceDir,issue490OriginalOnly,help}=parseArguments(process.argv.slice(2));
    if (help) {
        process.stdout.write('Usage: node tests/log_capacity_incident_replay.mjs [--evidence-dir DIR] '
            +'[--issue-490-evidence-dir DIR [--issue-490-original-only]]\n');
        return;
    }
    const scriptDirectory=fileURLToPath(new URL('.',import.meta.url));
    const repositoryRoot=resolve(scriptDirectory,'..');
    process.chdir(repositoryRoot);
    const startedAt=new Date().toISOString();
    const replayStarted=performance.now();
    const legacy=[];
    if (issue490EvidenceDir===null) {
        legacy.push(await replayScenario(INCIDENT.scenarios[0],INCIDENT.scenarios[0].candidate));
        legacy.push(await replayScenario(INCIDENT.scenarios[1],INCIDENT.scenarios[0].candidate));
    }
    const historical=evidenceDir===null ? {
        provenance:'not_supplied',
        note:'Supply --evidence-dir with the recorded Actions JSON and original artifact ZIPs to verify historical provider timings.',
        timing:null,
    } : (()=>{
        const metadata=readJson(resolve(evidenceDir,'actions-metadata.json'));
        assert.equal(metadata.repo,'klusik/PHP_gallery','historical provider repository');
        return {provenance:'recorded_api_metadata_and_original_zip_sha256_verified',
            source:'Recorded GitHub Actions REST metadata plus downloaded original artifact ZIPs.',
            scenarios:INCIDENT.scenarios.map(scenario=>verifyHistoricalScenario(metadata,scenario,evidenceDir))};
    })();
    const issue490=replayIssue490(repositoryRoot,issue490EvidenceDir,issue490OriginalOnly);
    const report={schema_version:1,mode:'read_only_exact_incident_replay',started_at:startedAt,
        total_replay_elapsed_ms:Math.round(performance.now()-replayStarted),historical,issue_490:issue490,
        replay:{measurement:'local_read_only_classifier_execution_ms',scenarios:legacy},
        result:'PASS'};
    process.stdout.write(JSON.stringify(report,null,2)+'\n');
}

main().catch(error=>{
    process.stderr.write('BLOCKED incident replay: '+String(error?.message ?? error)+'\n');
    process.exitCode=1;
});
