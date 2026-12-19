<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/models/configuration_audit.php
 * Module Type: Model
 * Purpose: Persist one atomic audit snapshot and account acknowledgements.
 * Responsibilities: Read compact projections and own SQL, locks and transactions.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Models;

use PDO;
use RuntimeException;
use Throwable;
use function Gallery\Core\db;

/**
 * Bound input read by one evaluator even when app_settings contains local additions.
 * Type: int. Units: rows. Scope: Configuration Audit app settings read.
 * Consumers: configuration_audit_model_settings.
 * Rationale: A 1024-row allowance covers shipped preferences and fails closed on
 * much larger installations while excluding per-account language history.
 */
const CONFIGURATION_AUDIT_INPUT_ROWS = 1024;

/**
 * Bound the bytes carried by each application setting in the evaluator.
 * Type: int. Units: bytes per value. Scope: Configuration Audit input.
 * Consumers: configuration_audit_model_settings.
 * Rationale: 4096 bytes covers the longest audited URL and structured choices.
 * Larger unrelated text such as custom styles is represented as unavailable.
 */
const CONFIGURATION_AUDIT_INPUT_BYTES = 4096;

/**
 * Bound the encoded current snapshot.
 * Type: int. Units: bytes. Scope: one persisted Configuration Audit snapshot.
 * Consumers: configuration_audit_model_read, configuration_audit_store.
 * Rationale: 128 KiB covers the bounded canonical setting and policy inventory.
 */
const CONFIGURATION_AUDIT_PAYLOAD_BYTES = 131072;

/**
 * Limit expired acknowledgement cleanup per evaluation.
 * Type: int. Units: rows. Scope: one successful Configuration Audit evaluation.
 * Consumers: configuration_audit_model_prune.
 * Rationale: Delete at most 256 expired rows while expiry itself is immediate
 * on read and stale fingerprints are retired when their snapshot changes.
 */
const CONFIGURATION_AUDIT_EXPIRY_BATCH = 256;

/**
 * Read a fresh, bounded app-settings projection and distinguish oversized values.
 * @return array<string,string|null> Raw transient values, with null for a value
 *     too large to inspect. A query failure or oversized inventory throws.
 */
function configuration_audit_model_settings(): array
{
    $connection = db();
    $statement = $connection->prepare(
        'SELECT setting_key, CASE WHEN OCTET_LENGTH(setting_value) <= ?
            THEN setting_value END AS setting_value
         FROM app_settings WHERE setting_key NOT LIKE ? ESCAPE \'!\'
         ORDER BY setting_key LIMIT ' . (CONFIGURATION_AUDIT_INPUT_ROWS + 1),
    );
    $statement->execute([
        CONFIGURATION_AUDIT_INPUT_BYTES, 'admin!_interface!_language.%',
    ]);
    $settings = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
    if (count($settings) > CONFIGURATION_AUDIT_INPUT_ROWS) {
        throw new RuntimeException('Configuration Audit input capacity exceeded.');
    }
    return $settings;
}

/**
 * Read only the timing and freshness evidence used by scheduler admission.
 * @return array{generation:int,published_generation:int,last_attempt_at:?int,
 *     last_success_at:?int,last_duration_ms:?int,outcome:string,total:int}|null
 *     Observed singleton row, or null until schema initialization.
 */
