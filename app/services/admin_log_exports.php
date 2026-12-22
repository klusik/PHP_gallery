<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/admin_log_exports.php
 * Module Type: Service Module
 *
 * Purpose:
 *   Builds bounded diagnostic summaries for large Admin log selections.
 *
 * Responsibilities:
 *   - Stream a representative report for all filtered log groups
 *   - Bound sampled rows and context without changing complete exports
 *   - State that the diagnostic is sampled and may observe live mutations
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

use Generator;
use JsonException;
use function Gallery\Models\admin_log_export_model_diagnostic_samples;

/** Bound the number of groups held in one grouped-list read.
 * Type: int. Units: groups per database query. Scope: one diagnostic export.
 * Consumers: admin_log_diagnostic_text_chunks grouped pagination.
 * Rationale: 100 groups bound row hydration while reducing per-request query
 *     overhead. Value: 100 group summaries per page.
 */
const ADMIN_LOG_DIAGNOSTIC_GROUP_PAGE_SIZE = 100;

/** Bound representative log rows included for any one group.
 * Type: int. Units: sample rows per group. Scope: one diagnostic export.
 * Consumers: admin_log_diagnostic_text_chunks and its model sample query.
 * Rationale: four newest samples show repeated behavior without approaching a
 *     complete export. Value: 4 rows per selected group.
 */
const ADMIN_LOG_DIAGNOSTIC_SAMPLE_ROWS_PER_GROUP = 4;

/** Bound diagnostic message text copied from one sampled row.
 * Type: int. Units: Unicode characters. Scope: one row in a diagnostic report.
 * Consumers: admin_log_diagnostic_bounded_entry.
 * Rationale: 1024 characters retain useful context while bounding output.
 * Value: 1024 characters per message or resolution note.
 */
const ADMIN_LOG_DIAGNOSTIC_TEXT_FIELD_LIMIT = 1024;

/** Bound encoded context copied from one sampled row.
 * Type: int. Units: UTF-8 bytes. Scope: one row in a diagnostic report.
 * Consumers: admin_log_diagnostic_bounded_entry.
 * Rationale: oversized structured context is summarized by its byte count.
 * Value: 4096 bytes per context.
 */
const ADMIN_LOG_DIAGNOSTIC_CONTEXT_BYTE_LIMIT = 4096;

/** Limit legacy context bytes selected for one sampled row.
 * Type: int. Units: UTF-8 bytes. Scope: one diagnostic database sample.
 * Consumers: admin_log_export_model_diagnostic_samples and bounded context
 *     decoding. Rationale: prevents large LONGTEXT values from expanding one
 *     sample query. Value: 8192 bytes fetched per sampled row.
 */
const ADMIN_LOG_DIAGNOSTIC_CONTEXT_FETCH_BYTES = 8192;

/** Bound a staged diagnostic report before sending any HTTP response bytes.
 * Type: int. Units: bytes. Scope: one in-flight Admin diagnostic export.
 * Consumers: admin_log_diagnostic_write_export.
 * Rationale: 16 MiB accommodates high-cardinality summaries without exposing
 *     the request to unbounded temporary storage. Value: 16777216 bytes.
 */
const ADMIN_LOG_DIAGNOSTIC_MAX_EXPORT_BYTES = 16777216;

/** Limit recursive legacy-context inspection for diagnostic redaction.
 * Type: int. Units: object/array levels. Scope: one sampled log context.
 * Consumers: admin_log_diagnostic_sanitize_context.
 * Rationale: six levels retain ordinary structured diagnostics while blocking
 *     pathological nested values. Value: 6 levels.
 */
const ADMIN_LOG_DIAGNOSTIC_CONTEXT_DEPTH_LIMIT = 6;

/** Limit diagnostic context object cardinality at each nesting level.
 * Type: int. Units: keys per object or array. Scope: one sampled log context.
 * Consumers: admin_log_diagnostic_sanitize_context.
 * Rationale: eighty fields bound recursion and output cost for legacy rows.
 * Value: 80 keys at each level.
 */
const ADMIN_LOG_DIAGNOSTIC_CONTEXT_KEYS_LIMIT = 80;

/**
 * Bound user-controlled text by Unicode characters while preserving valid UTF-8.
 *
 * @param string $value Original message or note text.
 * @param int $limit Maximum Unicode characters to retain.
 * @return string Original text when within the limit, otherwise a valid UTF-8
 *     prefix followed by an explicit truncation marker.
 */
function admin_log_diagnostic_truncate_text(string $value, int $limit): string
{
    $matched = preg_match('/^.{0,' . max(0, $limit) . '}/us', $value, $parts);
    if ($matched === 1 && strlen($parts[0]) === strlen($value)) {
        return $value;
    }
    $prefix = $matched === 1 ? $parts[0] : '';
    return $prefix . '… [truncated]';
}

