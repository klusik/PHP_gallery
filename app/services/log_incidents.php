<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/log_incidents.php
 * Module Type: Service
 * Purpose:
 *   Checkpoint explicitly admitted high-frequency operational diagnostics.
 * Responsibilities:
 *   - Buffer observations per request and bound shared state by policy
 *   - Coordinate live recovery probes and publish bounded Admin log receipts
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

use Closure;
use Throwable;

require_once dirname(__DIR__) . '/policy_constants.php';

use const Gallery\Core\ADMIN_LOG_INCIDENT_SLOT_SCOPES;
use function Gallery\Core\admin_log_incident_slot;
use function Gallery\Core\admin_log_incident_slot_path;

/**
 * Store a lower bound of observed occurrences in a fixed per-installation spool.
 * Each slot has a checkpoint, one stable lock and one fixed scratch file.
 */
final class AdminLogIncidents
{
    /**
     * Space recurring checkpoint writes and recovery probes.
     * Type: int. Units: seconds. Scope: one incident slot.
     * Consumers: observation checkpoints and probe admission.
     * Rationale: bound disk writes and retry live authentication automatically.
     */
    private const CHECKPOINT_SECONDS = 5;

    /**
     * Space operational incident receipt publications.
     * Type: int. Units: seconds. Scope: one operational incident slot.
     * Consumers: publication retries and ongoing incident summaries.
     * Rationale: bound SQL even if Admin log storage was also unavailable.
     */
    private const PUBLISH_SECONDS = 300;

    /**
     * Space summary receipts for expected request refusals.
     * Type: int. Units: seconds. Scope: expected security rejection summaries.
     * Consumers: security telemetry publication.
     * Rationale: one bounded snapshot per day replaces per-rejection writes.
     */
    private const SECURITY_PUBLISH_SECONDS = 86400;

    /**
     * Bound durable bytes in an incident slot.
     * Type: int. Units: bytes. Scope: each checkpoint and fixed scratch file.
     * Consumers: reader and atomic replacement.
     * Rationale: contain malformed state and keep a fixed-size cache namespace.
     */
    private const CHECKPOINT_BYTES = 4096;

    /**
     * Bound the correlation token attached to one incident.
     * Type: int. Units: hexadecimal characters. Scope: one incident correlation.
     * Consumers: Admin log request_id and incident receipts.
     * Rationale: fit the legacy 26-character request_id column.
     */
    private const CORRELATION_LENGTH = 24;

    /**
     * Enumerate the severities accepted for incident receipts.
     * Type: list<string>. Units: severity names. Scope: fixed incident slots.
     * Consumers: observation normalization.
     * Rationale: keep receipts consistent with the structured log vocabulary.
     */
    private const SEVERITIES = ['info', 'warning', 'error', 'critical'];

    /**
     * Enumerate safe schema operation labels that an incident can retain.
     * Type: array<string,list<string>>. Units: owner and operation names.
     * Scope: authentication schema failures across fixed incident scopes.
     * Consumers: observation context validation.
     * Rationale: permit useful operation evidence within the fixed byte budget.
     */
    private const AUTH_OPERATIONS = [
        'auth_persistent_login' => ['restore', 'prune', 'issue', 'revoke_current', 'revoke_user'],
        'auth_user_email' => ['current_user_optional_email'],
        'auth_external_identity' => [
            'linked_account_read', 'subject_login_lookup', 'link_account',
            'disconnect_account', 'touch_login',
        ],
    ];

    /**
     * Enumerate the admitted event reasons; scope ownership lives with the shared slot-path helper.
     * Type: array<string,array{reasons:list<string>}>.
     * Units: event, scope and reason names. Scope: one installation.
     * Consumers: incident observation, receipt routing and recovery.
     * Rationale: bound cache files and context growth under repeated failures.
     */
    private const POLICY = [
        'auth.schema_inspection_unavailable' => [
            'reasons' => ['schema_unknown', 'database_unavailable'],
        ],
        'seo.request_guard_rejected' => [
            'reasons' => [
                'unexpected_parameter', 'invalid_tag_gallery_page',
                'duplicate_tag_gallery_page',
            ],
        ],
        'telemetry.database_observer_flush_failed' => [
            'reasons' => [
                'write_failed_deadlock', 'write_failed_lock_timeout',
                'write_failed_schema', 'write_failed_connection',
                'write_failed_unknown',
            ],
        ],
        'telemetry.ingest_failed' => ['reasons' => ['write_failed']],
        'thumbnail_warmup.disabled' => ['reasons' => ['disabled']],
        'thumbnail_warmup.busy' => ['reasons' => ['busy']],
        'thumbnail_warmup.empty' => ['reasons' => ['empty']],
        'admin_log.archive_maintenance_failed' => [
            'reasons' => ['worker_error', 'workspace_blocked', 'orphan_cleanup_blocked'],
        ],
    ];

