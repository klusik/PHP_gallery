<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/browser_upload_large_file_service_test.php
 * Module Type: Regression Test
 * Purpose: Exercise bounded resumable original staging and finalization.
 * Responsibilities: Verify identity, fragment integrity, replay, recovery and canonical attachment.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services {
    /** Resolve the synthetic gallery folder.
     * @param string $relative Synthetic relative path.
     * @return string Confined fixture path.
     */
    function gallery_abs_path(string $relative): string
    {
        return $GLOBALS['gallery_pdf_documents_test_root'] . '/' . $relative;
    }

    /** Resolve the physical gallery fixture root.
     * @return string Root of the disposable synthetic gallery.
     */
    function galleries_root(): string
    {
        return $GLOBALS['gallery_pdf_documents_test_root'];
    }

    /** Resolve the optional presentation maintenance owner in the fixture.
     * @param bool $requireKnown Whether the optional owner must be ready.
     * @return null Legacy fixture has no optional maintenance owner.
     */
    function maintenance_center_model_mutation_owner(bool $requireKnown = false): ?array
    {
        return null;
    }
}

namespace Gallery\Models {
    /** Capture the canonical attachment totals without a database in this service fixture.
     * @param int $galleryId Owning physical gallery.
     * @param string $kind Attachment accounting category.
     * @param int $count Number of committed originals.
     * @param int $bytes Committed logical bytes.
     * @param int $errors Optional accounting warnings.
     * @param bool $onlyMissing Fixture accepts the normal replace mode.
     * @return void Records the values passed to the production accounting boundary.
     */
    function gallery_attachment_storage_model_store(
        int $galleryId,
        string $kind,
        int $count,
        int $bytes,
        int $errors = 0,
        bool $onlyMissing = false,
    ): void {
        $GLOBALS['large_upload_test_accounting'][$galleryId][$kind] = [$count, $bytes, $errors];
    }
}

namespace Gallery\Core {
    /** Check confinement inside the synthetic root.
     * @param string $root Root path.
     * @param string $candidate Confined candidate path.
     * @return bool Whether the path is inside the fixture.
     */
    function path_inside(string $root, string $candidate): bool
    {
        return str_starts_with($candidate, rtrim($root, '/') . '/');
    }

    /** Expose the private cache configuration for this fixture.
     * @return array{zip_cache_path:string} Disposable configured upload cache.
     */
    function cms_config(): array
    {
        return ['zip_cache_path' => $GLOBALS['large_upload_test_cache'] . '/batches'];
    }

}

namespace {
    require_once __DIR__ . '/support/gallery_attachment_usage_legacy_schema_fixture.php';
    require_once dirname(__DIR__) . '/app/services/browser_uploads.php';
    require_once dirname(__DIR__) . '/app/services/gallery_pdf_documents.php';
    require_once dirname(__DIR__) . '/app/services/presentation_schema_policy.php';

    /**
     * Reproduce the reported PDF size in the single required boundary regression.
     * Type: int. Units: bytes. Scope: one generated test original.
     * Consumers: streamed PDF fixture and final size assertion.
     * Rationale: floor of 28.3 MiB crosses the previous 25 MiB policy.
     */
    const LARGE_UPLOAD_TEST_PDF_BYTES = 29_674_700;

    /**
     * Exercise multiple fragments while bounding temporary bytes and allocations.
     * Type: int. Units: bytes. Scope: one test PHP fragment, excluding multipart metadata.
     * Consumers: streaming fixture transfer.
     * Rationale: one million bytes exercises multi-fragment behavior in a short regression.
     */
    const LARGE_UPLOAD_TEST_FRAGMENT_BYTES = 1_000_000;

    /** Assert a lifecycle condition. @param bool $condition Expected value. @param string $message Failure detail. @return void */
    function large_upload_test_assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /** Require a transfer refusal with an exact stable code. @param callable():mixed $operation Attempt. @param string $reason Expected code. @return void */
    function large_upload_test_refuses(callable $operation, string $reason): void
    {
        try {
            $operation();
        } catch (\Gallery\Services\BrowserUploadLargeFileException $error) {
            large_upload_test_assert($error->reason === $reason, 'Unexpected refusal: ' . $error->reason);
            return;
        }
        throw new RuntimeException('Expected refusal: ' . $reason);
    }