function configuration_audit_model_timing(): ?array
{
    $row = db()->query(
        'SELECT generation, published_generation, last_attempt_at,
            last_success_at, last_duration_ms, outcome, total
         FROM configuration_audit_state WHERE id = 1',
    )->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Read the current snapshot and this account's live acknowledgements atomically.
 * @param int|null $actorId Existing fully authorized account ID or no account scope.
 * @param int $now UTC epoch for acknowledgement expiry.
 * @param bool $detail Include the bounded payload and one acknowledgement map.
 * @return array<string,int|string|null>|null Snapshot metadata with acknowledgement
 *     count, optional payload and JSON map of finding IDs to expiry epochs.
 */
function configuration_audit_model_read(
    ?int $actorId,
    int $now,
    bool $detail,
): ?array {
    $acknowledgements = $actorId === null
        ? ($detail ? 'NULL' : '0')
        : '(SELECT ' . ($detail ? 'JSON_OBJECTAGG(finding_id, expires_at)' : 'COUNT(*)')
            . ' FROM configuration_audit_acknowledgements WHERE actor_id = ?
                AND (expires_at IS NULL OR expires_at > ?))';
    $payload = $detail
        ? ', CASE WHEN OCTET_LENGTH(payload) <= ' . CONFIGURATION_AUDIT_PAYLOAD_BYTES
            . ' THEN payload END AS payload'
        : '';
    $statement = db()->prepare(
        'SELECT generation, published_generation, last_attempt_at, last_success_at, outcome,
            revision, total, non_default, issues, recommendations, critical, covered, '
            . $acknowledgements . ' AS acknowledgements' . $payload
            . ' FROM configuration_audit_state WHERE id = 1',
    );
    $statement->execute($actorId === null ? [] : [$actorId, $now]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Mark a committed configuration change. Under a caller-owned transaction the
 * increment becomes visible with that same commit and rolls back with it.
 * @return void Increments only the singleton's revision counter.
 */
function configuration_audit_model_mark_changed(): void
{
    db()->exec('UPDATE configuration_audit_state SET generation = generation + 1 WHERE id = 1');
}

/**
 * Acquire the nonblocking installation database lease for evaluations.
 * @return bool Whether this connection owns the lease.
 */
function configuration_audit_model_acquire(): bool
{
    return (int) db()->query(
        "SELECT GET_LOCK(CONCAT('pg_configuration_audit_', LEFT(SHA2(DATABASE(), 256), 32)), 0)",
    )->fetchColumn() === 1;
}

/**
 * Release the same connection's installation database lease.
 * @return void Releases its advisory lock. Disconnect also releases it.
 */
function configuration_audit_model_release(): void
{
    db()->query(
        "SELECT RELEASE_LOCK(CONCAT('pg_configuration_audit_', LEFT(SHA2(DATABASE(), 256), 32)))",
    )->closeCursor();
}

/**
 * Record an admitted attempt or its nonpublishing outcome independently of the payload.
 * @param int $at UTC epoch of the admitted attempt.
 * @param 'running'|'failed'|'superseded' $outcome Attempt status from the evaluator.
 * @return void Updates attempt evidence without touching last success.
 */
function configuration_audit_model_record_attempt(int $at, string $outcome): void
{
    db()->prepare(
        'UPDATE configuration_audit_state SET last_attempt_at = ?, outcome = ? WHERE id = 1',
    )->execute([$at, $outcome]);
}

/**
 * Execute a short audit publication or action in its own transaction.
 * @param callable():array<string,mixed> $write Existing model/service operations
 *     to commit atomically on the active database connection.
 * @return array<string,mixed> Operation result after a successful commit.
 */
function configuration_audit_model_transaction(callable $write): array
{
    $connection = db();
    if ($connection->inTransaction() || !$connection->beginTransaction()) {
        throw new RuntimeException('Configuration Audit transaction unavailable.');
    }
    try {
        $result = $write();
        if (!$connection->commit()) {
            throw new RuntimeException('Configuration Audit commit unavailable.');
        }
        return $result;
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        throw $exception;
    }
}

/**
 * Lock the current state before changing it or its acknowledgement set.
 * @return array{generation:int,published_generation:int,revision:?string,
 *     outcome:string,payload:?string} Locked state, or throws if unavailable.
 */
function configuration_audit_model_lock_state(): array
{
    $row = db()->query(
        'SELECT generation, published_generation, revision, outcome,
            CASE WHEN OCTET_LENGTH(payload) <= ' . CONFIGURATION_AUDIT_PAYLOAD_BYTES
            . ' THEN payload END AS payload
         FROM configuration_audit_state WHERE id = 1 FOR UPDATE',
    )->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new RuntimeException('Configuration Audit state unavailable.');
    }
    return $row;
}

/**
 * Lock an existing canonical app-setting override before an isolated restore.
 * @param string $key Selected canonical storage key.
 * @return bool Whether there is an explicit row to restore under the lock.
 */
function configuration_audit_model_lock_override(string $key): bool
{
    $statement = db()->prepare(
        'SELECT setting_key FROM app_settings WHERE setting_key = ? FOR UPDATE',
    );
    $statement->execute([$key]);
    return $statement->fetchColumn() !== false;
}

/**
 * Replace only changed audit content and its compact summary.
 * @param string $revision Digest of the sanitized canonical payload.
 * @param string $payload Sanitized JSON snapshot including coverage and findings.
 * @param array{total:int,non_default:int,issues:int,recommendations:int,
 *     critical:int,covered:int} $counts Counts computed over that same payload.
 * @return void Replaces the payload and count fields in the current transaction.
 */
function configuration_audit_model_store(
    string $revision,
    string $payload,
    array $counts,
): void {
    db()->prepare(
        'UPDATE configuration_audit_state
         SET revision = ?, payload = ?, total = ?, non_default = ?, issues = ?,
            recommendations = ?, critical = ?, covered = ? WHERE id = 1',
    )->execute([
        $revision, $payload, $counts['total'], $counts['non_default'],
        $counts['issues'], $counts['recommendations'], $counts['critical'],
        $counts['covered'],
    ]);
}

/**
 * Record the successful generation without rewriting the audit payload.
 * @param int $generation Generation captured before evaluation.
 * @param int $at Successful evaluation UTC epoch.
 * @param int $durationMs Monotonic evaluation and publication preparation duration.
 * @return void Updates success/freshness metadata inside the publication transaction.
 */
function configuration_audit_model_complete(
    int $generation,
    int $at,
    int $durationMs,
): void {
    db()->prepare(
        "UPDATE configuration_audit_state SET published_generation = ?,
            last_success_at = ?, last_duration_ms = ?, outcome = 'succeeded' WHERE id = 1",
    )->execute([$generation, $at, $durationMs]);
}

/**
 * Retire obsolete fingerprints on publication and remove a bounded expiry batch.
 * @param array<string,string>|null $fingerprints Current finding IDs and digests,
 *     or null when their published identities and states are unchanged.
 * @param int $now UTC epoch at which an expiry becomes effective.
 * @return void Keeps current acknowledgements and deletes obsolete/expired entries.
 */
function configuration_audit_model_prune(?array $fingerprints, int $now): void
{
    $connection = db();
    if ($fingerprints === []) {
        $connection->exec('DELETE FROM configuration_audit_acknowledgements');
    } elseif ($fingerprints !== null) {
        $placeholders = implode(', ', array_fill(0, count($fingerprints), '(?, ?)'));
        $parameters = [];
        foreach ($fingerprints as $id => $fingerprint) {
            $parameters[] = $id;
            $parameters[] = $fingerprint;
        }
        $connection->prepare(
            'DELETE FROM configuration_audit_acknowledgements
             WHERE (finding_id, fingerprint) NOT IN (' . $placeholders . ')',
        )->execute($parameters);
    }
    $connection->prepare(
        'DELETE FROM configuration_audit_acknowledgements
         WHERE expires_at <= ? ORDER BY expires_at LIMIT ' . CONFIGURATION_AUDIT_EXPIRY_BATCH,
    )->execute([$now]);
}

/**
 * Acknowledge one applicable state without creating history.
 * @param int $actorId Existing fully authorized account ID.
 * @param string $id Validated stable finding ID.
 * @param string $fingerprint Current normalized safe state digest.
 * @param int $now Server UTC epoch at confirmation.
 * @param int|null $expiresAt UTC expiry, or null for a permanent acknowledgement.
 * @return void Upserts exactly one account/finding pair.
 */
function configuration_audit_model_acknowledge(
    int $actorId,
    string $id,
    string $fingerprint,
    int $now,
    ?int $expiresAt,
): void {
    db()->prepare(
        'INSERT INTO configuration_audit_acknowledgements
            (actor_id, finding_id, fingerprint, created_at, expires_at)
         VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE fingerprint = VALUES(fingerprint),
            created_at = VALUES(created_at), expires_at = VALUES(expires_at)',
    )->execute([$actorId, $id, $fingerprint, $now, $expiresAt]);
}

/**
 * Recall one or all acknowledgements of the same administrator.
 * @param int $actorId Existing fully authorized account ID.
 * @param string|null $id Selected finding, or null for RCL.
 * @return void Removes only the authorized account's matching set.
 */
function configuration_audit_model_recall(int $actorId, ?string $id): void
{
    $statement = db()->prepare(
        'DELETE FROM configuration_audit_acknowledgements WHERE actor_id = ?'
        . ($id === null ? '' : ' AND finding_id = ?'),
    );
    $statement->execute($id === null ? [$actorId] : [$actorId, $id]);
}
