<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: scripts/release_lib.php
 * Module Type: Release Tooling Library
 *
 * Purpose:
 *   Centralizes deterministic release-version preparation and consistency checks.
 *
 * Responsibilities:
 *   - Validate release version identifiers
 *   - Update only explicitly registered current-version markers
 *   - Maintain release metadata without rewriting historical entries
 *   - Create an unmistakable patch-notes scaffold for a new version
 *   - Evaluate release consistency without changing repository files
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Do not replace arbitrary version-looking strings. Historical version references are intentional.
 *
 * Last Updated:
 *   2026-09-05
 */

declare(strict_types=1);

namespace PhpGallery\Release;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Accept a word separator within one Markdown paragraph, preserving its bytes.
 *
 * Type: string. Units: PCRE source syntax.
 * Scope: word boundaries in registered Markdown version markers.
 * Consumers: prepare_version_markers() and collect_consistency_checks().
 * Rationale: accept horizontal whitespace or one LF/CRLF continuation with
 * indentation; exclude blank paragraph boundaries and preserve matched bytes.
 * @var string Shared word-separator pattern, used without changing its captures.
 */
const MARKDOWN_MARKER_WORD_GAP = '(?:[ \t]+|\r?\n[ \t]*)';

/**
 * Return the repository root.
 *
 * @return string Absolute path to the checkout containing the scripts directory.
 */
function project_root(): string
{
    return dirname(__DIR__);
}

/**
 * Return true when a version uses the supported X.Y or X.Y.Z numeric form.
 *
 * @param string $version Candidate release version.
 * @return bool True when the version has the supported numeric form.
 */
function valid_version(string $version): bool
{
    return (
        preg_match(
            '/^(0|[1-9]\d*)\.(0|[1-9]\d*)(?:\.(0|[1-9]\d*))?$/',
            $version,
        ) === 1
    );
}

/**
 * Resolve a reproducible release date without trusting the runner wall clock.
 *
 * @param array<string,mixed>|null $existing Existing metadata for this exact version, or null before first preparation.
 * @param string $version Canonical X.Y[.Z] release version.
 * @param ?string $initialEpoch Immutable source-commit epoch in Unix seconds, required only for new metadata.
 * @param DateTimeZone $timezone Display timezone shared by metadata and all four manuals.
 * @return DateTimeImmutable Existing valid release moment or deterministic initial commit moment.
 */
function resolve_release_moment(
    ?array $existing,
    string $version,
    ?string $initialEpoch,
    DateTimeZone $timezone,
): DateTimeImmutable {
    if (!valid_version($version)) {
        throw new RuntimeException(
            'Invalid release version for timestamp binding.',
        );
    }
    if ($existing !== null) {
        $timestamp = $existing['released_at'] ?? null;
        if (
            ($existing['tag'] ?? null) !== 'v_' . $version
            || !is_string($timestamp)
            || preg_match(
                '/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/D',
                $timestamp,
            ) !== 1
        ) {
            throw new RuntimeException(
                'Existing release metadata has a missing or mismatched tag/timestamp.',
            );
        }
        $moment = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $timestamp,
            $timezone,
        );
        if (!$moment || $moment->format('Y-m-d H:i:s') !== $timestamp) {
            throw new RuntimeException(
                'Existing release metadata has an invalid or inconsistent timestamp.',
            );
        }
        // Early release records use a dotted day, e.g. "3. September 2026".
        // Preserve validated reviewed bytes without admitting arbitrary labels.
        if (!in_array(
            $existing['released_label'] ?? null,
            [$moment->format('j F Y, H:i'), $moment->format('j. F Y, H:i')],
            true,
        )) {
            throw new RuntimeException(
                'Existing release metadata has an inconsistent edition label.',
            );
        }
        return $moment;
    }
    if (
        $initialEpoch === null
        || preg_match('/^[1-9]\\d{0,10}$/D', $initialEpoch) !== 1
        || filter_var($initialEpoch, FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 946684800,
        ]]) === false
    ) {
        throw new RuntimeException(
            'RELEASE_INITIAL_EPOCH must be a valid immutable source-commit timestamp.',
        );
    }
    return (new DateTimeImmutable('@' . $initialEpoch))->setTimezone($timezone);
}

/**
 * Read a required text file.
 *
 * @param string $path File path to read as bytes interpreted by PHP strings.
 * @return string Complete file contents.
 */
