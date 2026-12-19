<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/configuration_audit.php
 * Module Type: Service
 * Purpose: Run the bounded audit and coordinate authorized actions.
 * Responsibilities: Publish sanitized snapshots and validate acknowledgements and restores.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use const Gallery\Models\CONFIGURATION_AUDIT_PAYLOAD_BYTES;
use function Gallery\Models\app_settings_model_get;
use function Gallery\Models\configuration_audit_model_acknowledge;
use function Gallery\Models\configuration_audit_model_acquire;
use function Gallery\Models\configuration_audit_model_complete;
use function Gallery\Models\configuration_audit_model_lock_override;
use function Gallery\Models\configuration_audit_model_lock_state;
use function Gallery\Models\configuration_audit_model_mark_changed;
use function Gallery\Models\configuration_audit_model_prune;
use function Gallery\Models\configuration_audit_model_recall;
use function Gallery\Models\configuration_audit_model_record_attempt;
use function Gallery\Models\configuration_audit_model_release;
use function Gallery\Models\configuration_audit_model_store;
use function Gallery\Models\configuration_audit_model_timing;
use function Gallery\Models\configuration_audit_model_transaction;

/**
 * Bound synchronous configuration reads inside an admitted background slice.
 * Type: int. Units: nanoseconds. Scope: one Configuration Audit execution.
 * Consumers: configuration_audit_run and configuration_audit_evaluate.
 * Rationale: Two seconds leaves room for shared-host scheduling handoff and
 * persists a failure instead of publishing incomplete evaluation.
 */
const CONFIGURATION_AUDIT_BUDGET_NS = 2_000_000_000;

/**
 * Apply the administrator's exact seven-day acknowledgement choice.
 * Type: int. Units: seconds. Scope: one timed account acknowledgement.
 * Consumers: configuration_audit_action.
 * Rationale: 604800 seconds is the requested 168 hours measured from server UTC.
 */
const CONFIGURATION_AUDIT_SNOOZE_SECONDS = 604800;

/**
 * Count findings and uniquely customized settings independently.
 * @param array{coverage:list<string>,findings:array<string,array<string,mixed>>} $snapshot
 *     Complete sanitized set to publish as one current audit.
 * @return array{total:int,non_default:int,issues:int,recommendations:int,
 *     critical:int,covered:int} Summary counters independent of actor acknowledgement.
 */
function configuration_audit_counts(array $snapshot): array
{
    $counts = [
        'total' => count($snapshot['findings']), 'non_default' => 0, 'issues' => 0,
        'recommendations' => 0, 'critical' => 0, 'covered' => count($snapshot['coverage']),
    ];
    $customized = [];
    foreach ($snapshot['findings'] as $finding) {
        if ($finding['non_default']) {
            $customized[$finding['setting']] = true;
        }
        if (in_array($finding['status'], ['invalid', 'conflicting', 'missing_required'], true)) {
            ++$counts['issues'];
        }
        if ($finding['status'] === 'recommendation') {
            ++$counts['recommendations'];
        }
        if ($finding['severity'] === 'critical') {
            ++$counts['critical'];
        }
    }
    $counts['non_default'] = count($customized);
    return $counts;
}

/**
 * Publish changed data and retire obsolete acknowledgements under the state lock.
 * @param array{coverage:list<string>,findings:array<string,array<string,mixed>>} $snapshot
 *     Sanitized observations, already in canonical order.
 * @param string|null $previousRevision Digest of the locked current payload.
 * @param int $now UTC epoch for acknowledgement cleanup.
 * @return string Digest of the published content, unchanged for equivalent data.
 */
function configuration_audit_store(array $snapshot, ?string $previousRevision, int $now): string
{
    $payload = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($payload) > CONFIGURATION_AUDIT_PAYLOAD_BYTES) {
        throw new RuntimeException('Configuration Audit payload capacity exceeded.');
    }
    $revision = hash('sha256', $payload);
    $fingerprints = null;
    if ($previousRevision !== $revision) {
        configuration_audit_model_store($revision, $payload, configuration_audit_counts($snapshot));
        $fingerprints = array_column($snapshot['findings'], 'fingerprint', 'id');
    }
    configuration_audit_model_prune($fingerprints, $now);
    return $revision;
}

/**
 * Execute one already admitted evaluation using the installation audit lease.
 * @return array{ok:bool,done?:bool,busy?:bool,skipped?:bool} Actual owner outcome.
 */
function configuration_audit_run(): array
{
    $started = time();
    $monotonicStart = hrtime(true);
    $acquired = false;
    try {
        if (!configuration_audit_model_acquire()) {
            return ['ok' => true, 'busy' => true];
        }
        $acquired = true;
        $timing = configuration_audit_model_timing();
        if ($timing === null) {
            return ['ok' => false];
        }
        $generation = (int) $timing['generation'];
        configuration_audit_model_record_attempt($started, 'running');
        $snapshot = configuration_audit_evaluate($monotonicStart + CONFIGURATION_AUDIT_BUDGET_NS);
        return configuration_audit_model_transaction(
            static function () use ($snapshot, $generation, $monotonicStart, $started): array {
                $state = configuration_audit_model_lock_state();
                if ((int) $state['generation'] !== $generation) {
                    // Retain the previous snapshot and admit another pass after backoff.
                    configuration_audit_model_record_attempt($started, 'superseded');
                    return ['ok' => true, 'skipped' => true];
                }
                $finished = time();
                configuration_audit_store($snapshot, $state['revision'], $finished);
                $durationMs = (int) ((hrtime(true) - $monotonicStart) / 1_000_000);
                configuration_audit_model_complete($generation, $finished, $durationMs);
                return ['ok' => true, 'done' => true];
            },
        );
    } catch (Throwable) {
        if ($acquired) {
            try {
                configuration_audit_model_record_attempt($started, 'failed');
            } catch (Throwable) {
                // The scheduler records a failed attempt even if audit storage is unavailable.
            }
        }
        return ['ok' => false];
    } finally {
        if ($acquired) {
            try {
                configuration_audit_model_release();
            } catch (Throwable) {
                // Connection loss also releases the lease.
            }
        }
    }
}

