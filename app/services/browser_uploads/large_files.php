<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/browser_uploads/large_files.php
 * Module Type: Service Part
 * Purpose: Stage complete browser originals across bounded requests.
 * Responsibilities:
 *   - Bind private transfers to the authenticated actor and destination.
 *   - Stream and acknowledge an exact contiguous prefix of one original.
 *   - Preserve finalization checkpoints and retire expired staging safely.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Services;

use FilesystemIterator;
use RuntimeException;
use Throwable;

/**
 * Bound simultaneous reservations for original uploads.
 * Type: int. Units: simultaneous reservations. Scope: one installation.
 * Consumers: browser_upload_large_file_begin and staging inventory.
 * Rationale: Bound private space commitments across browsers and administrators.
 * Value: 64 active transfers.
 */
const BROWSER_UPLOAD_LARGE_MAX_ACTIVE = 64;

/**
 * Bound the total space reserved by incomplete browser originals.
 * Type: int. Units: bytes. Scope: all active staging reservations.
 * Consumers: browser_upload_large_file_begin and staging inventory.
 * Rationale: Preserve a shared-hosting disk bound even if free space is unknown.
 * Value: 512 MiB.
 */
const BROWSER_UPLOAD_LARGE_MAX_STAGED_BYTES = 512 * 1024 * 1024;

/**
 * Bound the retained staging and receipt directories.
 * Type: int. Units: transfer records. Scope: one installation.
 * Consumers: browser_upload_large_file_inventory and transfer admission.
 * Rationale: Retain a bounded history for lost responses and limit disk probes.
 * Value: 512 records.
 */
const BROWSER_UPLOAD_LARGE_MAX_RECORDS = 512;

/**
 * Limit the exact fragment history kept with each original.
 * Type: int. Units: acknowledged fragments. Scope: one original.
 * Consumers: browser_upload_large_file_admit.
 * Rationale: Bound exact replay inventory even at a very small request limit.
 * Value: 4096 fragments.
 */
const BROWSER_UPLOAD_LARGE_MAX_CHUNKS = 4096;

/**
 * Bound the encoded manifest read and write size.
 * Type: int. Units: bytes. Scope: one private manifest or final receipt.
 * Consumers: browser_upload_large_file_read_state, browser_upload_large_file_save_state.
 * Rationale: Fit exact fragment receipts and a bounded canonical mutation result.
 * Value: 1 MiB.
 */
const BROWSER_UPLOAD_LARGE_MAX_STATE_BYTES = 1024 * 1024;

/**
 * Reclaim payload bytes after an idle upload or finalization reaches its lease.
 * Type: int. Units: seconds. Scope: incomplete original's retained payload.
 * Consumers: browser_upload_large_file_expire.
 * Rationale: Allow an interrupted browser to resume while reclaiming abandoned originals.
 * Value: 24 hours.
 */
const BROWSER_UPLOAD_LARGE_RECEIVING_TTL = 24 * 60 * 60;

/**
 * Allow limited clock skew between server-rendered policy and admission.
 * Type: int. Units: seconds. Scope: the epoch prefix of a new upload key.
 * Consumers: browser_upload_large_file_assert_new_identity.
 * Rationale: A short future allowance accommodates server time differences and page rendering.
 * Value: Five minutes.
 */
const BROWSER_UPLOAD_LARGE_ID_FUTURE_GRACE = 5 * 60;

/**
 * Keep recovery checkpoints and completion summaries after reclaiming bytes.
 * Type: int. Units: seconds. Scope: expired and terminal transfer receipts.
 * Consumers: browser_upload_large_file_expire.
 * Rationale: Keep ambiguous finalizations and completed results longer than partial data.
 * Value: Seven days.
 */
const BROWSER_UPLOAD_LARGE_RECEIPT_TTL = 7 * 24 * 60 * 60;

/**
 * Bound how many aged workspaces one cleanup pass can inspect.
 * Type: int. Units: expired records. Scope: one bounded cleanup opportunity.
 * Consumers: browser_upload_large_file_inventory.
 * Rationale: Keep unrelated upload admissions responsive while aging staging.
 * Value: Four records.
 */
const BROWSER_UPLOAD_LARGE_CLEANUP_BATCH = 4;

/**
 * Limit uploaded basename metadata without restricting ordinary Unicode names.
 * Type: int. Units: UTF-8 bytes. Scope: one submitted file basename.
 * Consumers: browser_upload_large_file_metadata.
 * Rationale: Bound persisted metadata while admitting ordinary browser filenames.
 * Value: 255 bytes.
 */
const BROWSER_UPLOAD_LARGE_NAME_MAX_BYTES = 255;

/**
 * Bound the gallery path recorded with a transfer.
 * Type: int. Units: bytes. Scope: one gallery-relative destination path.
 * Consumers: browser_upload_large_file_metadata.
 * Rationale: Bound the server-supplied destination binding in staged metadata.
 * Value: 1024 bytes.
 */
const BROWSER_UPLOAD_LARGE_FOLDER_MAX_BYTES = 1024;

/**
 * Use a fixed set of reusable transfer lock files.
 * Type: int. Units: hexadecimal digest digits. Scope: private lock filenames.
 * Consumers: browser_upload_large_file_with_lock.
 * Rationale: One digest digit gives sixteen stable lock slots without orphan locks.
 * Value: One digit.
 */
const BROWSER_UPLOAD_LARGE_LOCK_DIGITS = 1;

/** Boundary-safe transfer refusal with a machine-readable reason. */
final class BrowserUploadLargeFileException extends RuntimeException
{
    /**
     * Construct a transfer refusal without including private storage identities.
     * @param string $reason Stable upload refusal code.
     * @param string $message Short safe fallback, defaulting to a general upload failure.
     * @return void Initializes the refusal.
     */
    public function __construct(
        public readonly string $reason,
        string $message = 'The upload could not be completed.',
    ) {
        parent::__construct($message);
    }
}

