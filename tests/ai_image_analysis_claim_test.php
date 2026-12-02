<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/ai_image_analysis_claim_test.php
 * Module Type: Database Regression Test
 * Purpose: Prove AI heartbeat and result writes retain exact live claim ownership.
 * Responsibilities:
 *   - Replace a claim after preliminary validation and refuse stale writes
 *   - Verify successful heartbeats and claim replacement use existing schema
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once __DIR__ . '/support/gallery_workflow_safety.php';

use function Gallery\Services\ai_image_analysis_claim_token_hash;
use function Gallery\Services\ai_image_analysis_claim_next_job_with_attempt;
use function Gallery\Services\ai_image_analysis_claim_attempt_status;
use function Gallery\Services\ai_image_analysis_claim_next_job;
use function Gallery\Services\ai_image_analysis_complete_success;
use function Gallery\Services\ai_image_analysis_record_heartbeat;
use function Gallery\Services\ai_image_analysis_validate_claim;
use function Gallery\Models\ai_image_analysis_model_claim_recovery_clock;
use function GalleryWorkflow\check;
use function GalleryWorkflow\validateFixture;

/**
 * Purpose: Identify one disposable AI claim fixture without colliding with rows.
 * Type: int. Units: random bytes. Scope: one isolated AI queue regression.
 * Consumers: random_bytes. Rationale: Eight bytes make each job key unique.
 */
const AI_CLAIM_FIXTURE_ID_BYTES = 8;

/**
 * Purpose: Match the existing server claim-token entropy in this fixture.
 * Type: int. Units: random bytes. Scope: synthetic AI claim identities.
 * Consumers: random_bytes. Rationale: The server mints 32-byte raw claim tokens.
 */
const AI_CLAIM_FIXTURE_TOKEN_BYTES = 32;

/**
 * Match the server-time recovery identifier's random suffix entropy.
 * Type: int. Units: random bytes. Scope: one synthetic AI claim attempt.
 * Consumers: random_bytes in the recovery regression fixture.
 * Rationale: Twenty-eight bytes produce the required 56 lowercase hex digits.
 */
const AI_CLAIM_FIXTURE_ATTEMPT_ENTROPY_BYTES = 28;

if (!getenv('GALLERY_WORKFLOW_FIXTURE')) {
    $required = getenv('GALLERY_WORKFLOW_REQUIRED') === '1';
    echo ($required ? 'BLOCKED' : 'SKIP')
        . " AI claim regression requires an owned disposable database\n";
    exit($required ? 1 : 0);
}

$directory = validateFixture(
    (string) getenv('GALLERY_WORKFLOW_FIXTURE'),
    (string) getenv('GALLERY_WORKFLOW_TOKEN'),
);
$verified = \GalleryWorkflow\fixtureDatabase(
    $directory,
    (string) getenv('GALLERY_WORKFLOW_TOKEN'),
);
require $directory . '/app/bootstrap_full.php';
$pdo = \Gallery\Core\db();
$claimLeaseSeconds = \Gallery\Services\AI_IMAGE_ANALYSIS_DEFAULT_LEASE_SECONDS;
check(
    $pdo->query('SELECT DATABASE()')->fetchColumn()
        === $verified->query('SELECT DATABASE()')->fetchColumn(),
    'The application must use the owned workflow database.',
);
$image = $pdo->query(
    'SELECT id, gallery_id, checksum_sha256, file_size, modified_at '
        . 'FROM images ORDER BY id LIMIT 1',
)->fetch();
check(is_array($image), 'The workflow fixture must provide one image.');
$imageId = (int) $image['id'];
$galleryId = (int) $image['gallery_id'];
$jobKey = hash('sha256', bin2hex(random_bytes(AI_CLAIM_FIXTURE_ID_BYTES)));
$modelName = 'claim-regression-' . bin2hex(random_bytes(AI_CLAIM_FIXTURE_ID_BYTES));
$modelVersion = '1';
$recoveryModelName = 'claim-recovery-'
    . bin2hex(random_bytes(AI_CLAIM_FIXTURE_ID_BYTES));
$recoveryModelVersion = '1';
$emptyModelName = 'claim-empty-'
    . bin2hex(random_bytes(AI_CLAIM_FIXTURE_ID_BYTES));
