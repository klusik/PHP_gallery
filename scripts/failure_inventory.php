<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/failure_inventory.php
 * Module Type: Diagnostic CLI
 * Purpose: Produce a single inventory from explicitly selected local and hosted evidence.
 * Responsibilities: Read saved reports and write a compact summary and versioned JSON.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once __DIR__ . '/cli_guard.php';
gallery_require_cli_sapi();
require_once __DIR__ . '/audit_lib.php';
require_once __DIR__ . '/audit_local_progress.php';
require_once __DIR__ . '/audit_failure_inventory.php';

use function PhpGallery\Audit\failure_inventory_compare;
use function PhpGallery\Audit\failure_inventory_read;
use function PhpGallery\Audit\failure_inventory_summary;

if (($argv[1] ?? null) === '--compare') {
    try {
        if ($argc !== 4) {
            throw new InvalidArgumentException('Use --compare BEFORE.json AFTER.json.');
        }
        $inventories = [];
        foreach (array_slice($argv, 2) as $path) {
            $bytes = is_file($path) ? @file_get_contents($path) : false;
            $inventory = is_string($bytes) ? json_decode($bytes, true, flags: JSON_THROW_ON_ERROR) : null;
            if (($inventory['schema_version'] ?? null) !== 1 || !is_array($inventory['occurrences'] ?? null)) {
                throw new InvalidArgumentException('Select two readable failure inventories.');
            }
            $inventories[] = $inventory['occurrences'];
        }
        $comparison = failure_inventory_compare(...$inventories);
        fwrite(STDOUT, json_encode(array_map('count', $comparison), JSON_THROW_ON_ERROR) . "\n");
        exit(0);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'BLOCKED ' . PhpGallery\Audit\failure_inventory_redact($exception->getMessage()) . "\n");
        exit(2);
    }
}
if ($argc < 3 || !is_dir($argv[1])) {
    fwrite(STDERR, "Usage: php scripts/failure_inventory.php OUTPUT_DIRECTORY REPORT.json [REPORT.json ...]\n");
    exit(2);
}
try {
    $rows = [];
    foreach (array_slice($argv, 2) as $path) {
        $rows = array_merge($rows, failure_inventory_read($path, dirname(__DIR__)));
    }
    $target = $argv[1] . '/failure-inventory.json';
    $bytes = json_encode(
        ['schema_version' => 1, 'diagnostic_only' => true, 'occurrences' => $rows],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
    ) . "\n";
    // Create exclusively so a mistyped destination cannot overwrite retained evidence.
    $output = @fopen($target, 'xb');
    if ($output === false) {
        throw new RuntimeException('Unable to create failure-inventory.json. Select a new output directory.');
    }
    try {
        if (fwrite($output, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Inventory output is incomplete.');
        }
    } finally {
        fclose($output);
    }
    fwrite(STDOUT, failure_inventory_summary($rows));
} catch (Throwable $exception) {
    fwrite(STDERR, 'BLOCKED ' . PhpGallery\Audit\failure_inventory_redact($exception->getMessage()) . "\n");
    exit(2);
}
