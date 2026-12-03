<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: scripts/release_qualification/record.php
 * Module Type: Release Qualification Evidence Store
 *
 * Purpose:
 *   Stores operator attestations in ignored, fingerprint-specific local records.
 *
 * Responsibilities:
 *   - Keep old evidence recoverable and separate pending, pass and fail states
 *
 * Author:
 *   Rudolf Klusal
 * Contact:
 *   https://github.com/klusik
 * License:
 *   MIT License (see LICENSE file in repository)
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 * Last Updated:
 *   2026-09-20
 */

declare(strict_types=1);

namespace PhpGallery\ReleaseQualification;

use RuntimeException;
use function PhpGallery\Release\read_text;
use function PhpGallery\Release\write_text;

/**
 * Resolve a cache descendant, refusing symlink escapes through existing parents.
 *
 * @param string $root Repository root.
 * @param string $relative Safe relative path below the qualification cache.
 * @param bool $create Create missing parent directories when true.
 * @return string Absolute path to the cache entry.
 */
function cache_path(
    string $root,
    string $relative,
    bool $create = false,
): string {
    $segments = explode('/', 'cache/release-qualification/' . $relative);
    foreach ($segments as $segment) {
        if (
            $segment === '.'
            || $segment === '..'
            || !preg_match('/^[a-zA-Z0-9._-]+$/D', $segment)
        ) {
            throw new RuntimeException('Invalid qualification cache path.');
        }
    }
    $path = $root;
    foreach ($segments as $index => $segment) {
        $path .= '/' . $segment;
        if (is_link($path)) {
            throw new RuntimeException(
                'Qualification cache paths must not be linked.',
            );
        }
        assert_local_path($root, $path);
        if (
            $create
            && $index < (count($segments) - 1)
            && !is_dir($path)
            && !mkdir($path, 0775)
            && !is_dir($path)
        ) {
            throw new RuntimeException(
                'Unable to create qualification cache directory.',
            );
        }
    }
    return $path;
}

/**
 * Keep one durable record per version and exact content fingerprint.
 *
 * @param array{scope_version:int,version:string,files:array<string,string>,fingerprint:string} $snapshot Frozen release content snapshot.
 * @return string Version/fingerprint-relative JSON record path.
 */
function record_relative(array $snapshot): string
{
    return (
        $snapshot['version'] . '/' . $snapshot['fingerprint'] . '/record.json'
    );
}

/**
 * Start with every human check pending; no machine output can approve it.
 *
 * @param array{scope_version:int,version:string,files:array<string,string>,fingerprint:string} $snapshot Frozen release content snapshot.
 * @return array{schema_version:int,snapshot:array{scope_version:int,version:string,files:array<string,string>,fingerprint:string},created_at:string,manual:array<string,array{status:string,reviewer:string,evidence:string,recorded_at:?string}>,automated:null,history:list<array<string,mixed>>} New record with pending human reviews and no automated audit.
 */
function empty_record(array $snapshot): array
{
    $manual = [];
    foreach (MANUAL_CHECKS as $id => $definition) {
        $manual[$id] = [
            'status' => 'pending',
            'reviewer' => '',
            'evidence' => '',
            'recorded_at' => null,
        ];
    }
    return [
        'schema_version' => SCHEMA_VERSION,
        'snapshot' => $snapshot,
        'created_at' => gmdate(DATE_ATOM),
        'manual' => $manual,
        'automated' => null,
        'history' => [],
    ];
}

/**
 * Reject malformed local state instead of silently converting it into an approval.
 *
 * @param array<string,mixed> $record Qualification evidence record to validate.
 * @param array{scope_version:int,version:string,files:array<string,string>,fingerprint:string} $snapshot Expected frozen release content snapshot.
 * @return void Throw when record identity, reviews or captured audit evidence is invalid.
 */