/**
 * Create or resume an exact private transfer under serialized capacity admission.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $id 64 lowercase hexadecimal digits with a leading Unix epoch for new admissions.
 * @param array{kind:string,name:string,size:int,sha256:string,source_index?:int,upload_session_id?:string,create_thumbnails?:bool,convert_pages?:bool,music_revision?:string,folder_path?:string} $metadata Original identity and trusted media preparation options.
 * @param int $maxBytes Effective logical media limit from the upload policy owner.
 * @return array{state:'receiving'|'finalizing'|'completed'|'cancelled',next_offset:int,result:array<string,mixed>|null} Public transfer status or completion receipt.
 */
function browser_upload_large_file_begin(
    int $actor,
    int $gallery,
    string $id,
    array $metadata,
    int $maxBytes,
): array {
    $metadata = browser_upload_large_file_metadata($metadata, $maxBytes);
    $identity = browser_upload_large_file_identity($actor, $gallery, $id);
    $root = browser_upload_large_file_root();
    return browser_upload_large_file_with_lock(
        $root,
        null,
        static function () use ($root, $identity, $actor, $gallery, $id, $metadata): array {
            return browser_upload_large_file_with_lock(
                $root,
                $identity,
                static function () use ($root, $identity, $actor, $gallery, $id, $metadata): array {
                    $directory = $root . '/transfer-' . $identity;
                    $state = browser_upload_large_file_read_state($directory);
                    if ($state !== null) {
                        browser_upload_large_file_assert_binding($state, $actor, $gallery, $identity);
                        if ($state['metadata'] !== $metadata) {
                            throw new BrowserUploadLargeFileException(
                                'upload_conflict',
                                'The transfer belongs to a different original.',
                            );
                        }
                        browser_upload_large_file_expire($directory, $state, false);
                        if ($state['state'] !== 'expired') {
                            return browser_upload_large_file_public_state($state);
                        }
                    } else {
                        browser_upload_large_file_assert_new_identity($id);
                    }
                    $inventory = browser_upload_large_file_inventory($root, $identity);
                    $reservation = browser_upload_large_file_reservation($directory);
                    $size = $metadata['size'];
                    if ($reservation !== 0 && $reservation !== $size) {
                        throw new BrowserUploadLargeFileException(
                            'upload_conflict',
                            'The reserved transfer has a different original size.',
                        );
                    }
                    $free = function_exists('disk_free_space')
                        ? @disk_free_space($root)
                        : false;
                    if (
                        ($state === null && !is_dir($directory)
                            && $inventory['records'] >= BROWSER_UPLOAD_LARGE_MAX_RECORDS)
                        || $inventory['active'] >= BROWSER_UPLOAD_LARGE_MAX_ACTIVE
                        || $inventory['bytes'] + $size > BROWSER_UPLOAD_LARGE_MAX_STAGED_BYTES
                        || ($free !== false && $free < $inventory['remaining'] + $size)
                    ) {
                        throw new BrowserUploadLargeFileException(
                            'upload_capacity',
                            'There is insufficient temporary space for this upload.',
                        );
                    }
                    browser_upload_large_file_private_directory($directory);
                    if ($reservation === 0) {
                        browser_upload_large_file_publish(
                            $directory,
                            'reservation',
                            (string) $size,
                        );
                    }
                    if (file_exists($directory . '/source.bin') || is_link($directory . '/source.bin')) {
                        throw browser_upload_large_file_storage_error();
                    }
                    $state = [
                        'actor' => $actor,
                        'gallery' => $gallery,
                        'identity' => $identity,
                        'metadata' => $metadata,
                        'state' => 'receiving',
                        'next_offset' => 0,
                        'chunks' => [],
                        'checkpoints' => $state['checkpoints'] ?? [],
                        'attempted_finalization' => $state['attempted_finalization'] ?? false,
                        'verified_source' => null,
                        'result' => null,
                    ];
                    browser_upload_large_file_save_state($directory, $state);
                    return browser_upload_large_file_public_state($state);
                },
            );
        },
    );
}

/**
 * Report the authoritative acknowledged prefix or final result.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $id Lowercase hexadecimal browser operation identity.
 * @param string|null $kind Currently authorized media kind, or null for a trusted caller.
 * @param string|null $folderPath Current destination folder, or null for a trusted caller.
 * @return array{state:'receiving'|'finalizing'|'completed'|'cancelled',next_offset:int,result:array<string,mixed>|null} Transfer status or saved completion.
 */
function browser_upload_large_file_status(
    int $actor,
    int $gallery,
    string $id,
    ?string $kind = null,
    ?string $folderPath = null,
): array {
    return browser_upload_large_file_access(
        $actor,
        $gallery,
        $id,
        static fn(string $directory, array $state): array =>
            browser_upload_large_file_public_state($state),
        $kind,
        $folderPath,
    );
}

/**
 * Acknowledge one exact fragment after streaming and publishing its prefix length.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $id Lowercase hexadecimal browser operation identity.
 * @param int $offset Expected starting byte in the original.
 * @param string $chunkSha256 Expected lowercase SHA-256 of this fragment.
 * @param string $uploadedTempPath PHP-validated HTTP temporary file path.
 * @param int $maxBytes Effective per-fragment payload budget from the upload policy owner.
 * @param string|null $kind Currently authorized media kind, or null for a trusted caller.
 * @param string|null $folderPath Current destination folder, or null for a trusted caller.
 * @return array{state:'receiving'|'finalizing'|'completed'|'cancelled',next_offset:int,result:array<string,mixed>|null} Latest authoritative transfer status.
 */
