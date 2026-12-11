/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/log_capacity_incident_replay.mjs
 * Module Type: Manual Read-only Incident Replay
 * Purpose: Replay the historical description-overlay capacity decisions with the current trusted classifier.
 * Responsibilities:
 *   - Re-evaluate the exact original and retry source commits without hosted calls
 *   - Prove archive/export input equivalence while retaining per-path evidence
 *   - Optionally verify recorded provider run and artifact metadata from a supplied evidence directory
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {resolve} from 'node:path';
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

/** Parse the single optional historical provider-evidence directory.
 * @param {string[]} argv Command-line arguments following the script path.
 * @returns {{evidenceDir:string|null,help:boolean}} Evidence path and help request.
 */
function parseArguments(argv) {
    let evidenceDir=null;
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
        throw new Error('BLOCKED unsupported incident replay argument: '+argument+'.');
    }
    return {evidenceDir,help};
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
    const result=spawnSync('unzip',['-p',path,entry],{encoding:'utf8'});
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
    const {evidenceDir,help}=parseArguments(process.argv.slice(2));
    if (help) {
        process.stdout.write('Usage: node tests/log_capacity_incident_replay.mjs [--evidence-dir DIR]\n');
        return;
    }
    const scriptDirectory=fileURLToPath(new URL('.',import.meta.url));
    process.chdir(resolve(scriptDirectory,'..'));
    const startedAt=new Date().toISOString();
    const replayStarted=performance.now();
    const first=await replayScenario(INCIDENT.scenarios[0],INCIDENT.scenarios[0].candidate);
    const retry=await replayScenario(INCIDENT.scenarios[1],INCIDENT.scenarios[0].candidate);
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
    const report={schema_version:1,mode:'read_only_exact_incident_replay',started_at:startedAt,
        total_replay_elapsed_ms:Math.round(performance.now()-replayStarted),historical,
        replay:{measurement:'local_read_only_classifier_execution_ms',scenarios:[first,retry]},
        result:'PASS'};
    process.stdout.write(JSON.stringify(report,null,2)+'\n');
}

main().catch(error=>{
    process.stderr.write('BLOCKED incident replay: '+String(error?.message ?? error)+'\n');
    process.exitCode=1;
});