    /** @var array<string,array{event_key:string,scope:string,first_seen:float,seen_at:float,severity:string,last_severity:string,reasons:array<string,int>,diagnostics:array<string,int|string>}> */
    private array $pending = [];

    /**
     * Create an incident buffer for an installation and its existing reporter.
     * @param string $directory Private cache directory dedicated to fixed slots.
     * @param Closure(array<string,mixed>):bool $publish Confirms durable receipt of a checkpoint with fingerprint, times, state, severity, counts and safe diagnostics.
     * @return void Initializes request-owned state without touching disk.
     */
    public function __construct(
        private readonly string $directory,
        private readonly Closure $publish,
    ) {
    }

    /**
     * Buffer an explicitly admitted occurrence without doing filesystem or SQL work.
     * @param string $eventKey Fixed event policy key.
     * @param string $reason Fixed reason within that policy.
     * @param array{feature?:string,operation?:string,sqlstate?:string,driver_code?:int,aggregate_count?:int,batch_count?:int,failure_category?:string} $diagnostics Candidate capability, operation, counts and driver codes.
     * @param string $severity Observed severity.
     * @param string $scope Fixed independently recoverable operation within the policy.
     * @return void Updates the bounded request-local buffer for admitted events.
     */
    public function observe(
        string $eventKey,
        string $reason,
        array $diagnostics,
        string $severity,
        string $scope,
    ): void {
        $slot = admin_log_incident_slot($eventKey, $scope);
        if ($slot === null || !in_array($reason, self::POLICY[$eventKey]['reasons'], true)) {
            return;
        }
        $severity = in_array($severity, self::SEVERITIES, true) ? $severity : 'warning';
        $seenAt = microtime(true);
        $observation = $this->pending[$slot] ?? [
            'event_key' => $eventKey,
            'scope' => $scope,
            'first_seen' => $seenAt,
            'seen_at' => 0.0,
            'severity' => 'info',
            'last_severity' => 'info',
            'reasons' => [],
            'diagnostics' => [],
        ];
        $observation['seen_at'] = $seenAt;
        $observation['severity'] = self::maxSeverity($observation['severity'], $severity);
        $observation['last_severity'] = $severity;
        $observation['reasons'][$reason] = ($observation['reasons'][$reason] ?? 0) + 1;
        $observation['diagnostics'] = self::safeDiagnostics($diagnostics);
        $this->pending[$slot] = $observation;
    }