function browser_upload_large_file_admit(
    int $actor,
    int $gallery,
    string $id,
    int $offset,
    string $chunkSha256,
    string $uploadedTempPath,
    int $maxBytes,
    ?string $kind = null,
    ?string $folderPath = null,
): array {
    if ($offset < 0 || !browser_upload_large_file_valid_sha256($chunkSha256)) {
        throw new BrowserUploadLargeFileException('upload_chunk_invalid', 'The upload fragment identity is invalid.');
    }
    return browser_upload_large_file_access(
        $actor,
        $gallery,
        $id,
        static function (string $directory, array $state) use ($offset, $chunkSha256, $uploadedTempPath, $maxBytes): array {
            $input = browser_upload_large_file_open($uploadedTempPath, 'rb');
            try {
                $size = (int) (fstat($input)['size'] ?? 0);
                if ($size > $maxBytes) {
                    throw new BrowserUploadLargeFileException('upload_chunk_too_large', 'This upload fragment exceeds the request budget.');
                }
                if ($size < 1 || $offset > $state['metadata']['size'] - $size) {
                    throw new BrowserUploadLargeFileException('upload_chunk_invalid', 'The upload fragment range is invalid.');
                }
                $hash = hash_init('sha256');
                if (
                    hash_update_stream($hash, $input, $size + 1) !== $size
                    || !hash_equals($chunkSha256, hash_final($hash))
                    || !rewind($input)
                ) {
                    throw new BrowserUploadLargeFileException('upload_integrity', 'The fragment does not match its checksum.');
                }
                $confirmed = $state['chunks'][$offset] ?? null;
                if ($confirmed !== null) {
                    if ($confirmed['size'] !== $size || !hash_equals($confirmed['sha256'], $chunkSha256)) {
                        throw new BrowserUploadLargeFileException('upload_chunk_conflict', 'Different bytes already occupy this part of the original.');
                    }
                    return browser_upload_large_file_public_state($state);
                }
                if ($state['state'] !== 'receiving'
                    || $offset !== $state['next_offset']
                    || count($state['chunks']) >= BROWSER_UPLOAD_LARGE_MAX_CHUNKS
                ) {
                    throw new BrowserUploadLargeFileException('upload_chunk_conflict', 'This upload fragment does not continue the confirmed original.');
                }
                browser_upload_large_file_append($directory, $input, $offset, $size);
                $state['chunks'][$offset] = ['size' => $size, 'sha256' => $chunkSha256];
                $state['next_offset'] += $size;
                browser_upload_large_file_save_state($directory, $state);
                return browser_upload_large_file_public_state($state);
            } finally {
                fclose($input);
            }
        },
        $kind,
        $folderPath,
    );
}

/**
 * Complete a verified original exactly once using the caller's canonical media owner.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $id Lowercase hexadecimal browser operation identity.
 * @param callable(string,array{kind:string,name:string,size:int,sha256:string,source_index:int,upload_session_id:string,create_thumbnails:bool,convert_pages:bool,music_revision:string,folder_path:string},callable(string,array<string,mixed>):void,array<string,array<string,mixed>>):array<string,mixed> $finalizer Canonical persistence callback with a verified source and stable private checkpoint writer and readback.
 * @param string|null $kind Currently authorized media kind, or null for a trusted caller.
 * @param string|null $folderPath Current destination folder, or null for a trusted caller.
 * @return array{state:'receiving'|'finalizing'|'completed'|'cancelled',next_offset:int,result:array<string,mixed>|null} Original completion receipt on success.
 */
function browser_upload_large_file_finalize(
    int $actor,
    int $gallery,
    string $id,
    callable $finalizer,
    ?string $kind = null,
    ?string $folderPath = null,
): array {
    return browser_upload_large_file_access(
        $actor,
        $gallery,
        $id,
        static function (string $directory, array $state) use ($finalizer): array {
            if ($state['state'] === 'completed') {
                browser_upload_large_file_release_source($directory, $state['metadata']['size']);
                return browser_upload_large_file_public_state($state);
            }
            if (!in_array($state['state'], ['receiving', 'finalizing'], true)
                || $state['next_offset'] !== $state['metadata']['size']
            ) {
                throw new BrowserUploadLargeFileException('upload_incomplete', 'The upload is missing part of the original.');
            }
            $source = $directory . '/source.bin';
            $size = $state['metadata']['size'];
            $identity = browser_upload_large_file_verify_source($source, $state);
            if ($identity === null) {
                if ($state['attempted_finalization']) {
                    throw browser_upload_large_file_storage_error();
                }
                browser_upload_large_file_cancel_state($directory, $state);
                throw new BrowserUploadLargeFileException('upload_integrity', 'The complete original does not match its checksum.');
            }
            $previousFinalization = $state['attempted_finalization'];
            $state['state'] = 'finalizing';
            $state['attempted_finalization'] = true;
            $state['verified_source'] = $identity;
            browser_upload_large_file_save_state($directory, $state);
            /**
             * Persist verified media-side commit evidence before the next write.
             * @param string $name Internal checkpoint name defined by the canonical media owner.
             * @param array<string,mixed> $value Bounded evidence for exact recovery.
             * @return void Saves the checkpoint or throws without acknowledging it.
             */
            $checkpoint = static function (string $name, array $value) use ($directory, &$state): void {
                $state['checkpoints'][$name] = $value;
                browser_upload_large_file_save_state($directory, $state);
            };
            try {
                $result = $finalizer($source, $state['metadata'], $checkpoint, $state['checkpoints']);
            } catch (BrowserUploadLargeFileException $error) {
                if ($error->reason === 'upload_invalid_media') {
                    // This attempt's validation cannot rule out a prior worker's
                    // publication, even when that owner has no staged checkpoint.
                    if ($previousFinalization || $state['checkpoints'] !== []) {
                        throw browser_upload_large_file_storage_error();
                    }
                    browser_upload_large_file_cancel_state($directory, $state);
                }
                throw $error;
            }
            if (($result['ok'] ?? null) !== true) {
                throw browser_upload_large_file_storage_error();
            }
            $state['result'] = $result;
            $state['state'] = 'completed';
            browser_upload_large_file_save_state($directory, $state);
            browser_upload_large_file_release_source($directory, $size);
            return browser_upload_large_file_public_state($state);
        },
        $kind,
        $folderPath,
    );
}

