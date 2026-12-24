/*
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: .github/scripts/integration-diagnostics.mjs
 * Module Type: Workflow Diagnostics Utility
 * Purpose: Render compact, advisory diagnostics from ordinary integration run data.
 * Responsibilities: Classify run/job outcomes, preserve frozen identities, summarize timing and artifacts, and infer bounded duration baselines.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
import {appendFileSync,writeFileSync} from 'node:fs';
import {observedSpawn} from './github-api-transport.mjs';
import {diagnoseCli} from './release-completion-diagnostics.mjs';

/** GitHub workflow run API fields used by the diagnostics adapter.
 * @typedef {{id?:number|null,run_attempt?:number|null,html_url?:string|null,status?:string,conclusion?:string|null,created_at?:string|null,run_started_at?:string|null,updated_at?:string|null}} ProviderWorkflowRun
 */
/** GitHub workflow job API fields used by the diagnostics adapter.
 * @typedef {{id?:number|null,name?:string,status?:string,conclusion?:string|null,html_url?:string|null,created_at?:string|null,started_at?:string|null,completed_at?:string|null,steps?:ProviderWorkflowStep[]}} ProviderWorkflowJob
 */
/** GitHub workflow step fields used to locate the observed failing stage.
 * @typedef {{name?:string,number?:number|null,conclusion?:string|null,started_at?:string|null,completed_at?:string|null}} ProviderWorkflowStep
 */
/** GitHub artifact fields needed for identity and creation timing.
 * @typedef {{id?:number|null,name?:string,size_in_bytes?:number|null,created_at?:string|null,expires_at?:string|null,archive_download_url?:string|null}} ProviderArtifact
 */
/** Frozen integration identities passed to the diagnostic builder.
 * @typedef {{source_branch?:string|null,source_sha?:string|null,source_tree?:string|null,develop_base_sha?:string|null,candidate_sha?:string|null,candidate_tree?:string|null,workflow_ref?:string|null,workflow_sha?:string|null,run_attempt?:number|string|null}} FrozenIntegrationIdentities
 */
/** Compact owner result and timing record.
 * @typedef {{id:number|null,name:string,status:string,conclusion:string|null,url:string|null,started_at:string|null,completed_at:string|null,queue_ms:number|null,elapsed_ms:number|null,start_offset_ms:number|null,failing_steps:ProviderWorkflowStep[],waiting_for_runner:boolean}} IntegrationOwnerDiagnostic
 */
/** Provider-backed failing stage linked to its owning job.
 * @typedef {{owner:string,name?:string,number?:number|null,conclusion:string|null,started_at?:string|null,completed_at?:string|null,url:string|null}} IntegrationFailingCheck
 */
/** Compact artifact identity and timing record.
 * @typedef {{name:string,id:number|null,size_in_bytes:number|null,created_at:string|null,expires_at:string|null,download_url:string|null,age_at_run_end_ms:number|null}} IntegrationArtifactDiagnostic
 */
/** Direct prerequisite result retained without copying its outputs.
 * @typedef {{name:string,result:string}} IntegrationDependencyResult
 */
/** Frozen provider diagnostic report for one exact workflow run attempt.
 * @typedef {{schema:string,status:string,run:{id:number|null,attempt:number|string|null,url:string|null,status:string,conclusion:string|null,created_at:string|null,run_started_at:string|null,updated_at:string|null,elapsed_ms:number|null,queue_ms:number|null},frozen:FrozenIntegrationIdentities,dependencies:IntegrationDependencyResult[],owners:IntegrationOwnerDiagnostic[],failing_checks:IntegrationFailingCheck[],artifacts:IntegrationArtifactDiagnostic[],recovery:string}} IntegrationDiagnostic
 */
/** Per-owner duration inference from a bounded natural run cohort.
 * @typedef {{owner:string,runs:number,median_queue_ms:number|null,p90_queue_ms:number|null,median_elapsed_ms:number|null,p90_elapsed_ms:number|null}} IntegrationTimingEstimate
 */

