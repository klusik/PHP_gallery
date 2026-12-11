/*
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/integration_diagnostics_476_fixture.mjs
 * Module Type: Integration Diagnostics Regression Fixture
 * Purpose: Prove compact integration outcome classification and timing inference for issue 476.
 * Responsibilities: Exercise provider-backed run/job evidence, frozen identities, missing-data behavior, recovery UX, and bounded cohort statistics.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import assert from 'node:assert/strict';
import {
    buildIntegrationDiagnostic,
    inferIntegrationTiming,
    renderIntegrationDiagnostic,
} from '../../.github/scripts/integration-diagnostics.mjs';

/** GitHub workflow run record fixture shape.
 * @typedef {{id:number,run_attempt:number,html_url:string,status:string,conclusion:string|null,created_at:string,run_started_at:string|null,updated_at:string|null}} ProviderRunFixture
 */
/** GitHub workflow step record fixture shape.
 * @typedef {{name:string,number:number,conclusion:string|null,started_at?:string,completed_at?:string}} ProviderStepFixture
 */
/** GitHub workflow job record fixture shape.
 * @typedef {{id:number,name:string,status:string,conclusion:string|null,html_url:string,created_at?:string,started_at:string|null,completed_at:string|null,steps:ProviderStepFixture[]}} ProviderJobFixture
 */
/** Frozen integration source and workflow identities used by these cases.
 * @typedef {{source_branch:string,source_sha:string,source_tree:string,develop_base_sha:string,candidate_sha:string,candidate_tree:string,workflow_ref:string,workflow_sha:string,run_attempt:number}} FrozenIdentityFixture
 */

/** Fixed provider identities used to prove diagnostic evidence remains bound.
 * @type {FrozenIdentityFixture}
 */
const frozen = {
    source_branch: 'feature/integration-diagnostics',
    source_sha: '1'.repeat(40),
    source_tree: '2'.repeat(40),
    develop_base_sha: '3'.repeat(40),
    candidate_sha: '4'.repeat(40),
    candidate_tree: '5'.repeat(40),
    workflow_ref: 'klusik/PHP_gallery/.github/workflows/develop-integration.yml@refs/heads/main',
    workflow_sha: '6'.repeat(40),
    run_attempt: 2,
};

/**
 * Create one compact provider run record with overrideable observed fields.
 * @param {Partial<ProviderRunFixture>} overrides GitHub workflow run fields replacing defaults.
 * @returns {ProviderRunFixture} Provider-shaped workflow run record.
 */
function run(overrides = {}) {
    return {
        id: 7001,
        run_attempt: 2,
        html_url: 'https://github.com/klusik/PHP_gallery/actions/runs/7001',
        status: 'completed',
        conclusion: 'success',
        created_at: '2026-12-10T09:00:00Z',
        run_started_at: '2026-12-10T09:00:12Z',
        updated_at: '2026-12-10T09:04:12Z',
        ...overrides,
    };
}

/**
 * Create a provider-shaped job with optional step evidence.
 * @param {Partial<ProviderJobFixture>} overrides Provider job fields replacing defaults.
 * @returns {ProviderJobFixture} Provider-shaped job record.
 */
function job(overrides = {}) {
    return {
        id: 7101,
        name: 'Portable Node and WinApp',
        status: 'completed',
        conclusion: 'success',
        html_url: 'https://github.com/klusik/PHP_gallery/actions/runs/7001/job/7101',
        started_at: '2026-12-10T09:00:30Z',
        completed_at: '2026-12-10T09:02:30Z',
        steps: [],
        ...overrides,
    };
}

/**
 * Run deterministic classifier, evidence, recovery and timing cases.
 * @returns {void} Throws at the first incorrect diagnostic behavior.
 */
