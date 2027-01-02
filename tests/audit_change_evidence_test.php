<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/audit_change_evidence_test.php
 * Module Type: Regression Test
 * Purpose: Prove that the local qualification name/status parser fails closed.
 * Responsibilities:
 *   - Validate NUL-separated changed-path records, including renames and bad data
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/audit_source_evidence.php';

use function PhpGallery\Audit\parse_git_name_status_z;

$parserCases = [
    [
        'single M',
        "M\0docs/PHP_Gallery_Manual.tex\0",
        [['status' => 'M', 'path' => 'docs/PHP_Gallery_Manual.tex']],
    ],
    [
        'tab and newline path',
        "M\0docs/odd\tname\n.tex\0",
        [['status' => 'M', 'path' => "docs/odd\tname\n.tex"]],
    ],
    [
        'rename with source and destination',
        "R100\0docs/old.tex\0docs/new.tex\0",
        [['status' => 'R100', 'path' => 'docs/new.tex']],
    ],
    [
        'copy with source and destination',
        "C90\0docs/old.tex\0docs/new.tex\0",
        [['status' => 'C90', 'path' => 'docs/new.tex']],
    ],
    ['empty', '', []],
    ['unterminated', 'M' . "\0" . 'docs/PHP_Gallery_Manual.tex', null],
    ['incomplete rename', "R100\0docs/old.tex\0", null],
    ['invalid status', "not-a-status\0docs/file\0", null],
    ['empty path', "M\0\0", null],
    ['traversal', "M\0../docs/file\0", null],
    ['absolute path', "M\0/var/tmp/file\0", null],
    ['extra field', "M\0docs/file\0surplus\0", null],
    ['overlong', str_repeat('x', 1048577), null],
];
foreach ($parserCases as [$label, $raw, $expected]) {
    if (parse_git_name_status_z($raw) !== $expected) {
        throw new RuntimeException('Git diff NUL-parser disagreement: '
            . $label);
    }
}

echo 'PASS audit Git name/status parser: ' . count($parserCases) . " vectors\n";