/** GitHub API timeout in milliseconds. Type: int. Units: milliseconds. Scope: one read-only diagnostic API request. Consumers: runCli(). Rationale: bound each provider lookup while keeping calls independent and finite. */
const DIAGNOSTIC_API_TIMEOUT_MS = 30_000;
/** GitHub API response buffer limit in bytes. Type: int. Units: bytes. Scope: one diagnostic API response. Consumers: runCli(). Rationale: bound memory while retaining ordinary workflow/job/artifact pages. */
const DIAGNOSTIC_API_MAX_BUFFER_BYTES = 8 * 1024 * 1024;
/** Provider page size. Type: int. Units: records per page. Scope: workflow jobs and artifacts. Consumers: runCli(). Rationale: use GitHub's documented maximum page size to reduce calls. */
const DIAGNOSTIC_API_PAGE_SIZE = 100;
/** Provider pagination ceiling. Type: int. Units: pages. Scope: one run's jobs or artifacts. Consumers: runCli(). Rationale: cap reads at one thousand records without unbounded pagination. */
const DIAGNOSTIC_API_MAX_PAGES = 10;
/** Error text limit. Type: int. Units: characters. Scope: provider read failure summary. Consumers: runCli(). Rationale: retain a compact message without copying large or sensitive command output. */
const DIAGNOSTIC_ERROR_TEXT_LIMIT = 400;
/** Future timing cohort size. Type: int. Units: workflow runs. Scope: job-level timing inference. Consumers: inferIntegrationTiming(). Rationale: use a bounded recent cohort for stable routine measurements. */
const INTEGRATION_TIMING_HISTORY_LIMIT = 30;
/** Median percentile fraction. Type: float. Units: fraction. Scope: timing estimates. Consumers: inferIntegrationTiming(). Rationale: report the nearest-rank center of observed natural runs. */
const INTEGRATION_TIMING_MEDIAN_FRACTION = 0.5;
/** Tail percentile fraction. Type: float. Units: fraction. Scope: timing estimates. Consumers: inferIntegrationTiming(). Rationale: provide a bounded tail estimate without turning diagnostics into a runtime gate. */
const INTEGRATION_TIMING_P90_FRACTION = 0.9;

/**
 * Convert provider timestamps to milliseconds, returning null when absent.
 * @param {string|null|undefined} value Provider ISO timestamp.
 * @returns {number|null} Unix timestamp in milliseconds, or null.
 */
function timestamp(value) {
    if (!value) return null;
    const parsed = Date.parse(value);
    return Number.isFinite(parsed) ? parsed : null;
}

/**
 * Return the duration between two provider timestamps when both are known.
 * @param {string|null|undefined} start Start timestamp.
 * @param {string|null|undefined} end End timestamp.
 * @returns {number|null} Nonnegative duration in milliseconds, or null.
 */
function duration(start, end) {
    const first = timestamp(start);
    const last = timestamp(end);
    return first === null || last === null ? null : Math.max(0, last - first);
}

/**
 * Normalize a provider job into compact status and timing evidence.
 * @param {ProviderWorkflowJob} job GitHub workflow job record with optional steps.
 * @returns {IntegrationOwnerDiagnostic} Compact owner observation retaining failing stage details.
 */
function summarizeJob(job) {
    const steps = Array.isArray(job.steps) ? job.steps : [];
    const failedSteps = steps.filter((step) =>
        ['failure', 'timed_out', 'cancelled'].includes(String(step.conclusion || '').toLowerCase()));
    const conclusion = String(job.conclusion || '').toLowerCase();
    const status = String(job.status || '').toLowerCase();
    const failingSteps = failedSteps.map((step) => ({
        name: step.name || 'unnamed step',
        conclusion: step.conclusion || 'unknown',
        number: step.number ?? null,
        started_at: step.started_at || null,
        completed_at: step.completed_at || null,
    }));
    return {
        id: job.id ?? null,
        name: job.name || 'unnamed job',
        status: status || 'unknown',
        conclusion: conclusion || null,
        url: job.html_url || null,
        started_at: job.started_at || null,
        completed_at: job.completed_at || null,
        queue_ms: duration(job.created_at, job.started_at),
        elapsed_ms: duration(job.started_at, job.completed_at),
        failing_steps: failingSteps,
        // Workflow jobs that were never assigned a runner have no started_at.
        waiting_for_runner: !job.started_at && ['queued', 'waiting', 'pending', 'in_progress'].includes(status),
    };
}