$emptyModelVersion = '1';
$recoveryApiKey = 'fixture-' . bin2hex(random_bytes(AI_CLAIM_FIXTURE_TOKEN_BYTES));
$mismatchApiKey = 'fixture-' . bin2hex(random_bytes(AI_CLAIM_FIXTURE_TOKEN_BYTES));
$recoveryWorkerId = 'fixture-recovery-worker';
$recoveryAttemptId = sprintf('%08x', time())
    . bin2hex(random_bytes(AI_CLAIM_FIXTURE_ATTEMPT_ENTROPY_BYTES));
$emptyAttemptId = sprintf('%08x', time())
    . bin2hex(random_bytes(AI_CLAIM_FIXTURE_ATTEMPT_ENTROPY_BYTES));
$oldToken = bin2hex(random_bytes(AI_CLAIM_FIXTURE_TOKEN_BYTES));
$replacementToken = bin2hex(random_bytes(AI_CLAIM_FIXTURE_TOKEN_BYTES));
$oldTokenHash = ai_image_analysis_claim_token_hash($oldToken);
$replacementHash = ai_image_analysis_claim_token_hash($replacementToken);
$now = \Gallery\Core\now_sql();
$insertRecoveryToken = $pdo->prepare(
    'INSERT INTO gallery_upload_tokens '
        . '(gallery_id, token_hash, label, active, created_at) '
        . 'VALUES (?, ?, ?, 1, ?)',
);
$insertRecoveryToken->execute([
    $galleryId,
    hash('sha256', $recoveryApiKey),
    'AI claim recovery fixture',
    $now,
]);
$recoveryTokenId = (int) $pdo->lastInsertId();
$insertRecoveryToken->execute([
    $galleryId,
    hash('sha256', $mismatchApiKey),
    'AI claim recovery scope fixture',
    $now,
]);
$mismatchTokenId = (int) $pdo->lastInsertId();
$expiry = date(
    'Y-m-d H:i:s',
    time() + $claimLeaseSeconds,
);
$insert = $pdo->prepare("INSERT INTO image_ai_analysis_jobs (
    gallery_id, image_id, job_key, model_name, model_version,
    state, claim_owner, claim_token_hash, claim_expires_at, claimed_at,
    heartbeat_at, progress_percent, progress_message, attempt_count,
    created_at, updated_at
) VALUES (?, ?, ?, ?, ?, 'claimed', ?, ?, ?, ?, ?, 0, 'Fixture claim', 0, ?, ?)");
$insert->execute([
    $galleryId,
    $imageId,
    $jobKey,
    $modelName,
    $modelVersion,
    'fixture-old-owner',
    $oldTokenHash,
    $expiry,
    $now,
    $now,
    $now,
    $now,
]);
$jobId = (int) $pdo->lastInsertId();