function read_text(string $path): string
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Unable to read file: ' . $path);
    }
    return $contents;
}

/**
 * Atomically write a text file when its content changed.
 *
 * @param string $path Destination file path.
 * @param string $contents Complete replacement contents.
 * @return bool True when replaced, or false when existing bytes already match.
 */
function write_text(string $path, string $contents): bool
{
    $existing = is_file($path) ? file_get_contents($path) : false;
    if ($existing === $contents) {
        return false;
    }

    $directory = dirname($path);
    $temporary = tempnam($directory, '.release-');
    if ($temporary === false) {
        throw new RuntimeException('Unable to create temporary file in: '
            . $directory);
    }
    if (file_put_contents($temporary, $contents) === false) {
        @unlink($temporary);
        throw new RuntimeException('Unable to write temporary release file: '
            . $temporary);
    }
    if (is_file($path)) {
        @chmod($temporary, fileperms($path) & 0777);
    }
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('Unable to replace file: ' . $path);
    }
    return true;
}

/**
 * Detect the runtime CMS version from app/bootstrap.php.
 *
 * @param string $root Repository or isolated fixture root.
 * @return string Detected CMS version.
 */
function detect_cms_version(string $root): string
{
    $contents = read_text($root . '/app/bootstrap.php');
    if (
        preg_match(
            "/const\\s+CMS_VERSION\\s*=\\s*['\"]([^'\"]+)['\"]\\s*;/",
            $contents,
            $match,
        ) !== 1
    ) {
        throw new RuntimeException(
            'Unable to detect CMS_VERSION in app/bootstrap.php.',
        );
    }
    return (string) $match[1];
}

/**
 * Replace exactly one registered marker in a file.
 *
 * @param string $path File containing the registered marker.
 * @param string $pattern Regular expression matching exactly one marker.
 * @param string $replacement Replacement text for the matched marker.
 * @param string $label Human-readable marker label for errors.
 * @return bool True when file contents changed.
 */
function replace_registered_marker(
    string $path,
    string $pattern,
    string $replacement,
    string $label,
): bool {
    $contents = read_text($path);
    $count = 0;
    $updated = preg_replace($pattern, $replacement, $contents, 1, $count);
    if ($updated === null || $count !== 1) {
        throw new RuntimeException(
            'Expected exactly one '
                . $label
                . ' marker in '
                . $path
                . '; found '
                . $count
                . '.',
        );
    }
    return write_text($path, $updated);
}

/**
 * Update registered current-version markers while retaining Markdown wrapping.
 *
 * @param string $root Repository or isolated fixture root.
 * @param string $version Validated target X.Y or X.Y.Z version.
 * @param string $manualDate Release edition date for the English TeX source.
 *
 * @return list<string> Repository-relative paths that changed.
 */
function prepare_version_markers(
    string $root,
    string $version,
    string $manualDate,
): array {
    $gap = MARKDOWN_MARKER_WORD_GAP;
    $definitions = [
        [
            'app/bootstrap.php',
            "/(const\\s+CMS_VERSION\\s*=\\s*['\"])[^'\"]+(['\"]\\s*;)/",
            '${1}' . $version . '${2}',
            'runtime version',
        ],
        [
            'README.md',
            '/(\*\*Current' . $gap . 'Version:\*\*(?:' . $gap . ')?)[^\r\n]+/',
            '${1}' . $version,
            'README current version',
        ],
        [
            'TESTING.md',
            '/(This'
                . $gap
                . 'guide'
                . $gap
                . 'applies'
                . $gap
                . 'to'
                . $gap
                . 'PHP'
                . $gap
                . 'Gallery'
                . $gap
                . 'Version'
                . $gap
                . ')[0-9]+(?:\.[0-9]+){1,2}(\.)/',
            '${1}' . $version . '${2}',
            'testing-guide version',
        ],
        [
            'DATABASE.md',
            '/(as'
                . $gap
                . 'of'
                . $gap
                . 'application'
                . $gap
                . 'version'
                . $gap
                . ')[0-9]+(?:\.[0-9]+){1,2}(\.)/',
            '${1}' . $version . '${2}',
            'database-document version',
        ],
        [
            'ARCHITECTURE.md',
            "/(const\\s+CMS_VERSION\\s*=\\s*['\"])[^'\"]+(['\"]\\s*;)/",
            '${1}' . $version . '${2}',
            'architecture version example',
        ],
        [
            'docs/PHP_Gallery_Manual.tex',
            '/(\\\\newcommand\{\\\\version\}\{)[^}]+(\})/',
            '${1}' . $version . '${2}',
            'manual version',
        ],
        [
            'docs/PHP_Gallery_Manual.tex',
            '/(\\\\newcommand\{\\\\manualdate\}\{)[^}]+(\})/',
            '${1}' . $manualDate . '${2}',
            'manual edition date',
        ],
    ];

    $changed = [];
    foreach ($definitions as [$relative, $pattern, $replacement, $label]) {
        if (replace_registered_marker(
            $root . '/' . $relative,
            $pattern,
            $replacement,
            $label,
        )) {
            $changed[] = $relative;
        }
    }
    return array_values(array_unique($changed));
}