/**
 * Verify a complete original or reuse its sealed, unchanged private file identity.
 * @param string $path Staged original held under the exact transfer lock.
 * @param array<string,mixed> $state Manifest with the original size, hash and optional prior verification.
 * @return array{size:int,dev:int,ino:int,mtime:int,ctime:int}|null Sealed file identity, or null on wrong bytes.
 */
function browser_upload_large_file_verify_source(string $path, array $state): ?array
{
    $input = browser_upload_large_file_open($path, 'rb');
    try {
        $stat = fstat($input);
        $size = $state['metadata']['size'];
        if ($stat === false || $stat['size'] !== $size) {
            return null;
        }
        $identity = [
            'size' => $size,
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
        ];
        // A finalizing transfer never admits writes to this private file. The
        // persisted stat witness prevents hashing it again after process loss.
        if (($state['verified_source'] ?? null) === $identity) {
            return $identity;
        }
        $hash = hash_init('sha256');
        return hash_update_stream($hash, $input, $size + 1) === $size
            && hash_equals($state['metadata']['sha256'], hash_final($hash))
            ? $identity
            : null;
    } finally {
        fclose($input);
    }
}

/**
 * Cancel an unstored original while preserving already committed and ambiguous work.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $id Lowercase hexadecimal browser operation identity.
 * @param string|null $kind Currently authorized media kind, or null for a trusted caller.
 * @param string|null $folderPath Current destination folder, or null for a trusted caller.
 * @return array{state:'receiving'|'finalizing'|'completed'|'cancelled',next_offset:int,result:array<string,mixed>|null} Terminal cancellation or completed result.
 */
function browser_upload_large_file_cancel(
    int $actor,
    int $gallery,
    string $id,
    ?string $kind = null,
    ?string $folderPath = null,
): array {
    return browser_upload_large_file_access(
        $actor,
        $gallery,
        $id,
        static function (string $directory, array $state): array {
            if (!in_array($state['state'], ['completed', 'cancelled'], true)) {
                if ($state['attempted_finalization']) {
                    throw new BrowserUploadLargeFileException(
                        'upload_busy',
                        'Confirm the result of the upload before cancelling it.',
                    );
                }
                browser_upload_large_file_cancel_state($directory, $state);
            }
            browser_upload_large_file_release_source($directory, $state['metadata']['size']);
            return browser_upload_large_file_public_state($state);
        },
        $kind,
        $folderPath,
    );
}

/**
 * Persist a conclusive cancellation before abandoning its uncommitted source.
 * @param string $directory Verified private transfer directory.
 * @param array<string,mixed> $state Owned transfer proven safe to cancel.
 * @return void Records cancellation and attempts to reclaim its reserved bytes.
 */
function browser_upload_large_file_cancel_state(string $directory, array &$state): void
{
    $state['state'] = 'cancelled';
    $state['chunks'] = [];
    $state['next_offset'] = 0;
    browser_upload_large_file_save_state($directory, $state);
    browser_upload_large_file_release_source($directory, $state['metadata']['size']);
}

/**
 * Reclaim a bounded number of expired records during maintenance or idle staging.
 * @return array{records:int,active:int,bytes:int,remaining:int,reclaimed:int} Bounded post-pass inventory and expired record count.
 */
function browser_upload_large_file_cleanup(): array
{
    $root = browser_upload_large_file_root(false);
    if ($root === null) {
        return ['records' => 0, 'active' => 0, 'bytes' => 0, 'remaining' => 0, 'reclaimed' => 0];
    }
    return browser_upload_large_file_with_lock(
        $root,
        null,
        static fn(): array => browser_upload_large_file_inventory($root),
    );
}

/**
 * Normalize and bind the complete source identity and existing media options.
 * @param array{kind:string,name:string,size:int,sha256:string,source_index?:int,upload_session_id?:string,create_thumbnails?:bool,convert_pages?:bool,music_revision?:string,folder_path?:string} $input Trusted controller input.
 * @param int $maxBytes Maximum logical original size, in bytes.
 * @return array{kind:string,name:string,size:int,sha256:string,source_index:int,upload_session_id:string,create_thumbnails:bool,convert_pages:bool,music_revision:string,folder_path:string} Canonical immutable transfer metadata.
 */