    /**
     * Publish at most one sampled checkpoint per due slot after request work.
     * @param int|null $now Current Unix time, defaults to the request clock.
     * @return void Commits bounded checkpoints and attempts due Admin log receipts.
     */
    public function checkpoint(?int $now = null): void
    {
        $now ??= time();
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $slot => $observation) {
            $path = $this->path($slot);
            $modified = is_file($path) ? @filemtime($path) : false;
            if ($modified !== false && $modified > $now - self::CHECKPOINT_SECONDS) {
                continue;
            }
            $this->record($slot, $observation, $now);
        }
    }

    /**
     * Record positive recovery evidence separately from review status.
     * @param string $eventKey Incident policy key.
     * @param string $scope Independently recoverable operation.
     * @return void Transitions only an existing active slot. Missing or busy state can be checked again.
     */
    public function recover(string $eventKey, string $scope): void
    {
        $verifiedAt = microtime(true);
        $slot = admin_log_incident_slot($eventKey, $scope);
        if ($slot === null) {
            return;
        }
        $path = $this->path($slot);
        if (!is_file($path)) {
            return;
        }
        $state = $this->read($path);
        if (($state['state'] ?? null) !== 'active') {
            return;
        }
        $lock = $this->lock($path);
        if ($lock === false) {
            return;
        }
        try {
            $state = $this->read($path);
            if (($state['state'] ?? null) === 'active' && $state['last_seen'] <= $verifiedAt) {
                $state['state'] = 'recovered';
                $state['recovered_at'] = $verifiedAt;
                $state['report_pending'] = true;
                $state['revision']++;
                $this->commit($path, $state, time(), false);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Admit at most one live probe per active-incident cooldown.
     * @param string $eventKey Incident policy key.
     * @param string $scope Independently recoverable operation.
     * @return bool True allows a fresh check against authoritative storage. False defers the check and grants no authority.
     */
    public function probe(string $eventKey, string $scope): bool
    {
        $slot = admin_log_incident_slot($eventKey, $scope);
        if ($slot === null) {
            return true;
        }
        $path = $this->path($slot);
        if (!is_file($path) || ($this->read($path)['state'] ?? null) !== 'active') {
            return true;
        }
        $probe = $path . '.probe';
        $now = time();
        $modified = @filemtime($probe);
        if ($modified !== false && $modified > $now - self::CHECKPOINT_SECONDS) {
            return false;
        }
        $lock = $this->lock($path);
        if ($lock === false) {
            return false;
        }
        try {
            clearstatcache(true, $probe);
            $modified = @filemtime($probe);
            if ($modified !== false && $modified > $now - self::CHECKPOINT_SECONDS) {
                return false;
            }
            // If checkpoint storage becomes unwritable, a fresh DB check can
            // still recover. The probe never proves a user or schema valid.
            @touch($probe, $now);
            return true;
        } finally {
            fclose($lock);
        }
    }

    /**
     * Read a bounded set of current incident and expected-traffic snapshots.
     * @return list<array<string,mixed>> Sanitized persisted states, including event key, lifecycle, times, reason counts and last known severity.
     */
    public function snapshots(): array
    {
        $snapshots = [];
        foreach (ADMIN_LOG_INCIDENT_SLOT_SCOPES as $key => $scopes) {
            foreach ($scopes as $scope) {
                $state = $this->read($this->path($key . '-' . $scope));
                if ($state !== null) {
                    $snapshots[] = $state;
                }
            }
        }
        return $snapshots;
    }

    /**
     * Publish due snapshots through the existing periodic maintenance owner.
     * @param int|null $now Current Unix time, defaults to the request clock.
     * @return void Attempts pending and periodic snapshots without altering occurrence counts or inferring recovery.
     */
    public function flush(?int $now = null): void
    {
        $now ??= time();
        foreach ($this->snapshots() as $state) {
            if (!$state['report_pending'] || $state['next_report_at'] > $now) {
                continue;
            }
            $slot = admin_log_incident_slot($state['event_key'], $state['scope']);
            if ($slot === null) {
                continue;
            }
            $path = $this->path($slot);
            $lock = $this->lock($path);
            if ($lock === false) {
                continue;
            }
            $publication = null;
            try {
                $current = $this->read($path);
                if ($current !== null && $current['report_pending']
                    && $current['next_report_at'] <= $now
                ) {
                    $publication = $this->commit($path, $current, $now);
                }
            } finally {
                fclose($lock);
            }
            $this->publish($path, $publication);
        }
    }

    /**
     * Merge observations under a short nonblocking lock and claim any due receipt.
     * @param string $slot Fixed file stem.
     * @param array{event_key:string,scope:string,first_seen:float,seen_at:float,severity:string,last_severity:string,reasons:array<string,int>,diagnostics:array<string,int|string>} $observation Current request's aggregate.
     * @param int $now Unix time used for checkpoint spacing.
     * @return void Updates state atomically when the slot is writable and due.
     */
    private function record(string $slot, array $observation, int $now): void
    {
        $path = $this->path($slot);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true)
            && !is_dir($this->directory)
        ) {
            return;
        }
        $lock = $this->lock($path);
        if ($lock === false) {
            return;
        }
        $publication = null;
        try {
            $state = $this->read($path);
            if (($state['recovered_at'] ?? 0) >= $observation['seen_at']) {
                return;
            }
            $previousSeverity = $state['severity'] ?? 'info';
            $severity = self::maxSeverity($previousSeverity, $observation['severity']);
            if ($state !== null && $state['state'] !== 'recovered'
                && $state['checkpoint_at'] > $now - self::CHECKPOINT_SECONDS
                && $previousSeverity === $severity
            ) {
                return;
            }
            if ($state === null || $state['state'] === 'recovered') {
                $state = [
                    'event_key' => $observation['event_key'],
                    'scope' => $observation['scope'],
                    'fingerprint' => hash('sha256', $slot),
                    'state' => self::isExpected($observation['event_key']) ? 'observed' : 'active',
                    'first_seen' => $observation['first_seen'],
                    'recovered_at' => 0,
                    'next_report_at' => $state['next_report_at'] ?? 0,
                    'revision' => $state['revision'] ?? 0,
                    'occurrences' => 0,
                    'reasons' => [],
                ];
                $severity = $observation['severity'];
            }
            foreach ($observation['reasons'] as $reason => $count) {
                $state['reasons'][$reason] = ($state['reasons'][$reason] ?? 0) + $count;
            }
            $state['occurrences'] += array_sum($observation['reasons']);
            if ($observation['seen_at'] >= ($state['last_seen'] ?? 0)) {
                $state['last_seen'] = $observation['seen_at'];
                $state['last_severity'] = $observation['last_severity'];
                $state['diagnostics'] = $observation['diagnostics'];
            }
            $state['severity'] = $severity;
            $state['checkpoint_at'] = $now;
            $state['report_pending'] = true;
            $state['revision']++;
            // Severity changes retain the same bounded publication interval.
            $publication = $this->commit($path, $state, $now);
        } finally {
            fclose($lock);
        }
        $this->publish($path, $publication);
    }

    /**
     * Atomically replace one checkpoint, claiming a due publication before SQL.
     * @param string $path Absolute fixed checkpoint filename.
     * @param array<string,mixed> $state Validated bounded lifecycle state being committed.
     * @param int $now Current Unix time.
     * @param bool $allowReport Whether this post-operation caller can claim a receipt.
     * @return array<string,mixed>|null State to publish outside the lock, or null when deferred or not committed.
     */
    private function commit(
        string $path,
        array $state,
        int $now,
        bool $allowReport = true,
    ): ?array
    {
        $due = $allowReport && $state['report_pending'] && $state['next_report_at'] <= $now;
        if ($due) {
            $interval = self::isExpected($state['event_key'])
                ? self::SECURITY_PUBLISH_SECONDS : self::PUBLISH_SECONDS;
            $state['next_report_at'] = $now + $interval;
            // Claim before SQL and acknowledge only confirmed receipts. An
            // ambiguous commit can repeat a snapshot after the cooldown. It
            // cannot add the observation count to the checkpoint again.
        }
        return $this->write($path, $state) && $due ? $state : null;
    }

    /**
     * Atomically publish one full checkpoint under its slot lock.
     * @param string $path Absolute fixed checkpoint filename.
     * @param array<string,mixed> $state Bounded, validated state with lifecycle and counts.
     * @return bool Whether all bytes were written and atomically renamed.
     */
    private function write(string $path, array $state): bool
    {
        $encoded = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false || strlen($encoded) > self::CHECKPOINT_BYTES) {
            return false;
        }
        $temporary = $path . '.tmp';
        if (@file_put_contents($temporary, $encoded) !== strlen($encoded)
            || !@rename($temporary, $path)
        ) {
            @unlink($temporary);
            return false;
        }
        return true;
    }

    /**
     * Forward one claimed checkpoint to the existing log writer.
     * @param string $path Absolute fixed checkpoint filename.
     * @param array<string,mixed>|null $state Claimed safe checkpoint, or null when no write is due.
     * @return void Acknowledges confirmed receipt of the same revision without observing logger failure.
     */
    private function publish(string $path, ?array $state): void
    {
        if ($state === null) {
            return;
        }
        try {
            if (!($this->publish)($state)) {
                return;
            }
        } catch (Throwable) {
            // The checkpoint is the fallback. Never recursively log a receipt failure.
            return;
        }
        $lock = $this->lock($path);
        if ($lock === false) {
            return;
        }
        try {
            $current = $this->read($path);
            if ($current !== null && $current['revision'] === $state['revision']
                && $current['next_report_at'] === $state['next_report_at']
            ) {
                $current['report_pending'] = false;
                $this->write($path, $current);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Open the stable nonblocking lock for a slot.
     * @param string $path Absolute fixed checkpoint filename.
     * @return resource|false Locked stream or false when unavailable or contended.
     */
    private function lock(string $path): mixed
    {
        $handle = @fopen($path . '.lock', 'c');
        if ($handle !== false && !@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        return $handle;
    }

    /**
     * Load only a bounded checkpoint with the expected policy identity.
     * @param string $path Absolute fixed checkpoint filename.
     * @return array<string,mixed>|null Validated incident checkpoint or null on absence or corruption.
     */
    private function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, self::CHECKPOINT_BYTES + 1);
        if ($bytes === false || strlen($bytes) > self::CHECKPOINT_BYTES) {
            return null;
        }
        $state = json_decode($bytes, true);
        $slot = is_array($state) && is_string($state['event_key'] ?? null)
            && is_string($state['scope'] ?? null)
            ? admin_log_incident_slot($state['event_key'], $state['scope']) : null;
        if ($slot === null || $this->path($slot) !== $path
            || !is_int($state['next_report_at'] ?? null)
            || !is_int($state['checkpoint_at'] ?? null)
            || !is_int($state['occurrences'] ?? null)
            || !is_int($state['revision'] ?? null)
            || !is_bool($state['report_pending'] ?? null)
            || !is_array($state['reasons'] ?? null)
            || !is_array($state['diagnostics'] ?? null)
            || !is_numeric($state['first_seen'] ?? null)
            || !is_numeric($state['last_seen'] ?? null)
            || !is_numeric($state['recovered_at'] ?? null)
            || !in_array($state['state'] ?? null, ['active', 'observed', 'recovered'], true)
            || !in_array($state['severity'] ?? null, self::SEVERITIES, true)
        ) {
            return null;
        }
        $state['fingerprint'] = hash('sha256', $slot);
        if (!in_array($state['last_severity'] ?? null, self::SEVERITIES, true)) {
            $state['last_severity'] = $state['severity'];
        }
        $state['diagnostics'] = self::safeDiagnostics($state['diagnostics']);
        $state['reasons'] = array_filter(
            array_intersect_key($state['reasons'], array_flip(self::POLICY[$state['event_key']]['reasons'])),
            static fn (mixed $count): bool => is_int($count) && $count >= 0,
        );
        return $state;
    }

    /**
     * Compute the file for a known fixed slot.
     * @param string $slot Policy-owned event and scope combination.
     * @return string Absolute checkpoint filename.
     */
    private function path(string $slot): string
    {
        return admin_log_incident_slot_path($slot, $this->directory);
    }

    /**
     * Recognize bounded security telemetry without an operational incident.
     * @param string $eventKey Fixed event key.
     * @return bool Whether the policy records expected traffic.
     */
    private static function isExpected(string $eventKey): bool
    {
        return $eventKey === 'seo.request_guard_rejected'
            || str_starts_with($eventKey, 'thumbnail_warmup.');
    }

    /**
     * Compare two validated severity names.
     * @param string $a Prior severity.
     * @param string $b New severity.
     * @return string Stronger severity.
     */
    private static function maxSeverity(string $a, string $b): string
    {
        return array_search($a, self::SEVERITIES, true) >= array_search($b, self::SEVERITIES, true)
            ? $a : $b;
    }

    /**
     * Derive a stable correlation value for this occurrence of a policy slot.
     * @param array{fingerprint:string,first_seen:float|int} $state Incident identity and start time.
     * @return string Safe digest prefix within the legacy request ID width.
     */
    public static function correlation(array $state): string
    {
        return substr(hash('sha256', $state['fingerprint'] . ':' . $state['first_seen']),
            0, self::CORRELATION_LENGTH);
    }

    /**
     * Keep only typed, bounded diagnostics from the policy owners.
     * @param array<string,mixed> $diagnostics Candidate safe codes and counts.
     * @return array<string,int|string> Approved fields with bounded values.
     */
    private static function safeDiagnostics(array $diagnostics): array
    {
        $safe = [];
        $feature = $diagnostics['feature'] ?? null;
        $operation = $diagnostics['operation'] ?? null;
        if (is_string($feature) && in_array($operation, self::AUTH_OPERATIONS[$feature] ?? [], true)) {
            $safe['feature'] = $feature;
            $safe['operation'] = $operation;
        }
        $sqlstate = $diagnostics['sqlstate'] ?? null;
        if (is_string($sqlstate) && preg_match('/\A[A-Z0-9]{5}\z/', $sqlstate) === 1) {
            $safe['sqlstate'] = $sqlstate;
        }
        foreach (['driver_code', 'aggregate_count', 'batch_count'] as $key) {
            $value = $diagnostics[$key] ?? null;
            if (is_int($value) && $value >= 0) {
                $safe[$key] = $value;
            }
        }
        return $safe;
    }
}

/**
 * Return the Admin log incident buffer for this request.
 * @return AdminLogIncidents Fixed installation-local spool and existing log receipt writer.
 */
function admin_log_incident_buffer(): AdminLogIncidents
{
    static $buffer = null;
    return $buffer ??= new AdminLogIncidents(
        dirname(__DIR__, 2) . '/cache/.admin-log-incidents',
        static function (array $state): bool {
            $level = $state['state'] === 'active' ? $state['severity'] : 'info';
            $receipt = admin_log_event_result(
                $level,
                $state['event_key'],
                match ($state['state']) {
                    'active' => 'Operational incident observed.',
                    'recovered' => 'Operational recovery confirmed.',
                    default => str_starts_with($state['event_key'], 'thumbnail_warmup.')
                        ? 'Background thumbnail warmup could not start.'
                        : 'Expected security refusals observed.',
                },
                [
                    'fingerprint' => $state['fingerprint'],
                    'scope' => $state['scope'],
                    'incident_state' => $state['state'],
                    'first_seen' => $state['first_seen'],
                    'last_seen' => $state['last_seen'],
                    'revision' => $state['revision'],
                    'last_severity' => $state['last_severity'],
                    'occurrences_lower_bound' => $state['occurrences'],
                    'coalesced_observations_lower_bound' => max(0, $state['occurrences'] - 1),
                    'reasons' => $state['reasons'],
                    'diagnostics' => $state['diagnostics'],
                ],
                [
                    'actor_user_id' => null,
                    'severity' => $level,
                    'category' => match ($state['event_key']) {
                        'telemetry.database_observer_flush_failed', 'telemetry.ingest_failed' => 'telemetry',
                        'thumbnail_warmup.disabled', 'thumbnail_warmup.busy', 'thumbnail_warmup.empty' => 'thumbnail',
                        'admin_log.archive_maintenance_failed' => 'admin',
                        default => 'security',
                    },
                    'request_id' => AdminLogIncidents::correlation($state),
                    'route_name' => 'operational_incident',
                    'initial_status' => $state['state'] === 'active' ? 'todo' : 'done',
                ],
            );
            return $receipt['ok'];
        },
    );
}

/**
 * Observe a fixed operational event without consulting the visitor's identity.
 * @param string $eventKey Admitted event policy key.
 * @param string $reason Fixed reason owned by the event policy.
 * @param array{feature?:string,operation?:string,sqlstate?:string,driver_code?:int,aggregate_count?:int,batch_count?:int,failure_category?:string} $diagnostics Safe optional codes and counters.
 * @param string $severity Severity, defaults to warning.
 * @param string $scope Fixed operation within the policy, defaults to its primary slot.
 * @return void Buffers an occurrence and registers one bounded shutdown checkpoint.
 */
function admin_log_incident_observe(
    string $eventKey,
    string $reason,
    array $diagnostics = [],
    string $severity = 'warning',
    string $scope = 'default',
): void {
    static $registered = false;
    $buffer = admin_log_incident_buffer();
    $buffer->observe($eventKey, $reason, $diagnostics, $severity, $scope);
    if (!$registered) {
        $registered = true;
        register_shutdown_function([$buffer, 'checkpoint']);
    }
}

/**
 * Confirm a positively verified recovery.
 * @param string $eventKey Incident policy key.
 * @param string $scope Fixed operation, defaults to the primary slot.
 * @return void Marks a previously active incident recovered when the checkpoint can be committed.
 */
function admin_log_incident_recover(string $eventKey, string $scope = 'default'): void
{
    admin_log_incident_buffer()->recover($eventKey, $scope);
}

/**
 * Coordinate a fresh authoritative check after a transient fault.
 * @param string $eventKey Incident policy key.
 * @param string $scope Fixed operation, defaults to the primary slot.
 * @return bool True admits an actual probe, false defers with no authentication result.
 */
function admin_log_incident_probe(string $eventKey, string $scope = 'default'): bool
{
    return admin_log_incident_buffer()->probe($eventKey, $scope);
}