try {
    check(
        ai_image_analysis_record_heartbeat(
            $galleryId,
            $jobId,
            $oldToken,
            $claimLeaseSeconds,
            12,
            'Accepted fixture heartbeat.',
        ),
        'The exact live claim heartbeat must be accepted.',
    );
    $state = $pdo->prepare(
        'SELECT claim_owner, claim_token_hash, progress_percent, progress_message '
            . 'FROM image_ai_analysis_jobs WHERE id = ?',
    );
    $state->execute([$jobId]);
    $accepted = $state->fetch();
    check(
        is_array($accepted)
            && $accepted['claim_owner'] === 'fixture-old-owner'
            && hash_equals($oldTokenHash, (string) $accepted['claim_token_hash'])
            && (int) $accepted['progress_percent'] === 12,
        'The accepted heartbeat must retain the exact claim owner.',
    );

    $preliminary = ai_image_analysis_validate_claim(
        $galleryId,
        $jobId,
        $oldToken,
    );
    check(is_array($preliminary), 'The original claim must validate before replacement.');
    $replace = $pdo->prepare("UPDATE image_ai_analysis_jobs
        SET claim_owner = 'fixture-new-owner', claim_token_hash = ?,
            claim_expires_at = ?, progress_percent = 41,
            progress_message = 'Replacement claim'
        WHERE id = ?");
    $replace->execute([$replacementHash, $expiry, $jobId]);

    check(
        !\Gallery\Models\ai_image_analysis_model_heartbeat(
            $galleryId,
            $jobId,
            $oldTokenHash,
            $claimLeaseSeconds,
            88,
            'Stale heartbeat',
        ),
        'A stale heartbeat must be refused after claim replacement.',
    );
    $state->execute([$jobId]);
    $afterHeartbeat = $state->fetch();
    check(
        is_array($afterHeartbeat)
            && $afterHeartbeat['claim_owner'] === 'fixture-new-owner'
            && hash_equals(
                $replacementHash,
                (string) $afterHeartbeat['claim_token_hash'],
            )
            && (int) $afterHeartbeat['progress_percent'] === 41
            && $afterHeartbeat['progress_message'] === 'Replacement claim',
        'A stale heartbeat must not update a replacement claimant.',
    );

    check(
        !\Gallery\Models\ai_image_analysis_model_complete_success(
            $galleryId,
            $jobId,
            $oldTokenHash,
            $imageId,
            $modelName,
            $modelVersion,
            null,
            null,
            null,
            '{"stale":true}',
            'stale result',
            $now,
        ),
        'A stale success must be refused after claim replacement.',
    );
    $metadata = $pdo->prepare(
        'SELECT id FROM image_ai_metadata WHERE image_id = ? AND model_name = ? '
            . 'AND model_version = ? LIMIT 1',
    );
    $metadata->execute([$imageId, $modelName, $modelVersion]);
    check(
        $metadata->fetchColumn() === false,
        'A rejected stale success must not publish metadata.',
    );
    $state->execute([$jobId]);
    $afterSuccess = $state->fetch();
    check(
        is_array($afterSuccess)
            && $afterSuccess['claim_owner'] === 'fixture-new-owner'
            && hash_equals(
                $replacementHash,
                (string) $afterSuccess['claim_token_hash'],
            ),
        'A stale success must leave the replacement claim intact.',
    );
    check(
        !\Gallery\Models\ai_image_analysis_model_complete_failure(
            $galleryId,
            $jobId,
            $oldTokenHash,
            false,
            $now,
            $expiry,
            'Stale failure',
        ),
        'A stale failure must be refused after claim replacement.',
    );
    $state->execute([$jobId]);
    $afterFailure = $state->fetch();
    check(
        is_array($afterFailure)
            && $afterFailure['claim_owner'] === 'fixture-new-owner'
            && hash_equals(
                $replacementHash,
                (string) $afterFailure['claim_token_hash'],
            ),
        'A stale failure must leave the replacement claim intact.',
    );

    $expire = $pdo->prepare(
        'UPDATE image_ai_analysis_jobs SET claim_expires_at = ? WHERE id = ?',
    );
    $expire->execute([
        date(
            'Y-m-d H:i:s',
            time() - \Gallery\Services\AI_IMAGE_ANALYSIS_MIN_LEASE_SECONDS,
        ),
        $jobId,
    ]);
    $freshJob = ai_image_analysis_claim_next_job(
        $galleryId,
        'fixture-restarted-worker',
        $modelName,
        $modelVersion,
        \Gallery\Services\AI_IMAGE_ANALYSIS_MIN_LEASE_SECONDS,
    );
    check(
        is_array($freshJob)
            && (int) $freshJob['job_id'] === $jobId
            && !hash_equals($oldToken, (string) $freshJob['claim_token']),
        'Server requeue must issue a fresh token for a restarted worker.',
    );
    check(
        !ai_image_analysis_record_heartbeat(
            $galleryId,
            $jobId,
            $oldToken,
            \Gallery\Services\AI_IMAGE_ANALYSIS_MIN_LEASE_SECONDS,
            90,
            'Old process heartbeat',
        ),
        'The old process token must not extend the fresh server claim.',
    );
    check(
        !ai_image_analysis_complete_success(
            $galleryId,
            $jobId,
            $oldToken,
            ['stale' => true],
            'stale after requeue',
        ),
        'The old process token must not publish after server requeue.',
    );
    $state->execute([$jobId]);
    $afterRequeue = $state->fetch();
    check(
        is_array($afterRequeue)
            && $afterRequeue['claim_owner'] === 'fixture-restarted-worker'
            && hash_equals(
                ai_image_analysis_claim_token_hash(
                    (string) $freshJob['claim_token'],
                ),
                (string) $afterRequeue['claim_token_hash'],
            ),
        'Fresh server ownership must remain unchanged after stale requests.',
    );
    check(
        ai_image_analysis_complete_success(
            $galleryId,
            $jobId,
            (string) $freshJob['claim_token'],
            ['fresh' => true],
            'fresh server result',
        ),
        'The fresh server-issued token must be allowed to publish its result.',
    );
    $metadata->execute([$imageId, $modelName, $modelVersion]);
    $storedMetadataId = $metadata->fetchColumn();
    check(
        is_int($storedMetadataId) || ctype_digit((string) $storedMetadataId),
        'The fresh exact-token result must be persisted.',
    );
    check(
        ai_image_analysis_complete_success(
            $galleryId,
            $jobId,
            (string) $freshJob['claim_token'],
            ['stale-replay' => true],
            'stale replay',
        ),
        'An exact completed token must receive its existing success receipt.',
    );
    $storedPayload = $pdo->prepare(
        'SELECT metadata_json FROM image_ai_metadata WHERE image_id = ? '
            . 'AND model_name = ? AND model_version = ? LIMIT 1',
    );
    $storedPayload->execute([$imageId, $modelName, $modelVersion]);
    $storedJson = $storedPayload->fetchColumn();
    check(
        is_string($storedJson)
            && str_contains($storedJson, '"fresh":true')
            && !str_contains($storedJson, 'stale-replay'),
        'An exact completed replay must not replace its stored result.',
    );

    $recoveryJobInsert = $pdo->prepare("INSERT INTO image_ai_analysis_jobs (
        gallery_id, image_id, job_key, model_name, model_version,
        source_checksum_sha256, source_file_size, source_modified_at,
        state, attempt_count, created_at, updated_at
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'queued', 0, ?, ?)");
    $recoveryJobInsert->execute([
        $galleryId,
        $imageId,
        hash('sha256', bin2hex(random_bytes(AI_CLAIM_FIXTURE_ID_BYTES))),
        $recoveryModelName,
        $recoveryModelVersion,
        $image['checksum_sha256'],
        $image['file_size'],
        $image['modified_at'],
        $now,
        $now,
    ]);
    $firstRecoveryJobId = (int) $pdo->lastInsertId();
    $recoveryJobInsert->execute([
        $galleryId,
        $imageId,
        hash('sha256', bin2hex(random_bytes(AI_CLAIM_FIXTURE_ID_BYTES))),
        $recoveryModelName,
        $recoveryModelVersion,
        $image['checksum_sha256'],
        $image['file_size'],
        $image['modified_at'],
        $now,
        $now,
    ]);
    $secondRecoveryJobId = (int) $pdo->lastInsertId();

    $unknownRecoveryStatus = ai_image_analysis_claim_attempt_status(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $recoveryAttemptId,
    );
    check(
        ($unknownRecoveryStatus['state'] ?? '') === 'unknown',
        'Status absence must remain unknown until the same attempt is replayed.',
    );
    $recoveryClaim = ai_image_analysis_claim_next_job_with_attempt(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $claimLeaseSeconds,
        $recoveryAttemptId,
    );
    check(
        ($recoveryClaim['state'] ?? '') === 'claimed'
            && (int) ($recoveryClaim['job']['job_id'] ?? 0)
                === $firstRecoveryJobId,
        'The first recovery attempt must claim exactly its selected job.',
    );
    $replayedClaim = ai_image_analysis_claim_next_job_with_attempt(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $claimLeaseSeconds,
        $recoveryAttemptId,
    );
    check(
        ($replayedClaim['state'] ?? '') === 'claimed'
            && (int) ($replayedClaim['job']['job_id'] ?? 0)
                === $firstRecoveryJobId
            && ($replayedClaim['job']['claim_token'] ?? null)
                === ($recoveryClaim['job']['claim_token'] ?? null),
        'A replay after a lost claim reply must return the exact original claim.',
    );
    $recoveryStatus = ai_image_analysis_claim_attempt_status(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $recoveryAttemptId,
    );
    check(
        ($recoveryStatus['state'] ?? '') === 'claimed'
            && (int) ($recoveryStatus['job']['job_id'] ?? 0)
                === $firstRecoveryJobId,
        'Exact authenticated status must recover the current claim payload.',
    );
    $mismatchedRecoveryStatus = ai_image_analysis_claim_attempt_status(
        $galleryId,
        $mismatchTokenId,
        $mismatchApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $recoveryAttemptId,
    );
    check(
        ($mismatchedRecoveryStatus['state'] ?? '') === 'scope_mismatch'
            && ($mismatchedRecoveryStatus['job'] ?? null) === null,
        'A different authenticated upload-key identity must not read the claim.',
    );
    $secondJobState = $pdo->prepare(
        'SELECT state FROM image_ai_analysis_jobs WHERE id = ?',
    );
    $secondJobState->execute([$secondRecoveryJobId]);
    check(
        $secondJobState->fetchColumn() === 'queued',
        'Replaying one attempt must not claim a different eligible job.',
    );
    check(
        ai_image_analysis_complete_success(
            $galleryId,
            $firstRecoveryJobId,
            (string) $recoveryClaim['job']['claim_token'],
            ['restart_recovery' => true],
            'restart recovery fixture',
        ),
        'The derived recovery claim token must complete the original job.',
    );
    $completedRecoveryStatus = ai_image_analysis_claim_attempt_status(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $recoveryAttemptId,
    );
    check(
        ($completedRecoveryStatus['state'] ?? '') === 'succeeded'
            && ($completedRecoveryStatus['job'] ?? null) === null,
        'Terminal status must confirm the committed recovery result.',
    );
    $terminalClaimReplay = ai_image_analysis_claim_next_job_with_attempt(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $claimLeaseSeconds,
        $recoveryAttemptId,
    );
    check(
        ($terminalClaimReplay['state'] ?? '') === 'succeeded'
            && ($terminalClaimReplay['job'] ?? null) === null,
        'A committed attempt replay must not select another job.',
    );

    $emptySources = $pdo->prepare(
        'SELECT id, checksum_sha256, file_size, modified_at '
            . 'FROM images WHERE gallery_id = ?',
    );
    $emptySources->execute([$galleryId]);
    $emptyMetadata = $pdo->prepare("INSERT INTO image_ai_metadata (
        image_id, model_name, model_version, source_checksum_sha256,
        source_file_size, source_modified_at, metadata_json, searchable_text,
        generated_at, created_at, updated_at
    ) VALUES (?, ?, ?, ?, ?, ?, '{}', NULL, ?, ?, ?)");
    foreach ($emptySources->fetchAll(PDO::FETCH_ASSOC) as $source) {
        $emptyMetadata->execute([
            (int) $source['id'],
            $emptyModelName,
            $emptyModelVersion,
            $source['checksum_sha256'],
            $source['file_size'],
            $source['modified_at'],
            $now,
            $now,
            $now,
        ]);
    }
    $emptyClaim = ai_image_analysis_claim_next_job_with_attempt(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $emptyModelName,
        $emptyModelVersion,
        $claimLeaseSeconds,
        $emptyAttemptId,
    );
    check(
        ($emptyClaim['state'] ?? '') === 'empty'
            && ($emptyClaim['job'] ?? null) === null,
        'An empty queue response must be recorded for the exact attempt.',
    );
    $emptyStatus = ai_image_analysis_claim_attempt_status(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $emptyModelName,
        $emptyModelVersion,
        $emptyAttemptId,
    );
    check(
        ($emptyStatus['state'] ?? '') === 'empty'
            && ($emptyStatus['job'] ?? null) === null,
        'Restart status must preserve the original empty-queue outcome.',
    );
    $pdo->prepare(
        'DELETE FROM image_ai_metadata WHERE image_id = ? AND model_name = ? '
            . 'AND model_version = ?',
    )->execute([$imageId, $emptyModelName, $emptyModelVersion]);
    $emptyReplay = ai_image_analysis_claim_next_job_with_attempt(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $emptyModelName,
        $emptyModelVersion,
        $claimLeaseSeconds,
        $emptyAttemptId,
    );
    $emptyJobCount = $pdo->prepare(
        'SELECT COUNT(*) FROM image_ai_analysis_jobs WHERE model_name = ? '
            . 'AND model_version = ?',
    );
    $emptyJobCount->execute([$emptyModelName, $emptyModelVersion]);
    check(
        ($emptyReplay['state'] ?? '') === 'empty'
            && (int) $emptyJobCount->fetchColumn() === 0,
        'An empty-attempt replay must not claim or enqueue later eligible work.',
    );

    $staleAttemptId = sprintf(
        '%08x',
        time()
            - \Gallery\Services\AI_IMAGE_ANALYSIS_CLAIM_ATTEMPT_ADMISSION_SECONDS
            - 1,
    ) . bin2hex(random_bytes(AI_CLAIM_FIXTURE_ATTEMPT_ENTROPY_BYTES));
    $staleAttempt = ai_image_analysis_claim_next_job_with_attempt(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $claimLeaseSeconds,
        $staleAttemptId,
    );
    check(
        ($staleAttempt['state'] ?? '') === 'rejected'
            && ($staleAttempt['job'] ?? null) === null,
        'A stale attempt must be rejected after the unique-key admission fence.',
    );
    $staleAttemptStatus = ai_image_analysis_claim_attempt_status(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $staleAttemptId,
    );
    check(
        ($staleAttemptStatus['state'] ?? '') === 'rejected'
            && ($staleAttemptStatus['job'] ?? null) === null,
        'A stale unknown status must acquire the fence before rejection.',
    );

    $futureFloor = time() + 1;
    $pdo->prepare(
        'UPDATE image_ai_claim_recovery_clocks '
            . 'SET admission_floor_epoch = ? WHERE upload_token_id = ?',
    )->execute([$futureFloor, $recoveryTokenId]);
    $pdo->prepare(
        'UPDATE image_ai_claim_attempts SET retain_until = ? '
            . 'WHERE upload_token_id = ? AND attempt_hash = ?',
    )->execute([
        date('Y-m-d H:i:s', time() - 1),
        $recoveryTokenId,
        hash('sha256', $recoveryAttemptId),
    ]);
    $purgedReplay = ai_image_analysis_claim_next_job_with_attempt(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $claimLeaseSeconds,
        $recoveryAttemptId,
    );
    check(
        ($purgedReplay['state'] ?? '') === 'rejected'
            && ($purgedReplay['job'] ?? null) === null,
        'A purged old attempt must not be admitted under the advanced floor.',
    );
    $backwardClock = ai_image_analysis_model_claim_recovery_clock(
        $pdo,
        $recoveryTokenId,
        \Gallery\Services\AI_IMAGE_ANALYSIS_CLAIM_ATTEMPT_ADMISSION_SECONDS,
        false,
        time() - 7200,
    );
    check(
        $backwardClock['server_time']
            === $futureFloor
                + \Gallery\Services\AI_IMAGE_ANALYSIS_CLAIM_ATTEMPT_ADMISSION_SECONDS,
        'The per-key server clock must not move backward after retention pruning.',
    );
    $backwardReplayStatus = ai_image_analysis_claim_attempt_status(
        $galleryId,
        $recoveryTokenId,
        $recoveryApiKey,
        $recoveryWorkerId,
        $recoveryModelName,
        $recoveryModelVersion,
        $recoveryAttemptId,
    );
    check(
        ($backwardReplayStatus['state'] ?? '') === 'rejected'
            && ($backwardReplayStatus['job'] ?? null) === null,
        'A purged attempt remains rejected after a backward clock observation.',
    );

    echo "PASS AI claims preserve exact-token and restart recovery ownership\n";
} finally {
    $pdo->prepare('DELETE FROM image_ai_metadata WHERE image_id = ? AND model_name = ?')
        ->execute([$imageId, $modelName]);
    $pdo->prepare(
        'DELETE FROM image_ai_analysis_jobs WHERE gallery_id = ? AND model_name = ? '
            . 'AND model_version = ?',
    )->execute([$galleryId, $modelName, $modelVersion]);
    $pdo->prepare(
        'DELETE FROM image_ai_metadata WHERE model_name IN (?, ?)',
    )->execute([$recoveryModelName, $emptyModelName]);
    $pdo->prepare(
        'DELETE FROM image_ai_analysis_jobs WHERE model_name IN (?, ?)',
    )->execute([$recoveryModelName, $emptyModelName]);
    $pdo->prepare(
        'DELETE FROM image_ai_claim_attempts WHERE upload_token_id = ? '
            . 'AND model_name IN (?, ?)',
    )->execute([
        $recoveryTokenId,
        $recoveryModelName,
        $emptyModelName,
    ]);
    $pdo->prepare(
        'DELETE FROM gallery_upload_tokens WHERE id IN (?, ?)',
    )->execute([$recoveryTokenId, $mismatchTokenId]);
}