/**
 * Classify the full run conservatively from its own and child job outcomes.
 * @param {ProviderWorkflowRun} run GitHub workflow run record.
 * @param {ProviderWorkflowJob[]} jobs GitHub workflow job records.
 * @returns {'healthy'|'failure'|'cancelled'|'queued'|'timeout'|'incomplete'} Classified run state.
 */
function classifyRun(run, jobs) {
    const runConclusion = String(run.conclusion || '').toLowerCase();
    const runStatus = String(run.status || '').toLowerCase();
    const conclusions = jobs.map((job) => String(job.conclusion || '').toLowerCase());
    if (runConclusion === 'timed_out' || conclusions.includes('timed_out')) return 'timeout';
    if (runConclusion === 'cancelled' || conclusions.includes('cancelled')) return 'cancelled';
    if (runConclusion === 'failure' || conclusions.includes('failure') || conclusions.includes('action_required')) return 'failure';
    if (['queued', 'requested', 'waiting', 'pending'].includes(runStatus) ||
        jobs.some((job) => !job.started_at && ['queued', 'waiting', 'pending'].includes(String(job.status || '').toLowerCase()))) {
        return 'queued';
    }
    if (!['completed'].includes(runStatus)) return 'incomplete';
    // Optional qualification and publication jobs legitimately skip in several
    // documented modes. The workflow's adverse-path predicate separately
    // detects a skipped predecessor that should have executed.
    if (runConclusion !== 'success') return 'incomplete';
    return 'healthy';
}

/**
 * Build a compact structured diagnostic record from normal GitHub API data.
 * @param {ProviderWorkflowRun} run GitHub workflow run record.
 * @param {ProviderWorkflowJob[]} jobs GitHub workflow job records, including raw provider jobs.
 * @param {ProviderArtifact[]} artifacts GitHub workflow artifact records, if readable.
 * @param {FrozenIntegrationIdentities} frozen Immutable selected S/P/A and workflow invocation identities.
 * @param {IntegrationDependencyResult[]} dependencies Direct prerequisite states from the workflow context, without their outputs.
 * @returns {IntegrationDiagnostic} JSON-ready diagnostic report for a summary and later measurements.
 */
export function buildIntegrationDiagnostic(run, jobs, artifacts = [], frozen = {}, dependencies = []) {
    const owners = jobs.map(summarizeJob);
    const runStartedAt = run.run_started_at || run.created_at;
    for (const owner of owners) {
        owner.start_offset_ms = duration(runStartedAt, owner.started_at);
    }
    const failed = owners.filter((job) => ['failure', 'timed_out', 'cancelled'].includes(job.conclusion));
    const status = classifyRun(run, jobs);
    return {
        schema: 'php-gallery.integration-diagnostic.v1',
        status,
        run: {
            id: run.id ?? null,
            attempt: frozen.run_attempt ?? run.run_attempt ?? null,
            url: run.html_url || null,
            status: run.status || 'unknown',
            conclusion: run.conclusion || null,
            created_at: run.created_at || null,
            run_started_at: run.run_started_at || run.created_at || null,
            updated_at: run.updated_at || null,
            elapsed_ms: duration(run.run_started_at || run.created_at, run.updated_at),
            queue_ms: duration(run.created_at, run.run_started_at),
        },
        frozen: {
            source_branch: frozen.source_branch || null,
            source_sha: frozen.source_sha || null,
            source_tree: frozen.source_tree || null,
            develop_base_sha: frozen.develop_base_sha || null,
            candidate_sha: frozen.candidate_sha || null,
            candidate_tree: frozen.candidate_tree || null,
            workflow_ref: frozen.workflow_ref || null,
            workflow_sha: frozen.workflow_sha || null,
            run_attempt: frozen.run_attempt ?? run.run_attempt ?? null,
        },
        dependencies: dependencies.map((dependency) => ({
            name: dependency.name,
            result: dependency.result,
        })),
        owners,
        failing_checks: failed.flatMap((job) => job.failing_steps.length ?
            job.failing_steps.map((step) => ({owner: job.name, ...step, url: job.url})) :
            [{owner: job.name, conclusion: job.conclusion, url: job.url}]),
        artifacts: artifacts.map((artifact) => ({
            name: artifact.name || 'unnamed artifact',
            id: artifact.id ?? null,
            size_in_bytes: artifact.size_in_bytes ?? null,
            created_at: artifact.created_at || null,
            expires_at: artifact.expires_at || null,
            download_url: artifact.archive_download_url || null,
            age_at_run_end_ms: duration(artifact.created_at, run.updated_at),
        })),
        recovery: recoveryGuidance(status),
    };
}