/**
 * Redact credential-shaped assignments from legacy diagnostic text.
 *
 * @param string $value Arbitrary legacy log text.
 * @return string Text with recognized credentials and URL tokens redacted.
 */
function admin_log_diagnostic_scrub_text(string $value): string
{
    $scrubbed = preg_replace(
        '/(password|passphrase|token|secret|cookie|authorization|csrf|session|credential|api[_-]?key|verifier)(\\s*[:=]\\s*)(?:"[^"]*"|\'[^\']*\'|[^\\r\\n,]+)/i',
        '$1$2[REDACTED]',
        $value,
    );
    $scrubbed = is_string($scrubbed) ? $scrubbed : '[redacted text]';
    $urlScrubbed = preg_replace(
        '/([?&](?:access_token|refresh_token|token|code|key|secret|password)=)[^&\\s]+/i',
        '$1[REDACTED]',
        $scrubbed,
    );
    return is_string($urlScrubbed) ? $urlScrubbed : '[redacted text]';
}

/**
 * Recursively remove sensitive fields and scrub context strings.
 *
 * @param array<string|int,mixed>|string|int|float|bool|null $value Parsed
 *     context value at the current nesting level.
 * @param int $depth Current recursion depth, starting at zero.
 * @return array<string|int,mixed>|string|int|float|bool|null Sanitized bounded
 *     data; excessive nesting is replaced with a fixed marker.
 */
function admin_log_diagnostic_sanitize_context(
    array|string|int|float|bool|null $value,
    int $depth = 0,
): array|string|int|float|bool|null {
    if (is_string($value)) {
        return admin_log_diagnostic_scrub_text($value);
    }
    if (!is_array($value)) {
        return $value;
    }
    if ($depth >= ADMIN_LOG_DIAGNOSTIC_CONTEXT_DEPTH_LIMIT) {
        return ['truncated' => 'maximum context depth reached'];
    }
    $safe = [];
    foreach (array_slice($value, 0, ADMIN_LOG_DIAGNOSTIC_CONTEXT_KEYS_LIMIT, true) as $key => $item) {
        if (is_string($key) && preg_match(
            '/password|passphrase|token|secret|cookie|authorization|csrf|session|credential|api[_-]?key|verifier|private[_-]?key|dsn|raw[_-]?sql|sql[_-]?query/i',
            $key,
        ) === 1) {
            $safe[$key] = '[REDACTED]';
            continue;
        }
        $safe[$key] = admin_log_diagnostic_sanitize_context(
            $item,
            $depth + 1,
        );
    }
    if (count($value) > ADMIN_LOG_DIAGNOSTIC_CONTEXT_KEYS_LIMIT) {
        $safe['_truncated_fields'] = count($value)
            - ADMIN_LOG_DIAGNOSTIC_CONTEXT_KEYS_LIMIT;
    }
    return $safe;
}

/**
 * Bound sample row text and structured context for support-friendly output.
 *
 * @param array<string,int|string|null> $entry Raw sampled row from the model.
 * @return array<string,int|string|null> Copy with bounded text and context.
 */
