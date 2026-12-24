<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/models/photo_upload_operations.php
 * Module Type: Model Module
 * Purpose: Store immutable companion upload admission and commit receipts.
 * Responsibilities:
 *   - Read operations through an exact principal and gallery binding
 *   - Checkpoint the physical installation witness before publication
 *   - Save an image receipt in the same transaction as image registration
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Models;

use LogicException;
use Throwable;
use function Gallery\Core\db;

/**
 * Require an independent photo upload transaction boundary before storage mutation.
 *
 * @return void No active database transaction can hide the filesystem checkpoint.
 * @throws LogicException If an outer transaction is active.
 */
function photo_upload_operation_assert_independent(): void
{
    if (db()->inTransaction()) {
        throw new LogicException('Photo registration requires its own transaction.');
    }
}

/**
 * Commit the exact image registration and receipt together.
 *
 * @param callable():int $register Local image registration and receipt write.
 * @return int Stable registered image ID after commitment.
 * @throws Throwable If the complete change cannot be committed.
 */
function photo_upload_operation_registration_transaction(callable $register): int
{
    photo_upload_operation_assert_independent();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $imageId = $register();
        $pdo->commit();
        return $imageId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Read an operation for a verified principal and exact gallery.
 *
 * @param string $operationId Stable client operation identifier.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param int $galleryId Authorized gallery identifier.
 * @param string $rootHash Digest of the authorized logical gallery root.
 * @return array{request_hash:string,source_sha256:string,source_size:int|string,destination_name:?string,staged_device:int|string|null,staged_inode:int|string|null,image_id:int|string|null,committed_at:?string,postprocessed_at:?string}|null Matching row or no visible operation.
 */
function photo_upload_operation_find(
    string $operationId,
    string $principalHash,
    int $galleryId,
    string $rootHash,
): ?array {
    $stmt = db()->prepare(
        'SELECT request_hash, source_sha256, source_size, destination_name,'
        . ' staged_device, staged_inode, image_id, committed_at, postprocessed_at'
        . ' FROM photo_upload_operations'
        . ' WHERE operation_id = ? AND principal_hash = ? AND gallery_id = ? AND gallery_root_hash = ?',
    );
    $stmt->execute([$operationId, $principalHash, $galleryId, $rootHash]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Admit an upload intent without modifying the original binding on replay.
 *
 * @param string $operationId Stable client operation identifier.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param int $galleryId Authorized gallery identifier.
 * @param string $rootHash Digest of the authorized logical gallery root.
 * @param string $requestHash Digest of immutable upload request semantics.
 * @param string $sourceSha256 SHA-256 of the original bytes.
 * @param int $sourceSize Length in bytes of the original.
 * @return void The immutable intent is available for scoped readback.
 * @throws LogicException If admission would be hidden inside a transaction.
 */
function photo_upload_operation_admit(
    string $operationId,
    string $principalHash,
    int $galleryId,
    string $rootHash,
    string $requestHash,
    string $sourceSha256,
    int $sourceSize,
): void {
    $pdo = db();
    if ($pdo->inTransaction()) {
        throw new LogicException('Photo upload admission requires a durable checkpoint.');
    }
    $stmt = $pdo->prepare(
        'INSERT INTO photo_upload_operations'
        . ' (operation_id, principal_hash, gallery_id, gallery_root_hash, request_hash,'
        . ' source_sha256, source_size, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        . ' ON DUPLICATE KEY UPDATE operation_id = operation_id',
    );
    $stmt->execute([
        $operationId, $principalHash, $galleryId, $rootHash, $requestHash, $sourceSha256, $sourceSize,
    ]);
}

/**
 * Bind one installation witness before publishing an original.
 *
 * @param string $operationId Stable client operation identifier.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param int $galleryId Authorized gallery identifier.
 * @param string $rootHash Digest of the authorized logical gallery root.
 * @param string $destinationName Reserved flat filename.
 * @param int $device Filesystem device of the verified staged original.
 * @param int $inode Filesystem inode of the verified staged original.
 * @return bool Whether a previously unwitnessed operation acquired this witness.
 * @throws LogicException If the witness would be hidden inside a transaction.
 */
function photo_upload_operation_stage(
    string $operationId,
    string $principalHash,
    int $galleryId,
    string $rootHash,
    string $destinationName,
    int $device,
    int $inode,
): bool {
    $pdo = db();
    if ($pdo->inTransaction()) {
        throw new LogicException('Photo upload staging requires a durable checkpoint.');
    }
    $stmt = $pdo->prepare(
        'UPDATE photo_upload_operations'
        . ' SET destination_name = ?, staged_device = ?, staged_inode = ?'
        . ' WHERE operation_id = ? AND principal_hash = ? AND gallery_id = ? AND gallery_root_hash = ?'
        . ' AND destination_name IS NULL AND image_id IS NULL',
    );
    $stmt->execute([$destinationName, $device, $inode, $operationId, $principalHash, $galleryId, $rootHash]);
    return $stmt->rowCount() === 1;
}

/**
 * Record the immutable result of exact image registration before SQL commit.
 *
 * @param string $operationId Stable client operation identifier.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param int $galleryId Authorized gallery identifier.
 * @param string $rootHash Digest of the authorized logical gallery root.
 * @param int $imageId Verified image registered in the current transaction.
 * @return bool Whether the exact registered image recorded its first receipt.
 * @throws LogicException If there is no image registration transaction.
 */
function photo_upload_operation_commit(
    string $operationId,
    string $principalHash,
    int $galleryId,
    string $rootHash,
    int $imageId,
): bool {
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new LogicException('Photo upload receipt requires the image transaction.');
    }
    $stmt = $pdo->prepare(
        'UPDATE photo_upload_operations AS operation'
        . ' JOIN images AS image ON image.id = ? AND image.gallery_id = operation.gallery_id'
        . ' AND image.relative_path_hash = SHA2(operation.destination_name, 256)'
        . ' AND image.checksum_sha256 = operation.source_sha256 AND image.file_size = operation.source_size'
        . ' SET operation.image_id = image.id, operation.committed_at = UTC_TIMESTAMP()'
        . ' WHERE operation.operation_id = ? AND operation.principal_hash = ?'
        . ' AND operation.gallery_id = ? AND operation.gallery_root_hash = ?'
        . ' AND operation.staged_inode IS NOT NULL AND operation.image_id IS NULL',
    );
    $stmt->execute([$imageId, $operationId, $principalHash, $galleryId, $rootHash]);
    return $stmt->rowCount() === 1;
}

/**
 * Record completed derivative and presentation work for the committed original.
 *
 * @param string $operationId Stable client operation identifier.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param int $galleryId Authorized gallery identifier.
 * @param string $rootHash Digest of the authorized logical gallery root.
 * @param int $imageId Exact committed image identifier.
 * @return bool Whether the operation advanced to postprocessing completion.
 */
function photo_upload_operation_complete(
    string $operationId,
    string $principalHash,
    int $galleryId,
    string $rootHash,
    int $imageId,
): bool {
    $stmt = db()->prepare(
        'UPDATE photo_upload_operations SET postprocessed_at = UTC_TIMESTAMP()'
        . ' WHERE operation_id = ? AND principal_hash = ? AND gallery_id = ? AND gallery_root_hash = ?'
        . ' AND image_id = ? AND committed_at IS NOT NULL AND postprocessed_at IS NULL',
    );
    $stmt->execute([$operationId, $principalHash, $galleryId, $rootHash, $imageId]);
    return $stmt->rowCount() === 1;
}