/**
 * Choose concise recovery instructions that preserve the run's authorization boundary.
 * @param {'healthy'|'failure'|'cancelled'|'queued'|'timeout'|'incomplete'} status Classified run status.
 * @returns {string} Human-readable next action.
 */
function recoveryGuidance(status) {
    const guidance = {
        healthy: 'Use the exact sealed candidate and run ID for any authorized publication recovery.',
        failure: 'Open the failing owner/check for its stage and report; fix the cause, then qualify the new exact candidate.',
        cancelled: 'Inspect the last started owner and retained raw provider records; resume only through an authorized new attempt.',
        queued: 'Check the queued job and runner availability; do not dispatch a duplicate integration while this run remains active.',
        timeout: 'Inspect the timed-out owner and its retained provider report; repair or adjust a bounded timeout before a new authorized attempt.',
        incomplete: 'Review skipped or missing mandatory owners and artifacts; incomplete evidence cannot be used to publish.',
    };
    return guidance[status] || guidance.incomplete;
}

/**
 * Render a concise Markdown summary with links to exact jobs and checks.
 * @param {IntegrationDiagnostic} report Output of buildIntegrationDiagnostic.
 * @returns {string} Markdown summary ending in one newline.
 */
export function renderIntegrationDiagnostic(report) {
    const f = report.frozen;
    const ids = [
        `S ${f.source_sha || 'unavailable'}${f.source_tree ? ` / tree ${f.source_tree}` : ''}`,
        `P ${f.develop_base_sha || 'unavailable'}`,
        `A ${f.candidate_sha || 'unavailable'}${f.candidate_tree ? ` / tree ${f.candidate_tree}` : ''}`,
    ].join(' · ');
    const lines = [
        `### Integration diagnostics: ${report.status}`,
        '',
        `Run [${report.run.id || 'unknown'} attempt ${report.run.attempt || 'unknown'}](${report.run.url || '#'}) · ${ids}`,
        `Run elapsed: ${formatMs(report.run.elapsed_ms)}; queue: ${formatMs(report.run.queue_ms)}.`,
        '',
        '| Owner | Result | Start offset | Queue | Elapsed | Evidence |',
        '| --- | --- | ---: | ---: | ---: | --- |',
    ];
    for (const owner of report.owners) {
        const evidence = owner.failing_steps.length ? owner.failing_steps.map((step) =>
            `${step.name} (${step.conclusion})`).join('; ') : (owner.url ? `[job](${owner.url})` : 'provider record');
        lines.push(`| ${escapeCell(owner.name)} | ${owner.conclusion || owner.status} | ${formatMs(owner.start_offset_ms)} | ${formatMs(owner.queue_ms)} | ${formatMs(owner.elapsed_ms)} | ${escapeCell(evidence)} |`);
    }
    if (report.artifacts.length) {
        lines.push('', `Artifacts: ${report.artifacts.map((artifact) =>
            `${escapeCell(artifact.name)} (${formatBytes(artifact.size_in_bytes)}, created ${artifact.created_at || 'unknown'})`).join('; ')}.`);
    }
    if (report.dependencies.length) {
        lines.push('', `Dependencies: ${report.dependencies.map((item) =>
            `${escapeCell(item.name)}=${escapeCell(item.result)}`).join(', ')}.`);
    }
    lines.push('', `Recovery: ${report.recovery}`, '');
    return lines.join('\n');
}