/**
 * Upsert one release-metadata entry while preserving all historical formatting/content.
 * A new entry gets the current time when no release timestamp is supplied.
 *
 * @param string $root Repository root containing release-metadata.json.
 * @param string $version Target release version.
 * @param ?DateTimeImmutable $releasedAt Explicit timestamp, or null to preserve/default it.
 * @return bool True when the metadata file changed.
 */
function upsert_release_metadata(
    string $root,
    string $version,
    ?DateTimeImmutable $releasedAt = null,
): bool {
    $path = $root . '/release-metadata.json';
    $contents = read_text($path);
    $decoded = json_decode($contents, true);
    if (!is_array($decoded)) {
        throw new RuntimeException(
            'release-metadata.json is not a valid JSON object.',
        );
    }

    $existing = $decoded[$version] ?? null;
    if ($releasedAt === null && is_array($existing)) {
        $releasedAtText = (string) ($existing['released_at'] ?? '');
        $releasedLabel = (string) ($existing['released_label'] ?? '');
        $existingTag = (string) ($existing['tag'] ?? '');
        if (
            $releasedAtText !== ''
            && $releasedLabel !== ''
            && $existingTag === 'v_' . $version
        ) {
            return false;
        }
        if ($releasedAtText === '' || $releasedLabel === '') {
            $releasedAt = new DateTimeImmutable('now');
        }
    } else {
        $releasedAtText = '';
        $releasedLabel = '';
        if ($releasedAt === null) {
            $releasedAt = new DateTimeImmutable('now');
        }
    }

    if ($releasedAt !== null) {
        $releasedAtText = $releasedAt->format('Y-m-d H:i:s');
        $releasedLabel = $releasedAt->format('j F Y, H:i');
    }

    $entryLines = [
        '    ' . json_encode($version, JSON_UNESCAPED_SLASHES) . ': {',
        '        "released_at": '
            . json_encode($releasedAtText, JSON_UNESCAPED_SLASHES)
            . ',',
        '        "released_label": '
            . json_encode($releasedLabel, JSON_UNESCAPED_SLASHES)
            . ',',
        '        "tag": '
            . json_encode('v_' . $version, JSON_UNESCAPED_SLASHES),
        '    }',
    ];
    $block = implode("\n", $entryLines);

    $quotedVersion = preg_quote($version, '/');
    $pattern =
        '/^\s*"' . $quotedVersion . '"\s*:\s*\{.*?^\s*\}(?=\s*,|\s*$)/ms';
    if (preg_match($pattern, $contents) === 1) {
        $updated = preg_replace($pattern, $block, $contents, 1);
        if ($updated === null) {
            throw new RuntimeException(
                'Unable to update release metadata entry for ' . $version . '.',
            );
        }
        return write_text($path, $updated);
    }

    $openBrace = strpos($contents, '{');
    if ($openBrace === false) {
        throw new RuntimeException('release-metadata.json has no root object.');
    }
    $tail = substr($contents, $openBrace + 1);
    $hasEntries = trim($tail, " \t\r\n}") !== '';
    $insertion = "\n" . $block . ($hasEntries ? ',' : '') . "\n";
    $updated =
        substr($contents, 0, $openBrace + 1)
        . $insertion
        . ltrim($tail, "\r\n");
    return write_text($path, $updated);
}

/**
 * Ensure a new version has an explicit patch-notes work item.
 *
 * @param string $root Repository or isolated fixture root.
 * @param string $version Target release version.
 * @return bool True when the scaffold was added.
 */
