<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/prepare_candidate.php
 * Module Type: Development Preparation CLI
 * Purpose: Prepare or read-only validate generated artifacts for a source candidate.
 * Responsibilities:
 *   - Verify the checked-in translation fallbacks before generating artifacts
 *   - Compile the reviewed runtime module dependency plan first
 *   - Refresh Git-index-based production membership after authored file changes
 *   - Hash the complete final checkout only after all other generators finish
 *   - Preserve atomic source commits and leave Git, CI, releases, and merges to their owners
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once __DIR__ . '/cli_guard.php';
gallery_require_cli_sapi();

/**
 * Execute one canonical generator with inherited CLI output and a fixed argument set.
 *
 * @param string $relativeScript Repository script filename.
 * @param bool $check Whether to perform its strictly read-only freshness check.
 * @return int Child process exit code, or a failure code if execution was unavailable.
 */
function candidate_run_generator(string $relativeScript, bool $check): int
{
    $command = [PHP_BINARY, __DIR__ . '/' . $relativeScript];
    if ($check) {
        $command[] = '--check';
    }
    $process = proc_open(
        $command,
        [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes,
        dirname(__DIR__),
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start canonical generator: '
            . $relativeScript);
    }
    $result = proc_close($process);
    return $result >= 0 ? $result : 1;
}

$args = array_slice($argv, 1);
if ($args === ['--help'] || $args === ['-h']) {
    echo "Usage: php scripts/prepare_candidate.php [--check|--check-source]\n";
    echo
        "Stage new files before preparing; inventory membership follows the Git index.\n";
    echo
        "--check performs all canonical freshness checks without writing files.\n"
        . "--check-source verifies translation mirrors and runtime module plans before hosted preparation.\n";
    exit(0);
}
if ($args !== [] && $args !== ['--check'] && $args !== ['--check-source']) {
    fwrite(STDERR, "Usage: php scripts/prepare_candidate.php [--check|--check-source]\n");
    exit(2);
}

$sourceOnly = $args === ['--check-source'];
$check = $args !== [];
$steps = [
    'generate_translation_fallbacks.php' => 'Checked-in PHP translation fallbacks',
    'generate_runtime_modules.php' => 'Reviewed runtime module dependencies and routes',
    'generate_production_files.php' => 'Git-index production and source-review inventory',
    'generate_manifest.php' => 'Final complete-byte integrity manifest',
];

if ($sourceOnly) {
    // Leaf edits can change the final manifest's file hashes. The hosted
    // preparation owner generates and independently checks that exact manifest.
    unset($steps['generate_production_files.php'], $steps['generate_manifest.php']);
}

echo
    'Candidate '
        . ($check ? 'verification' : 'preparation')
        . " (no Git commits, merges, or release publication)\n";
foreach ($steps as $script => $label) {
    echo '[STEP] ' . $label . "\n";
    // The fallback mirrors belong to the source commit. The protected
    // publisher can replace only the generated runtime and integrity files.
    $translationFallbacks = $script === 'generate_translation_fallbacks.php';
    try {
        $status = candidate_run_generator($script, $check || $translationFallbacks);
    } catch (Throwable $exception) {
        fwrite(
            STDERR,
            '[BLOCKED] ' . $script . ': ' . $exception->getMessage() . "\n",
        );
        exit(1);
    }
    if ($status !== 0) {
        if ($translationFallbacks) {
            exit($status);
        }
        fwrite(
            STDERR,
            '[FAIL] '
                . $script
                . ' exited with '
                . $status
                . '. '
                . (
                    $check
                        ? 'Run php scripts/prepare_candidate.php after the final edit.'
                        : 'Fix the generator input, then repeat php scripts/prepare_candidate.php.'
                )
                . "\n",
        );
        exit($status);
    }
}
echo
    match (true) {
        $sourceOnly => "Candidate translation mirrors and runtime module plans are current.\n",
        $check => "Candidate generated artifacts are current.\n",
        default => "Candidate artifacts prepared. Commit only changed generated files, then qualify the exact commit.\n",
    };