function validate_record(array $record, array $snapshot): void
{
    if (
        ($record['schema_version'] ?? null) !== SCHEMA_VERSION
        || ($record['snapshot'] ?? null) !== $snapshot
        || !is_string($record['created_at'] ?? null)
        || strtotime($record['created_at']) === false
        || !is_array($record['manual'] ?? null)
        || array_keys($record['manual']) !== array_keys(MANUAL_CHECKS)
        || !is_array($record['history'] ?? null)
        || !array_key_exists('automated', $record)
    ) {
        throw new RuntimeException(
            'Invalid qualification record or content identity.',
        );
    }
    foreach ($record['manual'] as $review) {
        if (
            !is_array($review)
            || !in_array(
                $review['status'] ?? null,
                ['pending', 'pass', 'fail'],
                true,
            )
            || !is_string($review['reviewer'] ?? null)
            || !is_string($review['evidence'] ?? null)
            || (
                $review['status'] !== 'pending'
                && (
                    trim($review['reviewer']) === ''
                    || trim($review['evidence']) === ''
                    || !is_string($review['recorded_at'] ?? null)
                    || strtotime($review['recorded_at']) === false
                )
            )
        ) {
            throw new RuntimeException(
                'Invalid manual evidence in qualification record.',
            );
        }
    }
    if ($record['automated'] !== null) {
        validate_audit_evidence($record['automated']);
        assert_audit_fingerprint($record['automated']['report'], $snapshot);
    }
}

/**
 * Read current evidence only; previous fingerprints cannot satisfy current checks.
 *
 * @param string $root Repository or isolated fixture root.
 * @param array{scope_version:int,version:string,files:array<string,string>,fingerprint:string} $snapshot Frozen content identity used to locate and validate the record.
 * @return ?array{
 *   schema_version:int,
 *   snapshot:array{scope_version:int,version:string,files:array<string,string>,fingerprint:string},
 *   created_at:string,
 *   manual:array<string,array{status:'pending'|'pass'|'fail',reviewer:string,evidence:string,recorded_at:?string}>,
 *   automated:?array{
 *     report_sha256:string,captured_at:string,report_json:string,
 *     report:array{
 *       schema_version:1,profile:'release',status:'PASS'|'FAIL'|'BLOCKED',
 *       started_at:string,duration_seconds:int|float,
 *       source_fingerprint_before:string,source_fingerprint_after:string,
 *       tasks:list<array{
 *         id:string,label:string,summary:string,
 *         status:'PASS'|'FAIL'|'SKIP'|'BLOCKED',
 *         counts:array{skipped?:int,blocked?:int,failed?:int,errors?:int},
 *         details:array{gaps?:list<string>,problems?:list<string>}
 *       }>,
 *       environment:list<array{component:string,value:string,status:'PASS'|'FAIL'|'SKIP'|'BLOCKED'}>
 *     }
 *   },
 *   history:list<
 *     array{kind:'manual',check:string,status:'pending'|'pass'|'fail',reviewer:string,evidence:string,recorded_at:?string}
 *     | array{kind:'automated',report_sha256:string,captured_at:string,report_json:string,report:array{
 *         schema_version:1,profile:'release',status:'PASS'|'FAIL'|'BLOCKED',
 *         started_at:string,duration_seconds:int|float,
 *         source_fingerprint_before:string,source_fingerprint_after:string,
 *         tasks:list<array{id:string,label:string,summary:string,status:'PASS'|'FAIL'|'SKIP'|'BLOCKED',counts:array{skipped?:int,blocked?:int,failed?:int,errors?:int},details:array{gaps?:list<string>,problems?:list<string>} }>,
 *         environment:list<array{component:string,value:string,status:'PASS'|'FAIL'|'SKIP'|'BLOCKED'}>
 *     }}
 *   >
 * } Validated current record, or null when no record exists for this fingerprint.
 * @throws RuntimeException When an existing record is malformed or mismatched.
 * @throws JsonException When the persisted record is not valid JSON.
 */
function load_record(string $root, array $snapshot): ?array
{
    $path = cache_path($root, record_relative($snapshot));
    if (!is_file($path)) {
        return null;
    }
    $record = json_decode(read_text($path), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($record)) {
        throw new RuntimeException('Invalid qualification record JSON.');
    }
    validate_record($record, $snapshot);
    return $record;
}

/**
 * Serialize local updates under a lock and atomically replace only the owned record.
 *
 * @param string $root Repository root.
 * @param array{scope_version:int,version:string,files:array<string,string>,fingerprint:string} $snapshot Frozen release content snapshot.
 * @param callable(?array):array $update Callback that receives the current record and returns its replacement.
 * @return array<string,mixed> Validated and persisted qualification record.
 */