function browser_upload_large_file_metadata(array $input, int $maxBytes): array
{
    $kind = $input['kind'] ?? '';
    $name = $input['name'] ?? '';
    $size = $input['size'] ?? 0;
    $sha256 = $input['sha256'] ?? '';
    $sourceIndex = $input['source_index'] ?? 0;
    $session = $input['upload_session_id'] ?? '';
    $revision = $input['music_revision'] ?? '';
    $folder = $input['folder_path'] ?? '';
    if (!is_string($name) || !is_string($sha256) || !is_int($size) || $size < 1
        || !in_array($kind, ['pdf', 'image', 'music'], true)
        || $name === '' || $name === '.' || $name === '..'
        || strlen($name) > BROWSER_UPLOAD_LARGE_NAME_MAX_BYTES
        || preg_match('~[\x00-\x1F\x7F/\\\\]~u', $name) !== 0
        || !browser_upload_large_file_valid_sha256($sha256)
        || !is_int($sourceIndex) || $sourceIndex < 0 || $sourceIndex > BROWSER_UPLOAD_LARGE_MAX_CHUNKS
        || !is_string($session) || preg_match('/^[a-zA-Z0-9._-]{0,120}$/D', $session) !== 1
        || !is_string($revision) || ($revision !== '' && preg_match('/^[a-f0-9]{32}$/D', $revision) !== 1)
        || !is_string($folder) || strlen($folder) > BROWSER_UPLOAD_LARGE_FOLDER_MAX_BYTES
        || preg_match('//u', $folder) !== 1
    ) {
        throw new BrowserUploadLargeFileException('upload_invalid', 'The upload does not identify a supported original.');
    }
    if ($size > $maxBytes) {
        throw new BrowserUploadLargeFileException('upload_too_large', 'The original exceeds the allowed file size.');
    }
    return [
        'kind' => $kind,
        'name' => $name,
        'size' => $size,
        'sha256' => $sha256,
        'source_index' => $sourceIndex,
        'upload_session_id' => $session,
        'create_thumbnails' => ($input['create_thumbnails'] ?? false) === true,
        'convert_pages' => ($input['convert_pages'] ?? false) === true,
        'music_revision' => $revision,
        'folder_path' => $folder,
    ];
}

/**
 * Recognize an exact lower-case hexadecimal SHA-256 digest.
 * @param string $digest Digest or browser-generated identity supplied to the service.
 * @return bool Whether the value is precisely one SHA-256-sized identity.
 */
function browser_upload_large_file_valid_sha256(string $digest): bool
{
    return preg_match('/^[a-f0-9]{64}$/D', $digest) === 1;
}

/**
 * Derive a filesystem-safe session identity scoped to the current actor and gallery.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $id Lowercase hexadecimal browser operation identity.
 * @return string Hexadecimal workspace identity, never sent to the browser.
 */
function browser_upload_large_file_identity(int $actor, int $gallery, string $id): string
{
    if ($actor < 1 || $gallery < 1 || !browser_upload_large_file_valid_sha256($id)) {
        throw new BrowserUploadLargeFileException('upload_invalid', 'The upload transfer identity is invalid.');
    }
    return hash('sha256', $actor . ':' . $gallery . ':' . $id);
}

/**
 * Prevent old identifiers from beginning new work after their receipts can expire.
 * @param string $id Already parsed lowercase hexadecimal browser operation key.
 * @return void Permits a newly allocated transfer only within the encoded admission window.
 */
function browser_upload_large_file_assert_new_identity(string $id): void
{
    // The first eight hex digits encode Unix seconds. The remaining bytes
    // provide independent identity entropy for each selected occurrence.
    $issued = hexdec(substr($id, 0, 8));
    $now = time();
    if ($issued < $now - BROWSER_UPLOAD_LARGE_RECEIVING_TTL
        || $issued > $now + BROWSER_UPLOAD_LARGE_ID_FUTURE_GRACE
    ) {
        // This window is shorter than receipt retention, even with clock grace.
        // A purged receipt therefore cannot be mistaken for an unused key.
        throw new BrowserUploadLargeFileException('upload_expired', 'Refresh the upload form before starting this original.');
    }
}

/**
 * Resolve a private process-owned subdirectory of the browser batch cache.
 * @param bool $create Whether transfer admission may create the directory; cleanup passes false.
 * @return string|null Canonical staging root, or null when optional storage is absent.
 */
function browser_upload_large_file_root(bool $create = true): ?string
{
    $base = browser_upload_batch_cache_dir($create);
    $root = $base . '/.large-files';
    if (!$create && !file_exists($root) && !is_link($root)) {
        return null;
    }
    if (realpath($base) !== $base) {
        throw browser_upload_large_file_storage_error();
    }
    browser_upload_large_file_private_directory($root);
    browser_upload_large_file_protect_root($root, $create);
    return $root;
}

/**
 * Deny direct Apache access when the installation configures a different cache parent.
 * @param string $root Verified private staging root.
 * @param bool $create Whether admission can install a missing access guard.
 * @return void Confirms that the exact private directory access guard is present.
 */
function browser_upload_large_file_protect_root(string $root, bool $create): void
{
    $policy = <<<'APACHE'
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
APACHE;
    $path = $root . '/.htaccess';
    if ($create && !file_exists($path)) {
        browser_upload_large_file_with_lock(
            $root,
            null,
            static function () use ($root, $path, $policy): array {
                if (!file_exists($path)) {
                    browser_upload_large_file_publish($root, '.htaccess', $policy . "\n");
                }
                return [];
            },
        );
    }
    $input = browser_upload_large_file_open($path, 'rb');
    try {
        if (stream_get_contents($input, strlen($policy) + 2) !== $policy . "\n") {
            throw browser_upload_large_file_storage_error();
        }
    } finally {
        fclose($input);
    }
}

/**
 * Ensure an expected private directory exists with no symlink or redirected ancestor.
 * @param string $path Absolute caller-owned cache path.
 * @return void Creates or confirms the directory.
 */
function browser_upload_large_file_private_directory(string $path): void
{
    if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
        throw browser_upload_large_file_storage_error();
    }
    clearstatcache(true, $path);
    $permissions = @fileperms($path);
    // Managed workspaces are reserved for the PHP account on shared hosting.
    if (is_link($path) || realpath($path) !== $path
        || (DIRECTORY_SEPARATOR === '/' && ($permissions === false || ($permissions & 0077) !== 0))
    ) {
        throw browser_upload_large_file_storage_error();
    }
}

/**
 * Open a regular private file and verify the opened inode matches its path.
 * @param string $path Trusted workspace path or authenticated PHP temporary file path.
 * @param string $mode Expected binary file mode, optionally creating a private file.
 * @return resource Open regular-file handle owned by the caller.
 */