    $root = sys_get_temp_dir() . '/gallery-large-upload-' . bin2hex(random_bytes(8));
    mkdir($root, 0700, true);
    $GLOBALS['large_upload_test_cache'] = $root;
    $GLOBALS['gallery_pdf_documents_test_root'] = $root;
    $GLOBALS['gallery_pdf_documents_settings'] = [];
    $GLOBALS['gallery_pdf_documents_usage_music_lock_busy'] = false;
    $GLOBALS['gallery_pdf_documents_usage_galleries'] = [];
    $GLOBALS['gallery_pdf_documents_usage_picker_calls'] = [];
    $GLOBALS['gallery_pdf_documents_usage_dirty_calls'] = [];
    $GLOBALS['gallery_pdf_documents_usage_missing_ids'] = [];
    \Gallery\Services\schema_inspection_set_query_executor_for_tests(
        static fn(string $objectType, string $table, string $object): bool => false,
    );
    $galleryDirectory = $root . '/gallery';
    mkdir($galleryDirectory, 0700);
    $source = $root . '/generated.pdf';
    // The reported file crosses the former 25 MiB boundary. A valid generated
    // PDF keeps the test independent of the actual airport document.
    $reportedPdfBytes = LARGE_UPLOAD_TEST_PDF_BYTES;
    $stream = fopen($source, 'wb');
    fwrite($stream, "%PDF-1.4\n");
    $offsets = [];
    foreach ([
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << >> >>',
    ] as $index => $object) {
        $offsets[] = ftell($stream);
        fwrite($stream, ($index + 1) . " 0 obj\n$object\nendobj\n");
    }
    // Four is the unreferenced binary stream object. Reserve fixed-width
    // length/xref fields so its payload can be streamed to the exact test size.
    $offsets[] = ftell($stream);
    $streamHeader = "4 0 obj\n<< /Length %010d >>\nstream\n";
    $streamEnd = "\nendstream\nendobj\n";
    $xref = "xref\n0 5\n0000000000 65535 f \n";
    foreach ($offsets as $objectOffset) {
        $xref .= sprintf("%010d 00000 n \n", $objectOffset);
    }
    $trailer = "trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n%010d\n%%%%EOF\n";
    $remaining = $reportedPdfBytes - ftell($stream) - strlen(sprintf($streamHeader, 0))
        - strlen($streamEnd . $xref . sprintf($trailer, 0));
    fwrite($stream, sprintf($streamHeader, $remaining));
    // Bounded deterministic bytes. Each SHA-256 block has a distinct input.
    $counter = 0;
    while ($remaining > 0) {
        $piece = substr(hash('sha256', (string) $counter++, true), 0, $remaining);
        fwrite($stream, $piece);
        $remaining -= strlen($piece);
    }
    fwrite($stream, $streamEnd);
    $xrefOffset = ftell($stream);
    fwrite($stream, $xref . sprintf($trailer, $xrefOffset));
    fclose($stream);
    $size = filesize($source);
    $digest = hash_file('sha256', $source);
    $id = sprintf('%08x', time()) . substr(hash('sha256', bin2hex(random_bytes(16))), 8);
    $metadata = ['kind' => 'pdf', 'name' => 'large.pdf', 'size' => $size, 'sha256' => $digest];
    $budget = LARGE_UPLOAD_TEST_FRAGMENT_BYTES;
    try {
        $logicalLimit = \Gallery\Services\GALLERY_PDF_DOCUMENT_MAX_BYTES;
        $state = \Gallery\Services\browser_upload_large_file_begin(7, 9, $id, $metadata, $logicalLimit);
        large_upload_test_assert($state['state'] === 'receiving' && $state['next_offset'] === 0, 'Begin starts empty receiving state.');
        $oversized = array_replace($metadata, ['size' => $logicalLimit + 1]);
        large_upload_test_refuses(
            static fn(): array => \Gallery\Services\browser_upload_large_file_begin(
                7, 9, $id, $oversized, $logicalLimit,
            ),
            'upload_too_large',
        );
        large_upload_test_refuses(
            static fn(): array => \Gallery\Services\browser_upload_large_file_begin(
                7, 9, $id, $metadata, \Gallery\Services\GALLERY_PDF_LEGACY_SOURCE_MAX_BYTES,
            ),
            'upload_too_large',
        );
        large_upload_test_refuses(
            static fn(): array => \Gallery\Services\browser_upload_large_file_finalize(
                7, 9, $id, static fn(): array => ['ok' => true],
            ),
            'upload_incomplete',
        );
        $input = fopen($source, 'rb');
        $offset = 0;
        $replayed = false;
        while (!feof($input)) {
            $bytes = fread($input, $budget);
            if ($bytes === '') {
                break;
            }
            $fragment = $root . '/part.bin';
            file_put_contents($fragment, $bytes);
            $partHash = hash('sha256', $bytes);
            if (!$replayed) {
                large_upload_test_refuses(
                    static fn(): array => \Gallery\Services\browser_upload_large_file_admit(
                        7, 9, $id, $offset, hash('sha256', 'wrong fragment'), $fragment, $budget,
                    ),
                    'upload_integrity',
                );
            }
            $state = \Gallery\Services\browser_upload_large_file_admit(7, 9, $id, $offset, $partHash, $fragment, $budget);
            if (!$replayed) {
                $again = \Gallery\Services\browser_upload_large_file_admit(7, 9, $id, $offset, $partHash, $fragment, $budget);
                large_upload_test_assert($again['next_offset'] === $state['next_offset'], 'Exact fragment replay is acknowledged without duplication.');
                $replayed = true;
            }
            $offset += strlen($bytes);
        }
        fclose($input);
        large_upload_test_assert($offset === $size, 'All source bytes were acknowledged.');
        $other = $root . '/different.bin';
        file_put_contents($other, 'bad');
        large_upload_test_refuses(
            static fn(): array => \Gallery\Services\browser_upload_large_file_admit(
                7, 9, $id, 0, hash('sha256', 'bad'), $other, $budget,
            ),
            'upload_chunk_conflict',
        );
        $finalizer = static function (string $verified, array $original, callable $checkpoint): array {
            $record = \Gallery\Services\gallery_pdf_documents_attach(
                ['id' => 9, 'folder_path' => 'gallery'],
                $verified,
                $original['name'],
                'Large upload fixture',
                'browser_upload',
                null,
                false,
                substr(hash('sha256', 'large-fixture'), 0, 32),
            );
            $path = \Gallery\Services\gallery_pdf_documents_read(
                ['id' => 9, 'folder_path' => 'gallery'],
                $record['id'],
            )['path'];
            $checkpoint('pdf_document', ['document_id' => $record['id'], 'sha256' => $record['sha256']]);
            return ['ok' => true, 'document_id' => $record['id'], 'sha256' => hash_file('sha256', $path)];
        };
        $completed = \Gallery\Services\browser_upload_large_file_finalize(7, 9, $id, $finalizer);
        $document = \Gallery\Services\gallery_pdf_documents_read(['id' => 9, 'folder_path' => 'gallery'], $completed['result']['document_id']);
        large_upload_test_assert($size === $reportedPdfBytes && $completed['state'] === 'completed' && hash_file('sha256', $document['path']) === $digest, 'Finalized PDF is byte-identical in canonical gallery attachment storage.');
        large_upload_test_assert(
            ($GLOBALS['large_upload_test_accounting'][9]['pdf'] ?? null) === [1, $size, 0],
            'Attachment storage accounting records one original and the complete size.',
        );
        $recovered = \Gallery\Services\browser_upload_large_file_finalize(7, 9, $id, $finalizer);
        large_upload_test_assert($recovered['result']['document_id'] === $completed['result']['document_id'], 'Lost finalization response recovers the saved result.');

        $cancelId = sprintf('%08x', time()) . substr(hash('sha256', bin2hex(random_bytes(16))), 8);
        $cancelMeta = ['kind' => 'image', 'name' => 'cancel.jpg', 'size' => 3, 'sha256' => hash('sha256', 'abc')];
        \Gallery\Services\browser_upload_large_file_begin(7, 9, $cancelId, $cancelMeta, 10);
        file_put_contents($other, 'abc');
        \Gallery\Services\browser_upload_large_file_admit(7, 9, $cancelId, 0, hash('sha256', 'abc'), $other, 10);
        $cancelled = \Gallery\Services\browser_upload_large_file_cancel(7, 9, $cancelId);
        large_upload_test_assert($cancelled['state'] === 'cancelled', 'Cancellation publishes a terminal state.');

        $corruptId = sprintf('%08x', time()) . bin2hex(random_bytes(28));
        $badDigest = array_replace($cancelMeta, ['sha256' => hash('sha256', 'xyz')]);
        \Gallery\Services\browser_upload_large_file_begin(7, 9, $corruptId, $badDigest, 10);
        \Gallery\Services\browser_upload_large_file_admit(7, 9, $corruptId, 0, hash('sha256', 'abc'), $other, 10);
        large_upload_test_refuses(
            static fn(): array => \Gallery\Services\browser_upload_large_file_finalize(
                7, 9, $corruptId, static fn(): array => throw new RuntimeException('Corrupt input reached registration.'),
            ),
            'upload_integrity',
        );
        $corrupt = \Gallery\Services\browser_upload_large_file_status(7, 9, $corruptId);
        large_upload_test_assert($corrupt['state'] === 'cancelled' && $corrupt['result'] === null, 'A complete but corrupt source has no committed result.');

        $capacityId = sprintf('%08x', time()) . bin2hex(random_bytes(28));
        $reservationLimit = \Gallery\Services\BROWSER_UPLOAD_LARGE_MAX_STAGED_BYTES;
        $unavailable = array_replace($metadata, ['size' => $reservationLimit + 1]);
        large_upload_test_refuses(
            static fn(): array => \Gallery\Services\browser_upload_large_file_begin(
                7, 9, $capacityId, $unavailable, $reservationLimit + 1,
            ),
            'upload_capacity',
        );
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }
    echo "Browser large-file service regression passed.\n";
}
