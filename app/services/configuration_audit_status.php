<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/configuration_audit_status.php
 * Module Type: Service
 * Purpose: Project passive Dashboard and scheduler Configuration Audit evidence.
 * Responsibilities: Report freshness, compact counts and account acknowledgements.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use function Gallery\Models\configuration_audit_model_read;
use function Gallery\Models\configuration_audit_model_timing;

/**
 * Make normal audit evaluation eligible after one minute.
 * Type: int. Units: seconds. Scope: one installation's scheduled audit.
 * Consumers: configuration_audit_schedule and configuration_audit_freshness.
 * Rationale: A 60-second threshold provides timely state without a guarantee
 * of visitors or hosting cron opportunities. Failed attempts use the same backoff.
 */
const CONFIGURATION_AUDIT_INTERVAL_SECONDS = 60;

/**
 * Explain the freshness of the last successful observation.
 * @param array<string,int|string|null> $state Persisted attempt and generation evidence.
 * @param int $now UTC epoch of the observation.
 * @return string Fresh, stale, failed or never, with previous payload retained on failure.
 */
function configuration_audit_freshness(array $state, int $now): string
{
    if ($state['outcome'] === 'failed'
        || ($state['outcome'] === 'running' && $state['last_attempt_at'] !== null
            && (int) $state['last_attempt_at'] + CONFIGURATION_AUDIT_INTERVAL_SECONDS <= $now)
    ) {
        return 'failed';
    }
    if ($state['last_success_at'] === null) {
        return 'never';
    }
    return (int) $state['generation'] !== (int) $state['published_generation']
        || (int) $state['last_success_at'] + CONFIGURATION_AUDIT_INTERVAL_SECONDS <= $now
        ? 'stale' : 'fresh';
}

/**
 * Decode the persisted sanitized projection and reject an incomplete payload.
 * @param string|null $payload Stored JSON selected under its size bound.
 * @return array{coverage:list<string>,findings:array<string,array<string,mixed>>}
 *     Current supported input IDs and findings, or throws on unavailable data.
 */
function configuration_audit_decode(?string $payload): array
{
    $snapshot = $payload === null ? null : json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($snapshot) || !is_array($snapshot['findings'] ?? null)
        || !is_array($snapshot['coverage'] ?? null)
    ) {
        throw new RuntimeException('Configuration Audit payload unavailable.');
    }
    return $snapshot;
}

/**
 * Read the last published audit without evaluating configuration or admitting work.
 * @param int|null $actorId Existing fully authorized account ID, or null for a scope-free read.
 * @param bool $detail Include finding rows and coverage only on explicit demand.
 * @return array{freshness:string,last_success_at:?int,revision:?string,counts:array<string,int>,
 *     findings:list<array<string,mixed>>,coverage:list<string>} Safe Dashboard,
 *     detail or export data. Any missing storage is reported as unavailable.
 */
function configuration_audit_read(?int $actorId, bool $detail = false): array
{
    $counts = [
        'total' => 0, 'non_default' => 0, 'active' => 0, 'acknowledged' => 0,
        'issues' => 0, 'recommendations' => 0, 'critical' => 0, 'covered' => 0,
    ];
    $unavailable = [
        'freshness' => 'unavailable', 'last_success_at' => null, 'revision' => null,
        'counts' => $counts, 'findings' => [], 'coverage' => [],
    ];
    try {
        $now = time();
        $state = configuration_audit_model_read($actorId, $now, $detail);
        if ($state === null) {
            return $unavailable;
        }
        foreach (array_keys($counts) as $key) {
            $counts[$key] = (int) ($state[$key] ?? 0);
        }
        $acknowledgements = $detail && $state['acknowledgements'] !== null
            ? json_decode((string) $state['acknowledgements'], true, flags: JSON_THROW_ON_ERROR)
            : [];
        $counts['acknowledged'] = $detail ? count($acknowledgements) : (int) $state['acknowledgements'];
        $counts['active'] = $counts['total'] - $counts['acknowledged'];
        $findings = [];
        $coverage = [];
        if ($detail && $state['revision'] !== null) {
            $snapshot = configuration_audit_decode($state['payload']);
            foreach ($snapshot['findings'] as $id => $finding) {
                $expiry = $acknowledgements[$id] ?? null;
                $finding['ack'] = array_key_exists($id, $acknowledgements)
                    ? ($expiry === null ? 'forever' : 'snoozed')
                    : 'none';
                $finding['expires_at'] = $expiry === null ? null : (int) $expiry;
                $findings[] = $finding;
            }
            $coverage = $snapshot['coverage'];
        }
        return [
            'freshness' => configuration_audit_freshness($state, $now),
            'last_success_at' => $state['last_success_at'] === null ? null : (int) $state['last_success_at'],
            'revision' => $state['revision'],
            'counts' => $counts, 'findings' => $findings, 'coverage' => $coverage,
        ];
    } catch (Throwable) {
        return $unavailable;
    }
}

/**
 * Project the independent Configuration Audit task without loading its evaluator.
 * @param int $now Scheduler UTC observation epoch.
 * @return array{enabled:bool,cadence:int,next_at:?int,last_at:?int,state:string,
 *     detail:string,progress_from_at:?int} Owner timing and its genuine wait window.
 */
function configuration_audit_schedule(int $now): array
{
    $row = [
        'enabled' => false, 'cadence' => CONFIGURATION_AUDIT_INTERVAL_SECONDS,
        'next_at' => null, 'last_at' => null, 'state' => 'unknown',
        'detail' => '', 'progress_from_at' => null,
    ];
    try {
        $timing = configuration_audit_model_timing();
    } catch (Throwable) {
        $timing = null;
    }
    if ($timing === null) {
        return $row;
    }
    $row['enabled'] = true;
    $attempt = $timing['last_attempt_at'] === null ? null : (int) $timing['last_attempt_at'];
    $success = $timing['last_success_at'] === null ? null : (int) $timing['last_success_at'];
    $dirty = (int) $timing['generation'] !== (int) $timing['published_generation'];
    $row['last_at'] = $attempt;
    $row['state'] = match ($timing['outcome']) {
        'failed', 'running' => 'failed', // Actual live workers are projected by the scheduler lease.
        'succeeded', 'superseded' => 'idle',
        default => 'never',
    };
    if ($success !== null && $timing['outcome'] === 'succeeded' && $dirty) {
        $row['next_at'] = 0;
    } else {
        $start = $timing['outcome'] === 'succeeded' ? $success : $attempt;
        $row['next_at'] = $start === null ? 0 : $start + CONFIGURATION_AUDIT_INTERVAL_SECONDS;
        $row['progress_from_at'] = $timing['outcome'] === 'succeeded' ? $start : null;
    }
    $row['detail'] = t(
        'admin.configuration_audit.freshness.' . configuration_audit_freshness($timing, $now),
        ucfirst(configuration_audit_freshness($timing, $now)),
    );
    if ($success !== null) {
        $row['detail'] .= ' · ' . t(
            'admin.configuration_audit.scheduler_result',
            'Last successful evaluation {time} · {count} findings · {duration} ms',
            [
                'time' => gmdate('Y-m-d H:i:s', $success) . ' UTC',
                'count' => (string) $timing['total'],
                'duration' => (string) $timing['last_duration_ms'],
            ],
        );
    }
    return $row;
}