function browser_upload_large_file_open(string $path, string $mode): mixed
{
    clearstatcache(true, $path);
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw browser_upload_large_file_storage_error();
    }
    $handle = @fopen($path, $mode);
    if ($handle === false) {
        throw browser_upload_large_file_storage_error();
    }
    clearstatcache(true, $path);
    $opened = fstat($handle);
    $current = @lstat($path);
    if ($opened === false || $current === false || !is_file($path)
        || is_link($path) || $opened['ino'] !== $current['ino']
        || $opened['dev'] !== $current['dev']
    ) {
        fclose($handle);
        throw browser_upload_large_file_storage_error();
    }
    if ($mode !== 'rb') {
        @chmod($path, 0600);
    }
    return $handle;
}

/**
 * Run work under an installation admission lock or one stable transfer lock slot.
 * @param string $root Verified private staging root.
 * @param string|null $identity Hex transfer digest, or null for capacity admission.
 * @param callable():array<string,mixed> $operation Synchronous work with exclusive ownership.
 * @return array<string,mixed> Result of the protected work.
 */
function browser_upload_large_file_with_lock(
    string $root,
    ?string $identity,
    callable $operation,
): array {
    $name = $identity === null ? '.admission.lock' : '.transfer-'
        . substr($identity, 0, BROWSER_UPLOAD_LARGE_LOCK_DIGITS) . '.lock';
    $lock = browser_upload_large_file_open($root . '/' . $name, 'c+b');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new BrowserUploadLargeFileException('upload_busy', 'This upload is being processed. Try again shortly.');
        }
        return $operation();
    } finally {
        fclose($lock);
    }
}

/**
 * Run one admitted transfer command under exclusive ownership of its state.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $id Lowercase hexadecimal browser operation identity.
 * @param callable(string,array<string,mixed>):array<string,mixed> $operation Command consuming the exact workspace and manifest.
 * @param string|null $kind Currently authorized media kind, or null for a trusted caller.
 * @param string|null $folderPath Current destination folder, or null for a trusted caller.
 * @return array<string,mixed> Result of the protected transfer command.
 */
function browser_upload_large_file_access(
    int $actor,
    int $gallery,
    string $id,
    callable $operation,
    ?string $kind,
    ?string $folderPath,
): array {
    $identity = browser_upload_large_file_identity($actor, $gallery, $id);
    $root = browser_upload_large_file_root();
    return browser_upload_large_file_with_lock(
        $root,
        $identity,
        static function () use ($root, $identity, $actor, $gallery, $operation, $kind, $folderPath): array {
            $directory = $root . '/transfer-' . $identity;
            $state = browser_upload_large_file_read_state($directory);
            if ($state === null) {
                throw new BrowserUploadLargeFileException('upload_missing', 'The upload transfer is unavailable.');
            }
            browser_upload_large_file_assert_binding($state, $actor, $gallery, $identity);
            if ($kind !== null && $state['metadata']['kind'] !== $kind) {
                throw new BrowserUploadLargeFileException('upload_missing', 'The upload transfer is unavailable.');
            }
            if ($folderPath !== null && $state['metadata']['folder_path'] !== $folderPath) {
                throw new BrowserUploadLargeFileException('upload_destination_unavailable', 'The upload destination changed.');
            }
            browser_upload_large_file_expire($directory, $state, false);
            if ($state['state'] === 'expired') {
                throw new BrowserUploadLargeFileException('upload_expired', 'The upload transfer expired. Select its original again to resume.');
            }
            return $operation($directory, $state);
        },
    );
}

/**
 * Reject a state that does not retain its exact authenticated binding.
 * @param array<string,mixed> $state Stored transfer manifest.
 * @param int $actor Authenticated administrator identifier.
 * @param int $gallery Freshly authorized destination gallery identifier.
 * @param string $identity Current derived transfer identity.
 * @return void Throws on a different binding.
 */
function browser_upload_large_file_assert_binding(
    array $state,
    int $actor,
    int $gallery,
    string $identity,
): void {
    if ($state['actor'] !== $actor || $state['gallery'] !== $gallery
        || !hash_equals($state['identity'], $identity)
    ) {
        throw new BrowserUploadLargeFileException('upload_missing', 'The upload transfer is unavailable.');
    }
}

/**
 * Project only the statuses, offsets and canonical result needed by the browser.
 * @param array<string,mixed> $state Stored manifest already checked for expiry.
 * @return array{state:'receiving'|'finalizing'|'completed'|'cancelled',next_offset:int,result:array<string,mixed>|null} Public status with no private paths or evidence.
 */
function browser_upload_large_file_public_state(array $state): array
{
    return [
        'state' => $state['state'],
        'next_offset' => $state['next_offset'],
        'result' => $state['result'],
    ];
}

/**
 * Load one valid bounded state document from its confined workspace.
 * @param string $directory Expected private transfer directory.
 * @return array<string,mixed>|null Transfer manifest, or null before first admission.
 */
function browser_upload_large_file_read_state(string $directory): ?array
{
    clearstatcache(true, $directory);
    if (is_link($directory) || (file_exists($directory) && realpath($directory) !== $directory)) {
        throw browser_upload_large_file_storage_error();
    }
    $path = $directory . '/state.json';
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path)) {
        return null;
    }
    $input = browser_upload_large_file_open($path, 'rb');
    try {
        $bytes = stream_get_contents($input, BROWSER_UPLOAD_LARGE_MAX_STATE_BYTES + 1);
    } finally {
        fclose($input);
    }
    $state = is_string($bytes) && strlen($bytes) <= BROWSER_UPLOAD_LARGE_MAX_STATE_BYTES
        ? json_decode($bytes, true)
        : null;
    if (!is_array($state)
        || !is_int($state['actor'] ?? null)
        || !is_int($state['gallery'] ?? null)
        || !is_string($state['identity'] ?? null)
        || !is_array($state['metadata'] ?? null)
        || !is_int($state['metadata']['size'] ?? null)
        || !is_string($state['metadata']['sha256'] ?? null)
        || !in_array($state['state'] ?? null, ['receiving', 'finalizing', 'completed', 'cancelled', 'expired'], true)
        || !is_int($state['next_offset'] ?? null)
        || $state['next_offset'] < 0
        || $state['next_offset'] > $state['metadata']['size']
        || !is_array($state['chunks'] ?? null)
        || !is_array($state['checkpoints'] ?? null)
        || !is_bool($state['attempted_finalization'] ?? null)
        || !is_int($state['updated_at'] ?? null)
        || !array_key_exists('result', $state)
        || ($state['state'] === 'completed' && !is_array($state['result']))
        || ($state['state'] !== 'completed' && $state['result'] !== null)
    ) {
        throw browser_upload_large_file_storage_error();
    }
    return $state;
}