function update_record(string $root, array $snapshot, callable $update): array
{
    $path = cache_path($root, record_relative($snapshot), true);
    $lockPath = cache_path(
        $root,
        dirname(record_relative($snapshot)) . '/record.lock',
        true,
    );
    $lock = fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Unable to lock qualification record.');
    }
    try {
        $record = $update(load_record($root, $snapshot));
        validate_record($record, $snapshot);
        assert_fingerprint(
            snapshot($root, $snapshot['version']),
            $snapshot['fingerprint'],
        );
        write_text($path, encode($record));
        return $record;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Initialize idempotently; changed bytes select a new all-pending record.
 *
 * @param string $root Repository root.
 * @param array{scope_version:int,version:string,files:array<string,string>,fingerprint:string} $snapshot Frozen release content snapshot.
 * @return array<string,mixed> Existing validated or newly initialized qualification record.
 */
function initialize(string $root, array $snapshot): array
{
    return update_record(
        $root,
        $snapshot,
        static fn(?array $existing): array => $existing ?? empty_record(
            $snapshot,
        ),
    );
}

/**
 * Record an explicit human result, preserving earlier entries in the local history.
 *
 * @param string $root Repository root.
 * @param array{scope_version:int,version:string,files:array<string,string>,fingerprint:string} $snapshot Frozen release content snapshot.
 * @param string $id Registered manual check identifier.
 * @param string $status Review state: pending, pass, or fail.
 * @param string $reviewer Human reviewer name or identifier.
 * @param string $evidence Concise evidence reference or rationale.
 * @return array<string,mixed> Updated validated qualification record.
 */
function record_manual(
    string $root,
    array $snapshot,
    string $id,
    string $status,
    string $reviewer,
    string $evidence,
): array {
    if (
        !isset(MANUAL_CHECKS[$id])
        || !in_array($status, ['pending', 'pass', 'fail'], true)
    ) {
        throw new RuntimeException(
            'Unknown manual check or status; use pending, pass or fail.',
        );
    }
    $reviewer = trim($reviewer);
    $evidence = trim($evidence);
    if (
        $reviewer === ''
        || $evidence === ''
        || strlen($reviewer) > 160
        || strlen($evidence) > 2000
        || preg_match('/[\x00-\x1f\x7f]/', $reviewer . $evidence)
    ) {
        throw new RuntimeException(
            'Supply a reviewer (1-160 bytes) and concise single-line evidence (1-2000 bytes).',
        );
    }
    return update_record(
        $root,
        $snapshot,
        static function (?array $record) use (
            $id,
            $status,
            $reviewer,
            $evidence,
        ): array {
            if ($record === null) {
                throw new RuntimeException(
                    'Run init for this fingerprint before recording evidence.',
                );
            }
            $review = [
                'status' => $status,
                'reviewer' => $reviewer,
                'evidence' => $evidence,
                'recorded_at' => gmdate(DATE_ATOM),
            ];
            $record['manual'][$id] = $review;
            $record['history'][] =
                ['kind' => 'manual', 'check' => $id] + $review;
            return $record;
        },
    );
}

/**
 * Summarize current manual state and audited coverage without equating their statuses.
 *
 * @param array<string,mixed> $record Current qualification record.
 * @param string $phase Qualification phase, pre-publication or post-publication.
 * @param bool $initialized Whether a record exists for the current snapshot.
 * @return array{status:string,phase:string,initialized:bool,version:string,fingerprint:string,automated:?array<string,mixed>,manual:array<string,mixed>,unresolved:list<string>,later:list<string>,coverage_gaps:list<string>} Summary of unresolved reviews and automated coverage gaps.
 */
function qualification_status(
    array $record,
    string $phase,
    bool $initialized = true,
): array {
    $unresolved = [];
    $later = [];
    foreach (MANUAL_CHECKS as $id => $definition) {
        if ($record['manual'][$id]['status'] === 'pass') {
            continue;
        }
        if (
            $phase === 'pre-publication'
            && $definition['phase'] === 'post-publication'
        ) {
            $later[] = $id;
        } else {
            $unresolved[] = $id;
        }
    }
    $automated = $record['automated'];
    $gaps = $automated === null ? [] : audit_gaps($automated['report']);
    $complete =
        $initialized
        && $unresolved === []
        && $automated !== null
        && $automated['report']['status'] === 'PASS'
        && $gaps === [];
    return [
        'status' => $complete ? 'COMPLETE' : 'INCOMPLETE',
        'phase' => $phase,
        'initialized' => $initialized,
        'version' => $record['snapshot']['version'],
        'fingerprint' => $record['snapshot']['fingerprint'],
        'automated' => $automated,
        'manual' => $record['manual'],
        'unresolved' => $unresolved,
        'later' => $later,
        'coverage_gaps' => $gaps,
    ];
}