function ensure_patch_notes_scaffold(string $root, string $version): bool
{
    $path = $root . '/PATCH_NOTES.md';
    $contents = read_text($path);
    if (
        preg_match(
            '/^## Version\s+' . preg_quote($version, '/') . '\s*$/m',
            $contents,
        ) === 1
    ) {
        return false;
    }

    $scaffold =
        "## Version {$version}\n\n"
        . "<!-- RELEASE_NOTES_TODO: replace this scaffold with complete release notes before publishing. -->\n\n"
        . "Release notes for Version {$version} are not complete yet.\n\n"
        . "### Highlights\n\n- TODO: describe the release highlights.\n\n"
        . "### Technical Details\n\n- TODO: describe implementation, migration, frontend, backend, and compatibility changes.\n\n"
        . "### Tests\n\n- TODO: describe added or changed verification coverage.\n\n"
        . "### User Impact\n\n- TODO: describe administrator and visitor impact.\n\n";

    if (preg_match('/\A(# Patch notes\s*\R+)/i', $contents, $match) !== 1) {
        throw new RuntimeException(
            'PATCH_NOTES.md does not start with the expected title.',
        );
    }
    $updated =
        substr($contents, 0, strlen($match[1]))
        . $scaffold
        . substr($contents, strlen($match[1]));
    return write_text($path, $updated);
}

/**
 * Extract one version marker using a capture group.
 *
 * @param string $path File whose contents are searched.
 * @param string $pattern PCRE pattern with the desired value in capture group 1.
 * @return ?string Captured marker, or null when the pattern does not match.
 */
function extract_marker(string $path, string $pattern): ?string
{
    $contents = read_text($path);
    return preg_match($pattern, $contents, $match) === 1
        ? (string) $match[1]
        : null;
}

/**
 * Return the target version's patch-note section, excluding older releases.
 *
 * @param string $root Repository or isolated fixture root.
 * @param string $version Exact version heading to select.
 * @return ?string Contents below that version heading, or null when absent.
 */
function patch_notes_section(string $root, string $version): ?string
{
    $contents = read_text($root . '/PATCH_NOTES.md');
    $pattern =
        '/^## Version\s+'
        . preg_quote($version, '/')
        . '\s*$\R(.*?)(?=^## Version\s+|\z)/ms';
    return preg_match($pattern, $contents, $match) === 1
        ? (string) $match[1]
        : null;
}

/**
 * Build one normalized consistency result.
 *
 * @param string $label Check name.
 * @param bool $passed Whether the check passed.
 * @param string $detail Observed value or actionable failure detail.
 * @return array{label:string,status:string,detail:string} Normalized result.
 */
function check_result(string $label, bool $passed, string $detail): array
{
    return [
        'label' => $label,
        'status' => $passed ? 'PASS' : 'FAIL',
        'detail' => $detail,
    ];
}

/**
 * Extract the first manual pages through pdftotext when that optional tool is available.
 *
 * Returning null means content extraction is unavailable and callers may use a weaker fallback.
 *
 * @param string $pdfPath Path to the PDF whose first pages should be extracted.
 * @return ?string Extracted text, or null when pdftotext is unavailable or fails.
 */
function extract_pdf_text(string $pdfPath): ?string
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    try {
        $process = @proc_open(
            ['pdftotext', '-f', '1', '-l', '3', $pdfPath, '-'],
            $descriptors,
            $pipes,
            dirname($pdfPath),
        );
    } catch (\Throwable) {
        return null;
    }
    if (!is_resource($process)) {
        return null;
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || $stdout === false || trim($stdout) === '') {
        return null;
    }
    return $stdout;
}

/**
 * Evaluate deterministic release invariants without changing files.
 *
 * @param string $root Repository or isolated fixture root.
 * @param string $version Expected X.Y or X.Y.Z release version.
 * @return list<array{label:string,status:string,detail:string}> Named PASS/FAIL
 *     outcomes with the observed value or actionable failure detail.
 */