function admin_log_diagnostic_bounded_entry(array $entry): array
{
    foreach (['message', 'resolution_note'] as $field) {
        $entry[$field] = admin_log_diagnostic_truncate_text(
            admin_log_diagnostic_scrub_text(
                (string) ($entry[$field] ?? ''),
            ),
            ADMIN_LOG_DIAGNOSTIC_TEXT_FIELD_LIMIT,
        );
    }
    $contextBytes = max(0, (int) ($entry['context_json_bytes'] ?? 0));
    $decodedContext = $contextBytes > ADMIN_LOG_DIAGNOSTIC_CONTEXT_FETCH_BYTES
        ? [
            'truncated' => true,
            'original_bytes' => $contextBytes,
        ]
        : json_decode((string) ($entry['context_json'] ?? ''), true);
    $context = is_array($decodedContext)
        ? admin_log_diagnostic_sanitize_context($decodedContext)
        : (empty($entry['context_json'])
            ? []
            : ['context_omitted' => 'invalid JSON']);
    try {
        $encoded = json_encode(
            $context,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    } catch (JsonException) {
        $encoded = '';
    }
    if (strlen($encoded) > ADMIN_LOG_DIAGNOSTIC_CONTEXT_BYTE_LIMIT) {
        $context = [
            'truncated' => true,
            'original_bytes' => strlen($encoded),
        ];
    }
    $entry['context_json'] = json_encode(
        $context,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ) ?: '{}';
    return $entry;
}

/**
 * Yield a sampled plain-text report for every group matching the filters.
 *
 * Group count and date ranges come from the aggregate grouped-list query; each
 * group includes at most four newest representative rows. Rows can change while
 * this request runs, so this report is explicitly a live diagnostic view and
 * must not be used as evidence of a complete point-in-time export.
 *
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated Admin log filters.
 * @return Generator<int,string> Sampled text chunks with total counts and
 *     per-group exported sample counts.
 */
function admin_log_diagnostic_text_chunks(array $filters): Generator
{
    $groupTotal = admin_log_grouped_count(null, $filters);
    $entryTotal = admin_log_count(null, $filters);
    yield "PHP Gallery Admin log diagnostic\n";
    yield "Report type: SAMPLED (not a complete export)\n";
    yield 'Generated at: ' . gmdate('Y-m-d H:i:s') . " UTC\n";
    yield "Snapshot: live data; concurrent changes may affect totals and samples.\n";
    yield 'Matching groups at report start: ' . $groupTotal . "\n";
    yield 'Matching records at report start: ' . $entryTotal . "\n";
    yield 'Samples per group: at most '
        . ADMIN_LOG_DIAGNOSTIC_SAMPLE_ROWS_PER_GROUP
        . "\n\n";

    $offset = 0;
    $sampledTotal = 0;
    do {
        $groups = admin_log_grouped_list(
            null,
            ADMIN_LOG_DIAGNOSTIC_GROUP_PAGE_SIZE,
            $filters,
            $offset,
        );
        foreach ($groups as $group) {
            $sampleRows = admin_log_export_model_diagnostic_samples(
                $group,
                $filters,
                ADMIN_LOG_DIAGNOSTIC_SAMPLE_ROWS_PER_GROUP,
                array_keys(admin_log_category_options()),
                array_keys(admin_log_severity_options()),
                ADMIN_LOG_DIAGNOSTIC_CONTEXT_FETCH_BYTES,
            );
            $count = max(0, (int) ($group['group_count'] ?? 0));
            $firstSeen = (string) ($group['first_created_at'] ?? '');
            $lastSeen = (string) ($group['latest_created_at'] ?? '');
            yield "GROUP\n";
            yield 'Signature: '
                . (string) ($group['group_hash'] ?? '')
                . "\n";
            yield 'Event key: ' . (string) ($group['event_key'] ?? '') . "\n";
            yield 'Level: ' . (string) ($group['level'] ?? '') . "\n";
            yield 'Severity: '
                . (string) ($group['severity'] ?? $group['level'] ?? '')
                . "\n";
            yield 'Category: ' . (string) ($group['category'] ?? '') . "\n";
            yield 'Total records in group: ' . $count . "\n";
            yield 'Time range: ' . $firstSeen . ' to ' . $lastSeen . "\n";
            yield 'Individual records exported for this group: '
                . count($sampleRows)
                . "\n\n";
            foreach ($sampleRows as $sampleRow) {
                $sampledTotal++;
                yield "--- SAMPLE ---\n";
                yield admin_log_export_text(
                    admin_log_diagnostic_bounded_entry($sampleRow),
                ) . "\n";
            }
            yield "\n";
        }
        $offset += count($groups);
    } while (count($groups) === ADMIN_LOG_DIAGNOSTIC_GROUP_PAGE_SIZE);

    yield 'Total individual records exported in this report: '
        . $sampledTotal
        . "\n";
    yield "Report type: SAMPLED (not a complete export)\n";
}

/**
 * Yield a sampled report for individually selected rows and complete groups.
 *
 * @param list<array{entry:array<string,int|string|null>,group:bool}> $selection
 *     Validated selection with overlapping individual rows already removed.
 * @param array<string,mixed> $filters Semantic filters shared with the listing.
 * @return Generator<int,string> Sampled text report with per-selection totals
 *     and an explicit cumulative count of emitted individual records.
 */
function admin_log_diagnostic_selection_text_chunks(
    array $selection,
    array $filters = [],
): Generator {
    yield "PHP Gallery Admin log selection diagnostic\n";
    yield "Report type: SAMPLED (not a complete export)\n";
    yield 'Generated at: ' . gmdate('Y-m-d H:i:s') . " UTC\n";
    yield 'Selected rows and groups: ' . count($selection) . "\n\n";
    $sampledTotal = 0;
    foreach ($selection as $item) {
        $entry = $item['entry'];
        $isGroup = $item['group'];
        if ($isGroup) {
            $summary = admin_log_group_member_summary($entry, $filters);
            $entry['group_count'] = max(
                0,
                (int) ($summary['group_count'] ?? 0),
            );
            $entry['first_created_at'] = (string) (
                $summary['first_created_at'] ?? ''
            );
            $entry['latest_created_at'] = (string) (
                $summary['latest_created_at'] ?? ''
            );
            $sampleRows = admin_log_export_model_diagnostic_samples(
                $entry,
                $filters,
                ADMIN_LOG_DIAGNOSTIC_SAMPLE_ROWS_PER_GROUP,
                array_keys(admin_log_category_options()),
                array_keys(admin_log_severity_options()),
                ADMIN_LOG_DIAGNOSTIC_CONTEXT_FETCH_BYTES,
            );
        } else {
            if (!admin_log_entry_matches_time_range($entry, $filters)) {
                continue;
            }
            $entry['group_count'] = 1;
            $entry['first_created_at'] = (string) ($entry['created_at'] ?? '');
            $entry['latest_created_at'] = (string) ($entry['created_at'] ?? '');
            $sampleRows = [$entry];
        }
        yield "SELECTION\n";
        yield 'Selection type: ' . ($isGroup ? 'group' : 'individual row') . "\n";
        yield 'Signature: ' . admin_log_group_hash_for_entry($entry) . "\n";
        yield 'Event key: ' . (string) ($entry['event_key'] ?? '') . "\n";
        yield 'Level: ' . (string) ($entry['level'] ?? '') . "\n";
        yield 'Severity: '
            . (string) ($entry['severity'] ?? $entry['level'] ?? '')
            . "\n";
        yield 'Category: ' . (string) ($entry['category'] ?? '') . "\n";
        yield 'Total records represented: '
            . (int) $entry['group_count']
            . "\n";
        yield 'Time range: '
            . (string) $entry['first_created_at']
            . ' to '
            . (string) $entry['latest_created_at']
            . "\n";
        yield 'Individual records exported for this selection: '
            . count($sampleRows)
            . "\n\n";
        foreach ($sampleRows as $sampleRow) {
            $sampledTotal++;
            yield "--- SAMPLE ---\n";
            yield admin_log_export_text(
                admin_log_diagnostic_bounded_entry($sampleRow),
            ) . "\n";
        }
        yield "\n";
    }
    yield 'Total individual records exported in this report: '
        . $sampledTotal
        . "\n";
    yield "Report type: SAMPLED (not a complete export)\n";
}

/**
 * Build a complete sampled diagnostic file before the controller sends headers.
 *
 * @param string $path Temporary file allocated by the existing Admin export
 *     temp-path owner and owned by the current request.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated Admin log filters.
 * @return int Bytes written to the staged report.
 * @throws \RuntimeException When output cannot be written or exceeds its cap.
 */
function admin_log_diagnostic_write_export(string $path, array $filters): int
{
    return admin_log_diagnostic_write_chunks(
        $path,
        admin_log_diagnostic_text_chunks($filters),
    );
}

/**
 * Stage a validated row/group selection diagnostic before the response starts.
 *
 * @param string $path Temporary file allocated by the existing Admin export
 *     temp-path owner and owned by the current request.
 * @param list<array{entry:array<string,int|string|null>,group:bool}> $selection
 *     Resolved selection with deduplicated group overlaps.
 * @param array<string,mixed> $filters Semantic filters shared with the listing.
 * @return int Bytes written to the staged report.
 * @throws \RuntimeException When output cannot be written or exceeds its cap.
 */
function admin_log_diagnostic_write_selection_export(
    string $path,
    array $selection,
    array $filters = [],
): int {
    return admin_log_diagnostic_write_chunks(
        $path,
        admin_log_diagnostic_selection_text_chunks($selection, $filters),
    );
}

/**
 * Write a bounded generator completely before any response headers are sent.
 *
 * @param string $path Request-owned temporary output path.
 * @param iterable<int,string> $chunks Prepared report chunks.
 * @return int Bytes written.
 * @throws \RuntimeException When output cannot be written or exceeds its cap.
 */
function admin_log_diagnostic_write_chunks(
    string $path,
    iterable $chunks,
): int {
    $handle = @fopen($path, 'wb');
    if (!is_resource($handle)) {
        throw new \RuntimeException('Unable to stage diagnostic export.');
    }
    $written = 0;
    try {
        foreach ($chunks as $chunk) {
            $length = strlen($chunk);
            if ($written + $length > ADMIN_LOG_DIAGNOSTIC_MAX_EXPORT_BYTES) {
                throw new \RuntimeException(
                    'Diagnostic export exceeds the bounded output size.',
                );
            }
            $offset = 0;
            while ($offset < $length) {
                $count = fwrite($handle, substr($chunk, $offset));
                if ($count === false || $count === 0) {
                    throw new \RuntimeException(
                        'Unable to write the staged diagnostic export.',
                    );
                }
                $offset += $count;
            }
            $written += $length;
        }
        if (!fflush($handle)) {
            throw new \RuntimeException(
                'Unable to finalize the staged diagnostic export.',
            );
        }
    } finally {
        fclose($handle);
    }
    return $written;
}