/**
 * Restore one allowlisted preference with a row lock and live fingerprint recheck.
 * @param string $id Stable setting finding ID from the selected snapshot.
 * @param string $fingerprint Confirmed safe state fingerprint.
 * @return string Ok, invalid or stale. Storage or canonical readback failure throws.
 */
function configuration_audit_restore(string $id, string $fingerprint): string
{
    $setting = str_starts_with($id, 'setting.') ? substr($id, strlen('setting.')) : '';
    if (!in_array($setting, CONFIGURATION_AUDIT_RESTORABLE, true)) {
        return 'invalid';
    }
    try {
        $result = configuration_audit_model_transaction(
            static function () use ($id, $setting, $fingerprint): array {
                if (!configuration_audit_model_lock_override($setting)) {
                    return ['outcome' => 'stale'];
                }
                $state = configuration_audit_model_lock_state();
                $snapshot = configuration_audit_decode($state['payload']);
                $finding = $snapshot['findings'][$id] ?? null;
                if ($finding === null || !$finding['reset']
                    || !hash_equals($finding['fingerprint'], $fingerprint)
                ) {
                    return ['outcome' => 'stale'];
                }
                app_settings_reset_request_cache();
                $entry = admin_settings_registry_projection(false, onlyIds: [$setting])[$setting];
                $stored = app_settings_model_get($setting);
                $verified = $stored === false ? null : configuration_audit_compare($entry, [$setting => $stored]);
                if ($verified === null || !$verified['reset']
                    || !hash_equals($verified['fingerprint'], $fingerprint)
                ) {
                    return ['outcome' => 'stale'];
                }
                $value = admin_settings_normalize_editable_value($entry, $entry['default']);
                admin_settings_save_editable_value($setting, $value);
                app_settings_reset_request_cache();
                $after = admin_settings_registry_projection(false, onlyIds: [$setting])[$setting];
                $saved = app_settings_model_get($setting);
                if ($saved === false || configuration_audit_normalize($after, $saved) !== $verified['default']
                    || configuration_audit_compare($after, [$setting => $saved]) !== null
                ) {
                    throw new RuntimeException('Configuration Audit reset could not verify saved values.');
                }
                unset($snapshot['findings'][$id]);
                configuration_audit_store($snapshot, $state['revision'], time());
                configuration_audit_model_mark_changed();
                return ['outcome' => 'ok'];
            },
        );
        return $result['outcome'];
    } finally {
        app_settings_reset_request_cache();
    }
}

/**
 * Apply one authorized, server-confirmed action against the current audit.
 * @param int $actorId Fully authorized persistent Admin account ID.
 * @param string $action One of restore, snooze, ignore, recall or recall_all.
 * @param string $findingId Stable finding ID, unused for RCL.
 * @param string $fingerprint Safe finding fingerprint, unused for RCL.
 * @param bool $confirmed Explicit consent for restore or permanent ignore.
 * @return array{outcome:string,audit:array<string,mixed>} Outcome and latest
 *     server-backed view data. Neither a failure nor a stale request rewrites intent.
 */
function configuration_audit_action(
    int $actorId,
    string $action,
    string $findingId,
    string $fingerprint,
    bool $confirmed,
): array {
    $outcome = 'invalid';
    if ($actorId <= 0 || !in_array($action, ['restore', 'snooze', 'ignore', 'recall', 'recall_all'], true)
        || (in_array($action, ['restore', 'ignore'], true) && !$confirmed)
        || ($action !== 'recall_all' && preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1)
    ) {
        return ['outcome' => $outcome, 'audit' => configuration_audit_read($actorId, true)];
    }
    try {
        if ($action === 'restore') {
            $outcome = configuration_audit_restore($findingId, $fingerprint);
        } else {
            $result = configuration_audit_model_transaction(
                static function () use ($action, $actorId, $findingId, $fingerprint): array {
                    $state = configuration_audit_model_lock_state();
                    if ($action === 'recall_all') {
                        configuration_audit_model_recall($actorId, null);
                        return ['outcome' => 'ok'];
                    }
                    $snapshot = configuration_audit_decode($state['payload']);
                    $finding = $snapshot['findings'][$findingId] ?? null;
                    if ($finding === null || !hash_equals($finding['fingerprint'], $fingerprint)) {
                        return ['outcome' => 'stale'];
                    }
                    if ($action === 'recall') {
                        configuration_audit_model_recall($actorId, $findingId);
                        return ['outcome' => 'ok'];
                    }
                    if ((int) $state['generation'] !== (int) $state['published_generation']) {
                        return ['outcome' => 'stale'];
                    }
                    if ($action === 'ignore' && $finding['severity'] === 'critical') {
                        return ['outcome' => 'invalid'];
                    }
                    $now = time();
                    configuration_audit_model_acknowledge(
                        $actorId, $findingId, $fingerprint, $now,
                        $action === 'snooze' ? $now + CONFIGURATION_AUDIT_SNOOZE_SECONDS : null,
                    );
                    return ['outcome' => 'ok'];
                },
            );
            $outcome = $result['outcome'];
        }
    } catch (Throwable) {
        $outcome = 'unavailable';
    }
    return ['outcome' => $outcome, 'audit' => configuration_audit_read($actorId, true)];
}