/**
 * Publish a bounded transfer manifest after settling any source bytes it acknowledges.
 * @param string $directory Verified target workspace.
 * @param array<string,mixed> $state Complete manifest owned under the transfer lock.
 * @return void Writes a new atomic manifest or throws.
 */
function browser_upload_large_file_save_state(string $directory, array &$state): void
{
    $state['updated_at'] = time();
    $bytes = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($bytes) || strlen($bytes) > BROWSER_UPLOAD_LARGE_MAX_STATE_BYTES) {
        throw browser_upload_large_file_storage_error();
    }
    browser_upload_large_file_publish($directory, 'state.json', $bytes);
}

/**
 * Atomically publish one small private state file in a verified directory.
 * @param string $directory Verified target workspace.
 * @param string $filename Internal fixed sidecar basename.
 * @param string $bytes Complete sidecar contents.
 * @return void Publishes completed bytes or preserves the previous file.
 */
function browser_upload_large_file_publish(string $directory, string $filename, string $bytes): void
{
    $path = $directory . '/' . $filename;
    $stage = $path . '.tmp';
    if (is_link($path) || !browser_upload_large_file_unlink($stage)) {
        throw browser_upload_large_file_storage_error();
    }
    $output = browser_upload_large_file_open($stage, 'xb');
    try {
        if (@fwrite($output, $bytes) !== strlen($bytes) || !browser_upload_large_file_sync($output)) {
            throw browser_upload_large_file_storage_error();
        }
    } finally {
        fclose($output);
    }
    if (!@rename($stage, $path)) {
        throw browser_upload_large_file_storage_error();
    }
}

/**
 * Flush and settle a regular file before its receipt is published.
 * @param resource $handle Open file with checked private ownership.
 * @return bool Whether the stream's bytes were settled successfully.
 */
function browser_upload_large_file_sync(mixed $handle): bool
{
    return @fflush($handle) && (!function_exists('fsync') || @fsync($handle));
}

/**
 * Stream a verified fragment at the confirmed offset, dropping any unacknowledged tail.
 * @param string $directory Verified private transfer directory.
 * @param resource $input Rewound PHP temporary upload previously hashed and checked.
 * @param int $offset Last acknowledged byte of the original.
 * @param int $size Exact fragment byte count.
 * @return void Writes and settles the fragment or preserves the last receipt for retry.
 */
function browser_upload_large_file_append(string $directory, mixed $input, int $offset, int $size): void
{
    $path = $directory . '/source.bin';
    $output = browser_upload_large_file_open($path, $offset === 0 ? 'c+b' : 'r+b');
    try {
        $storedSize = (int) (fstat($output)['size'] ?? -1);
        if ($storedSize < $offset
            || ($storedSize > $offset && !@ftruncate($output, $offset))
            || @fseek($output, $offset) !== 0
            || @stream_copy_to_stream($input, $output, $size) !== $size
            || !browser_upload_large_file_sync($output)
        ) {
            throw browser_upload_large_file_storage_error();
        }
    } finally {
        fclose($output);
    }
}

/**
 * Read the bounded size reservation for a managed workspace.
 * @param string $directory Expected private transfer directory.
 * @return int Reserved original byte count, or zero when no reservation exists.
 */
function browser_upload_large_file_reservation(string $directory): int
{
    $path = $directory . '/reservation';
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path)) {
        return 0;
    }
    $input = browser_upload_large_file_open($path, 'rb');
    try {
        // The largest positive platform integer fits in this many decimal digits.
        $bytes = stream_get_contents($input, strlen((string) PHP_INT_MAX) + 1);
    } finally {
        fclose($input);
    }
    if (!is_string($bytes) || (string) (int) $bytes !== $bytes
        || (int) $bytes < 1 || (int) $bytes > BROWSER_UPLOAD_LARGE_MAX_STAGED_BYTES
    ) {
        throw browser_upload_large_file_storage_error();
    }
    return (int) $bytes;
}

/**
 * Observe bounded reservation metadata and expire a limited number of old records.
 * @param string $root Verified staging root held under the admission lock.
 * @param string|null $excluded Transfer already held by the requesting admission.
 * @return array{records:int,active:int,bytes:int,remaining:int,reclaimed:int} Bounded intake and cleanup counts.
 */