function collect_consistency_checks(string $root, string $version): array
{
    $gap = MARKDOWN_MARKER_WORD_GAP;
    $markers = [
        [
            'Runtime CMS_VERSION',
            'app/bootstrap.php',
            "/const\\s+CMS_VERSION\\s*=\\s*['\"]([^'\"]+)['\"]\\s*;/",
        ],
        [
            'README current version',
            'README.md',
            '/\*\*Current' . $gap . 'Version:\*\*(?:' . $gap . ')?([^\r\n]+)/',
        ],
        [
            'Testing guide version',
            'TESTING.md',
            '/This'
                . $gap
                . 'guide'
                . $gap
                . 'applies'
                . $gap
                . 'to'
                . $gap
                . 'PHP'
                . $gap
                . 'Gallery'
                . $gap
                . 'Version'
                . $gap
                . '([0-9]+(?:\.[0-9]+){1,2})\./',
        ],
        [
            'Database document version',
            'DATABASE.md',
            '/as'
                . $gap
                . 'of'
                . $gap
                . 'application'
                . $gap
                . 'version'
                . $gap
                . '([0-9]+(?:\.[0-9]+){1,2})\./',
        ],
        [
            'Architecture version example',
            'ARCHITECTURE.md',
            "/const\\s+CMS_VERSION\\s*=\\s*['\"]([^'\"]+)['\"]\\s*;/",
        ],
        [
            'Manual source version',
            'docs/PHP_Gallery_Manual.tex',
            '/\\\\newcommand\{\\\\version\}\{([^}]+)\}/',
        ],
    ];

    $checks = [];
    foreach ($markers as [$label, $relative, $pattern]) {
        $actual = extract_marker($root . '/' . $relative, $pattern);
        $checks[] = check_result(
            $label,
            $actual === $version,
            $actual === null
                ? 'marker not found'
                : 'found ' . $actual . ', expected ' . $version,
        );
    }

    $metadataPath = $root . '/release-metadata.json';
    $metadata = json_decode(read_text($metadataPath), true);
    $entry = is_array($metadata)
    && isset($metadata[$version])
    && is_array($metadata[$version])
        ? $metadata[$version]
        : null;
    $metadataOkay =
        $entry !== null
        && (string) ($entry['tag'] ?? '') === 'v_' . $version
        && trim((string) ($entry['released_at'] ?? '')) !== ''
        && trim((string) ($entry['released_label'] ?? '')) !== '';
    $checks[] = check_result(
        'Release metadata',
        $metadataOkay,
        $metadataOkay
            ? 'entry and v_' . $version . ' tag are present'
            : 'missing/incomplete release-metadata.json entry',
    );

    $section = patch_notes_section($root, $version);
    $notesOkay =
        $section !== null
        && !str_contains($section, 'RELEASE_NOTES_TODO')
        && !preg_match('/\bTODO\b/i', $section);
    $checks[] = check_result(
        'Patch notes',
        $notesOkay,
        $section === null
            ? 'Version heading is missing'
            : (
                $notesOkay
                    ? 'completed Version ' . $version . ' section found'
                    : 'release-note scaffold/TODO is still present'
            ),
    );

    $manualTex = $root . '/docs/PHP_Gallery_Manual.tex';
    $manualPdf = $root . '/docs/PHP_Gallery_Manual.pdf';
    $pdfText = is_file($manualPdf) ? extract_pdf_text($manualPdf) : null;
    if ($pdfText !== null) {
        $pdfOkay =
            preg_match(
                '/(?:Version|version|Application version:)\s*'
                    . preg_quote($version, '/')
                    . '\b/',
                $pdfText,
            ) === 1;
        $pdfDetail = $pdfOkay
            ? 'PDF text contains release version ' . $version
            : 'PDF text does not contain release version '
            . $version
            . '; rebuild the manual';
    } else {
        $pdfOkay =
            is_file($manualPdf)
            && filemtime($manualPdf) !== false
            && filemtime($manualTex) !== false
            && filemtime($manualPdf) >= filemtime($manualTex);
        $pdfDetail = $pdfOkay
            ? 'pdftotext unavailable; PDF timestamp fallback is current'
            : 'rebuild docs/PHP_Gallery_Manual.pdf after the final LaTeX edit';
    }
    $checks[] = check_result('Manual PDF freshness', $pdfOkay, $pdfDetail);

    $manifestPath = $root . '/app/core-manifest.json';
    $manifest = is_file($manifestPath)
        ? json_decode(read_text($manifestPath), true)
        : null;
    $manifestVersion = is_array($manifest)
        ? (string) ($manifest['version'] ?? '')
        : '';
    $checks[] = check_result(
        'Core manifest version',
        $manifestVersion === $version,
        $manifestVersion === ''
            ? 'manifest version missing'
            : 'found ' . $manifestVersion . ', expected ' . $version,
    );

    return $checks;
}
