<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/generate_source_debt_baseline.php
 * Module Type: Read-only Source Debt Audit CLI
 * Purpose: Compare current source-contract reports with the immutable zero-only policy.
 * Responsibilities:
 *   - Validate complete reports and the frozen v2 evidence before evaluation
 *   - Preserve the historical command name as an explicit read-only check
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file)
 */
declare(strict_types=1);

require_once __DIR__ . '/cli_guard.php';
gallery_require_cli_sapi();
require_once __DIR__ . '/source_contracts/debt_ratchet.php';

try {
    $options = PhpGallery\SourceDebt\check_mode_options($argv);
    if ($options['help']) {
        echo "Usage: php scripts/generate_source_debt_baseline.php --check\n";
        echo "Read-only complete source-contract audit; any reliable finding fails.\n";
        exit(0);
    }

    require_once __DIR__ . '/check_source_documentation.php';
    require_once __DIR__ . '/check_policy_constants.php';
    $root = dirname(__DIR__);
    $path = __DIR__ . '/source_contract_debt_baseline.json';
    $baseline = json_decode(
        (string) file_get_contents($path),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    if (!is_array($baseline)) {
        throw new RuntimeException('Baseline must contain a JSON object.');
    }
    PhpGallery\SourceDebt\validate_baseline($baseline);
    $reports = [
        'documentation' => PhpGallery\SourceContracts\documentation_report($root),
        'policy' => PhpGallery\SourceContracts\policy_report($root),
    ];
    $evaluation = PhpGallery\SourceDebt\evaluate($baseline, $reports);
    echo json_encode(
        $evaluation,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ), "\n";
    exit($evaluation['status'] === 'PASS' ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Source debt check BLOCKED: ' . $error->getMessage() . "\n");
    exit(2);
}