/**
 * Infer typical job duration and queue delay from at most the newest 30 observations.
 * @param {ProviderWorkflowJob[][]} history Array of job arrays ordered oldest to newest.
 * @returns {IntegrationTimingEstimate[]} Per-owner count and median/p90 timing estimates.
 */
export function inferIntegrationTiming(history) {
    const recent = history.slice(-INTEGRATION_TIMING_HISTORY_LIMIT);
    const byName = new Map();
    for (const jobs of recent) {
        for (const job of jobs) {
            const observation = summarizeJob(job);
            if (!byName.has(observation.name)) byName.set(observation.name, []);
            byName.get(observation.name).push(observation);
        }
    }
    return [...byName.entries()].map(([owner, observations]) => ({
        owner,
        runs: observations.length,
        median_queue_ms: percentile(observations.map((item) => item.queue_ms), INTEGRATION_TIMING_MEDIAN_FRACTION),
        p90_queue_ms: percentile(observations.map((item) => item.queue_ms), INTEGRATION_TIMING_P90_FRACTION),
        median_elapsed_ms: percentile(observations.map((item) => item.elapsed_ms), INTEGRATION_TIMING_MEDIAN_FRACTION),
        p90_elapsed_ms: percentile(observations.map((item) => item.elapsed_ms), INTEGRATION_TIMING_P90_FRACTION),
    }));
}

/**
 * Compute a nearest-rank percentile while preserving missing-data meaning.
 * @param {Array<number|null>} values Observed durations.
 * @param {number} fraction Percentile fraction in [0,1].
 * @returns {number|null} Percentile duration, or null when no observations exist.
 */
function percentile(values, fraction) {
    const sorted = values.filter((value) => value !== null).sort((a, b) => a - b);
    if (!sorted.length) return null;
    return sorted[Math.max(0, Math.ceil(sorted.length * fraction) - 1)];
}

/**
 * Format a possibly unavailable millisecond duration compactly.
 * @param {number|null} value Duration in milliseconds.
 * @returns {string} Human-readable duration or unavailable marker.
 */
function formatMs(value) {
    return value === null ? 'n/a' : `${(value / 1000).toFixed(1)}s`;
}

/**
 * Format artifact size without rendering an absent size as zero.
 * @param {number|null} value Artifact byte count.
 * @returns {string} Human-readable byte size.
 */
function formatBytes(value) {
    return value === null ? 'size n/a' : `${(value / 1024 / 1024).toFixed(1)} MiB`;
}

/**
 * Escape Markdown table delimiters in provider supplied text.
 * @param {string} value Arbitrary provider text.
 * @returns {string} Safe compact table cell.
 */
function escapeCell(value) {
    return String(value).replaceAll('|', '\\|').replaceAll('\n', ' ');
}
/**
 * Read the current run's ordinary provider records and append a compact report.
 * GitHub API calls are bounded individually; failure to read a record produces
 * an explicit unavailable summary and never changes the integration result.
 * @returns {void} No return value.
 */