function browser_upload_large_file_inventory(string $root, ?string $excluded = null): array
{
    $inventory = ['records' => 0, 'active' => 0, 'bytes' => 0, 'remaining' => 0, 'reclaimed' => 0];
    $visited = 0;
    $cleanupAttempts = 0;
    // Include the fixed lock slots, admission file and access guard.
    $scanLimit = BROWSER_UPLOAD_LARGE_MAX_RECORDS + (16 ** BROWSER_UPLOAD_LARGE_LOCK_DIGITS) + 2;
    foreach (new FilesystemIterator($root) as $entry) {
        if (++$visited > $scanLimit) {
            throw browser_upload_large_file_storage_error();
        }
        if (preg_match('/^transfer-([a-f0-9]{64})$/D', $entry->getFilename(), $match) !== 1) {
            continue;
        }
        $identity = $match[1];
        if ($entry->isLink() || !$entry->isDir()) {
            throw browser_upload_large_file_storage_error();
        }
        $directory = $entry->getPathname();
        $hasPayload = file_exists($directory . '/reservation');
        $hasState = file_exists($directory . '/state.json');
        $ttl = $hasPayload || !$hasState
            ? BROWSER_UPLOAD_LARGE_RECEIVING_TTL
            : BROWSER_UPLOAD_LARGE_RECEIPT_TTL;
        if ($identity !== $excluded
            && $cleanupAttempts < BROWSER_UPLOAD_LARGE_CLEANUP_BATCH
            && $entry->getMTime() <= time() - $ttl
        ) {
            $cleanupAttempts++;
            try {
                $cleanup = browser_upload_large_file_with_lock(
                    $root,
                    $identity,
                    static function () use ($directory): array {
                        $state = browser_upload_large_file_read_state($directory);
                        return [
                            'changed' => browser_upload_large_file_expire($directory, $state, true),
                        ];
                    },
                );
                $inventory['reclaimed'] += (int) $cleanup['changed'];
            } catch (BrowserUploadLargeFileException $error) {
                if ($error->reason !== 'upload_busy') {
                    throw $error;
                }
            }
        }
        clearstatcache(true, $directory);
        if (!is_dir($directory)) {
            continue;
        }
        $inventory['records']++;
        if ($identity === $excluded) {
            continue;
        }
        try {
            $reservation = browser_upload_large_file_reservation($directory);
        } catch (BrowserUploadLargeFileException $error) {
            // Finalization can release a reservation concurrently. Admission is
            // serialized, so an absent reservation cannot be replaced here.
            clearstatcache(true, $directory . '/reservation');
            if (file_exists($directory . '/reservation') || is_link($directory . '/reservation')) {
                throw $error;
            }
            continue;
        }
        if ($reservation > 0) {
            $inventory['active']++;
            $inventory['bytes'] += $reservation;
            $source = $directory . '/source.bin';
            $physical = is_link($source) ? false : @filesize($source);
            $inventory['remaining'] += max(0, $reservation - (int) $physical);
        }
    }
    return $inventory;
}

/**
 * Transition an idle transfer to a reloadable checkpoint or remove an old receipt.
 * @param string $directory Verified private transfer directory.
 * @param array<string,mixed>|null $state Latest owned manifest, or null for interrupted admission.
 * @param bool $removeRecord Whether the caller owns the installation admission lock as well as the transfer lock.
 * @return bool Whether this pass expired or removed staging.
 */
function browser_upload_large_file_expire(string $directory, ?array &$state, bool $removeRecord): bool
{
    $now = time();
    if ($state === null) {
        return $removeRecord && browser_upload_large_file_remove($directory);
    }
    $age = max(0, $now - $state['updated_at']);
    if (in_array($state['state'], ['receiving', 'finalizing'], true)
        && $age >= BROWSER_UPLOAD_LARGE_RECEIVING_TTL
    ) {
        $state['state'] = 'expired';
        $state['chunks'] = [];
        $state['next_offset'] = 0;
        $state['verified_source'] = null;
        browser_upload_large_file_save_state($directory, $state);
        browser_upload_large_file_release_source($directory, $state['metadata']['size']);
        return true;
    }
    if (in_array($state['state'], ['expired', 'completed', 'cancelled'], true)) {
        if ($removeRecord && $age >= BROWSER_UPLOAD_LARGE_RECEIPT_TTL) {
            return browser_upload_large_file_remove($directory);
        }
        browser_upload_large_file_release_source($directory, $state['metadata']['size']);
    }
    return false;
}

/**
 * Release staging bytes before freeing their capacity reservation.
 * @param string $directory Verified private transfer directory.
 * @param int $size Known logical original size, also used to verify any retained reservation.
 * @return void Attempts bounded cleanup and retains the reservation if cleanup is incomplete.
 */
function browser_upload_large_file_release_source(string $directory, int $size): void
{
    try {
        $reserved = browser_upload_large_file_reservation($directory);
        if (($reserved === 0 || $reserved === $size)
            && browser_upload_large_file_unlink($directory . '/source.bin')
        ) {
            browser_upload_large_file_unlink($directory . '/reservation');
        }
    } catch (Throwable) {
        // The committed result stays usable; a later bounded pass can retry cleanup.
    }
}

/**
 * Remove only known files in a verified, exclusively locked staging workspace.
 * @param string $directory Verified private transfer directory.
 * @return bool True once the workspace is removed; false if further cleanup is needed.
 */
function browser_upload_large_file_remove(string $directory): bool
{
    foreach (['source.bin', 'reservation', 'reservation.tmp', 'state.json.tmp', 'state.json'] as $name) {
        if (!browser_upload_large_file_unlink($directory . '/' . $name)) {
            return false;
        }
    }
    return @rmdir($directory);
}

/**
 * Unlink a known regular staging file while refusing redirected or non-file leaves.
 * @param string $path Fixed expected path under a verified workspace.
 * @return bool Whether the expected file is absent after this attempt.
 */
function browser_upload_large_file_unlink(string $path): bool
{
    clearstatcache(true, $path);
    return !is_link($path) && (!file_exists($path) || (is_file($path) && @unlink($path)));
}

/**
 * Prepare a generic staging failure without exposing private filesystem details.
 * @return BrowserUploadLargeFileException Safe storage refusal.
 */
function browser_upload_large_file_storage_error(): BrowserUploadLargeFileException
{
    return new BrowserUploadLargeFileException('upload_storage', 'Temporary upload storage is unavailable. Try again shortly.');
}