export function runIntegrationDiagnostics476Fixture() {
    const healthy = buildIntegrationDiagnostic(run(), [
        job(),
        job({id: 7102, name: 'Issue 445 exact prepared WinApp evidence', status: 'completed', conclusion: 'skipped', started_at: null, completed_at: null}),
    ], [], frozen);
    assert.equal(healthy.status, 'healthy', 'a successful run may contain documented optional skipped jobs');
    assert.deepEqual(healthy.frozen, {
        source_branch: frozen.source_branch,
        source_sha: frozen.source_sha,
        source_tree: frozen.source_tree,
        develop_base_sha: frozen.develop_base_sha,
        candidate_sha: frozen.candidate_sha,
        candidate_tree: frozen.candidate_tree,
        workflow_ref: frozen.workflow_ref,
        workflow_sha: frozen.workflow_sha,
        run_attempt: 2,
    }, 'S/P/A trees, workflow authority, run ID and attempt remain frozen in the record');
    assert.equal(healthy.run.queue_ms, 12000, 'run queue uses observed create and start timestamps');
    assert.equal(healthy.owners[0].queue_ms, null, 'missing job-created timestamp stays unavailable rather than becoming zero');
    assert.equal(healthy.owners[0].start_offset_ms, 18000, 'owner start offset is derived from observed provider start times');

    const queued = buildIntegrationDiagnostic(run({status: 'queued', conclusion: null, run_started_at: null, updated_at: null}), [
        job({status: 'queued', conclusion: null, started_at: null, completed_at: null}),
    ], [], frozen);
    assert.equal(queued.status, 'queued', 'a provider queued state remains distinct from incomplete work');

    const active = buildIntegrationDiagnostic(run({status: 'in_progress', conclusion: null, updated_at: null}), [
        job({status: 'completed', conclusion: 'success'}),
        job({id: 7102, name: 'Required Chromium fixtures', status: 'in_progress', conclusion: null, completed_at: null}),
    ], [], frozen);
    assert.equal(active.status, 'incomplete', 'an active run with some completed owners is not represented as a successful run');

    const failed = buildIntegrationDiagnostic(run({conclusion: 'failure'}), [
        job({conclusion: 'failure', steps: [
            {name: 'Central source audit', number: 4, conclusion: 'success', started_at: '2026-12-10T09:00:40Z', completed_at: '2026-12-10T09:01:00Z'},
            {name: 'Run required Chromium fixtures', number: 5, conclusion: 'failure', started_at: '2026-12-10T09:01:00Z', completed_at: '2026-12-10T09:02:00Z'},
        ]}),
    ], [], frozen, [{name: 'full', result: 'failure'}]);
    assert.equal(failed.status, 'failure');
    assert.deepEqual(failed.dependencies, [{name: 'full', result: 'failure'}],
        'workflow prerequisite outcomes are retained without serializing outputs');
    assert.deepEqual(failed.failing_checks.map((check) => [check.owner, check.name, check.conclusion]), [
        ['Portable Node and WinApp', 'Run required Chromium fixtures', 'failure'],
    ], 'the failing provider stage is shown only when the provider supplied it');
    const failedSummary = renderIntegrationDiagnostic(failed);
    assert.match(failedSummary, /Run required Chromium fixtures \(failure\)/);
    assert.match(failedSummary, /Dependencies: full=failure/);
    assert.match(failedSummary, /S 1111111111111111111111111111111111111111 \/ tree 2222222222222222222222222222222222222222/);
    assert.match(failedSummary, /A 4444444444444444444444444444444444444444 \/ tree 5555555555555555555555555555555555555555/);

    const noCause = buildIntegrationDiagnostic(run({conclusion: 'failure'}), [
        job({name: 'PHP 8.5 source (ascii, shard 1/4)', conclusion: 'failure', steps: []}),
    ], [], frozen);
    assert.equal(noCause.status, 'failure');
    assert.deepEqual(noCause.failing_checks, [{
        owner: 'PHP 8.5 source (ascii, shard 1/4)',
        conclusion: 'failure',
        url: 'https://github.com/klusik/PHP_gallery/actions/runs/7001/job/7101',
    }], 'a job failure without stage metadata does not invent a test name or root cause');

    const cancelled = buildIntegrationDiagnostic(run({conclusion: 'cancelled'}), [
        job({status: 'completed', conclusion: 'cancelled', completed_at: '2026-12-10T09:01:00Z'}),
    ], [], frozen);
    assert.equal(cancelled.status, 'cancelled', 'cancellation stays distinct from a normal failure');
    const timedOut = buildIntegrationDiagnostic(run({conclusion: 'failure'}), [
        job({conclusion: 'timed_out', steps: [
            {name: 'Python discovery', number: 2, conclusion: 'timed_out'},
        ]}),
    ], [], frozen);
    assert.equal(timedOut.status, 'timeout', 'a provider timeout is distinct from an ordinary failure');
    assert.equal(timedOut.failing_checks[0].name, 'Python discovery');

    const incomplete = buildIntegrationDiagnostic(run({status: 'completed', conclusion: 'neutral'}), [
        job({name: 'Complete required CI matrix', conclusion: 'neutral'}),
    ], [{id: 9001, name: 'partial-provider-report', size_in_bytes: 4096, created_at: '2026-12-10T09:03:00Z'}], frozen);
    assert.equal(incomplete.status, 'incomplete', 'neutral/missing terminal evidence is not promoted to healthy');
    assert.equal(incomplete.artifacts[0].size_in_bytes, 4096);
    assert.equal(incomplete.artifacts[0].age_at_run_end_ms, 72000, 'artifact timing comes from supplied creation and run timestamps');

    const history = [];
    for (let seconds = 1; seconds <= 31; seconds += 1) {
        const start = new Date(Date.parse('2026-12-10T10:00:00Z') + seconds * 1000).toISOString();
        const end = new Date(Date.parse(start) + seconds * 1000).toISOString();
        history.push([job({
            name: 'Portable Node and WinApp',
            created_at: new Date(Date.parse(start) - 2000).toISOString(),
            started_at: start,
            completed_at: end,
        })]);
    }
    const inferred = inferIntegrationTiming(history);
    assert.deepEqual(inferred, [{
        owner: 'Portable Node and WinApp',
        runs: 30,
        median_queue_ms: 2000,
        p90_queue_ms: 2000,
        median_elapsed_ms: 16000,
        p90_elapsed_ms: 28000,
    }], 'measurement uses only the newest 30 natural provider observations and nearest-rank percentiles');
}