function runCli() {
    const env = process.env;
    const repository = env.GITHUB_REPOSITORY;
    const runId = env.GITHUB_RUN_ID;
    const attempt = env.GITHUB_RUN_ATTEMPT;
    const summaryPath = env.GITHUB_STEP_SUMMARY;
    if (!repository || !runId || !summaryPath) {
        throw new Error('Integration diagnostics CLI needs the GitHub run context.');
    }
    const retain = (report) => {
        if (env.INTEGRATION_DIAGNOSTICS_REPORT) {
            writeFileSync(env.INTEGRATION_DIAGNOSTICS_REPORT,JSON.stringify(report,null,2)+'\n');
        }
    };
    const api = (path) => {
        const result = observedSpawn('gh', ['api', path], {
            encoding: 'utf8', timeout: DIAGNOSTIC_API_TIMEOUT_MS,
            maxBuffer: DIAGNOSTIC_API_MAX_BUFFER_BYTES, shell: false,
        });
        if (result.error || result.status !== 0) {
            throw new Error('GitHub API request failed; provider details are not included in the summary.');
        }
        return JSON.parse(result.stdout);
    };
    const listAll = (path, key) => {
        const records = [];
        for (let page = 1; page <= DIAGNOSTIC_API_MAX_PAGES; page += 1) {
            const response = api(`${path}?per_page=${DIAGNOSTIC_API_PAGE_SIZE}&page=${page}`);
            const batch = Array.isArray(response[key]) ? response[key] : [];
            records.push(...batch);
            if (batch.length < DIAGNOSTIC_API_PAGE_SIZE) break;
        }
        return records;
    };
    try {
        const run = api(`repos/${repository}/actions/runs/${runId}`);
        if (!/^[1-9]\d*$/.test(attempt ?? '') || String(run.run_attempt)!==attempt) {
            throw new Error('The provider workflow attempt differs from this diagnostic run.');
        }
        const jobs = listAll(`repos/${repository}/actions/runs/${runId}/attempts/${attempt}/jobs`, 'jobs');
        let artifacts = [];
        try {
            artifacts = listAll(`repos/${repository}/actions/runs/${runId}/artifacts`, 'artifacts');
        } catch {
            // Job and stage evidence remains useful when artifact metadata is unavailable.
        }
        let sourceTree = env.SOURCE_TREE || null;
        if (!sourceTree && env.SOURCE_SHA) {
            try {
                sourceTree = api(`repos/${repository}/commits/${env.SOURCE_SHA}`).commit?.tree?.sha || null;
            } catch {
                // Keep the available SHA identities even if tree enrichment is unavailable.
            }
        }
        const report = buildIntegrationDiagnostic(run, jobs, artifacts, {
            source_branch: env.SOURCE_BRANCH,
            source_sha: env.SOURCE_SHA,
            source_tree: sourceTree,
            develop_base_sha: env.DEVELOP_SHA,
            candidate_sha: env.CANDIDATE_SHA,
            candidate_tree: env.CANDIDATE_TREE,
            workflow_ref: env.GITHUB_WORKFLOW_REF,
            workflow_sha: env.GITHUB_SHA,
            run_attempt: env.GITHUB_RUN_ATTEMPT,
        }, parseDependencyResults(env.DEPENDENCY_RESULTS));
        appendFileSync(summaryPath, renderIntegrationDiagnostic(report));
        retain(report);
    } catch (error) {
        // The reporter must remain advisory even when provider data is unavailable.
        const message = String(error?.message || error).replaceAll('\n', ' ')
            .slice(0, DIAGNOSTIC_ERROR_TEXT_LIMIT);
        appendFileSync(summaryPath,
            `### Integration diagnostics: provider data unavailable\n\n` +
            `Run ${runId} attempt ${env.GITHUB_RUN_ATTEMPT || 'unknown'}; ` +
            `frozen identities S ${env.SOURCE_SHA || 'unavailable'}, ` +
            `P ${env.DEVELOP_SHA || 'unavailable'}, A ${env.CANDIDATE_SHA || 'unavailable'}.\n\n` +
            `Recovery: inspect this run's existing GitHub jobs and retained artifacts before retrying. ` +
            `Provider read detail: ${message}\n`);
        retain({status:'provider_unavailable',run_id:runId,run_attempt:attempt ?? null,
            source_sha:env.SOURCE_SHA ?? null,develop_base_sha:env.DEVELOP_SHA ?? null,
            candidate_sha:env.CANDIDATE_SHA ?? null,workflow_sha:env.GITHUB_SHA ?? null,
            dependencies:parseDependencyResults(env.DEPENDENCY_RESULTS),detail:message});
    }
}

/**
 * Parse the workflow needs context and retain direct result labels only.
 * @param {string|undefined} value JSON string produced from the needs context.
 * @returns {IntegrationDependencyResult[]} Names and outcomes, excluding outputs.
 */
function parseDependencyResults(value) {
    if (!value) return [];
    try {
        const decoded = JSON.parse(value);
        if (!decoded || typeof decoded !== 'object' || Array.isArray(decoded)) return [];
        return Object.entries(decoded).flatMap(([name, record]) =>
            record && typeof record === 'object' && typeof record.result === 'string'
                ? [{name, result: record.result}]
                : []);
    } catch {
        return [];
    }
}

if (process.env.INTEGRATION_DIAGNOSTICS_CLI === 'true') {
    diagnoseCli('adverse-path-report');
    runCli();
}
