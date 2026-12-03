<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: scripts/generate_manifest.php
 * Module Type: CLI Utility
 *
 * Purpose:
 *   Provides a command-line maintenance utility for installation, migration, deployment, or administration.
 *
 * Responsibilities:
 *   - Run from command line or deployment workflow
 *   - Reuse project bootstrap code when needed
 *   - Report failures clearly to the operator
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
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-05-04
 */

declare(strict_types=1);

require_once __DIR__ . '/cli_guard.php';
gallery_require_cli_sapi();

require_once dirname(__DIR__) . '/app/release_file_policy.php';

/**
 * Generate the core integrity manifest for a PHP Gallery release.
 *
 * Run this script from the project root or from the scripts directory:
 * php scripts/generate_manifest.php
 * php scripts/generate_manifest.php --version=0.46
 */

/**
 * Return the project root directory.
 *
 * @return string Text result for the caller.
 */
function manifest_root_path(): string
{
    $requestedRoot = manifest_option_value('--root');
    $root = realpath($requestedRoot ?? dirname(__DIR__));
    if ($root === false || !is_dir($root)) {
        fwrite(STDERR, "Manifest project root is unavailable.\n");
        exit(1);
    }
    return $root;
}

/**
 * Return true when a command-line flag was provided.
 *
 * @param string $flag Flag value.
 * @return bool True when the condition matches.
 */
function manifest_has_flag(string $flag): bool
{
    global $argv;

    foreach ($argv as $argument) {
        if ($argument === $flag) {
            return true;
        }
    }

    return false;
}

/**
 * Return a command-line option value or null when the option was not provided.
 *
 * @param string $name Name value.
 * @return ?string Text result for the caller.
 */
function manifest_option_value(string $name): ?string
{
    global $argv;

    // $prefix stores an intermediate value used by the surrounding gallery workflow.
    $prefix = $name . '=';
    foreach ($argv as $argument) {
        if (str_starts_with($argument, $prefix)) {
            return substr($argument, strlen($prefix));
        }
    }

    return null;
}

/**
 * Return the current CMS version from app/bootstrap.php.
 *
 * @param string $rootPath Root path filesystem path.
 * @return string Text result for the caller.
 */
function manifest_detect_version(string $rootPath): string
{
    // $bootstrapPath stores an intermediate value used by the surrounding gallery workflow.
    $bootstrapPath = $rootPath . '/app/bootstrap.php';
    if (!is_file($bootstrapPath)) {
        return '';
    }

    // $bootstrap stores an intermediate value used by the surrounding gallery workflow.
    $bootstrap = file_get_contents($bootstrapPath);
    if ($bootstrap === false) {
        return '';
    }

    if (
        preg_match(
            "/const\s+CMS_VERSION\s*=\s*['\"]([^'\"]+)['\"]\s*;/i",
            $bootstrap,
            $match,
        ) === 1
    ) {
        return (string) $match[1];
    }

    return '';
}

/**
 * Return paths that are part of the immutable release surface.
 *
 * @return list<string> Immutable production roots relative to the repository.
 */
function manifest_allowed_roots(): array
{
    return [
        'app',
        'database',
        'public',
        'scripts',
    ];
}

/**
 * Return root-level files that are part of the immutable release surface.
 *
 * @return array<string,bool> Approved root-relative filenames mapped to true membership flags.
 */
function manifest_allowed_root_files(): array
{
    return [
        '.htaccess' => true,
        'index.php' => true,
        'install.php' => true,
        'reset.php' => true,
        'setup-gallery.php' => true,
        'config.example.php' => true,
        'README.md' => true,
        'PATCH_NOTES.md' => true,
        'ARCHITECTURE.md' => true,
    ];
}

/**
 * Return file extensions that are part of the immutable release surface.
 *
 * @return array<string,bool> Allowed extensions mapped to true membership flags.
 */
function manifest_allowed_extensions(): array
{
    return [
        'php' => true,
        'js' => true,
        'css' => true,
        'svg' => true,
        'md' => true,
        'bat' => true,
        'ps1' => true,
        'sh' => true,
        'json' => true,
        'htaccess' => true,
    ];
}

/**
 * Return paths that should never be written into the manifest.
 *
 * @return list<string> PCRE patterns that exclude mutable, generated, local, or VCS files.
 */
function manifest_ignored_patterns(): array
{
    return [
        '#^app/core-manifest\.json$#',
        '#^cache/#',
        '#^data/#',
        '#^galleries/#',
        '#^custom_css/#',
        '#^config\.php$#',
        '#^app/bootstrap/config\.php$#',
        '#^\.git/#',
        '#^\.idea/#',
        '#^\.vscode/#',
        '#^public/assets/custom\.css$#',
        '#(^|/)\.DS_Store$#',
        '#(^|/)Thumbs\.db$#',
        '#(^|/)error_log$#',
    ];
}

/**
 * Return true when a relative path should be ignored by the manifest generator.
 *
 * @param string $relativePath Candidate project-relative path.
 * @return bool True when the condition matches.
 */
function manifest_is_ignored_path(string $relativePath): bool
{
    // $normalizedPath stores an intermediate value used by the surrounding gallery workflow.
    $normalizedPath = str_replace('\\', '/', ltrim($relativePath, '/'));
    foreach (manifest_ignored_patterns() as $pattern) {
        if (preg_match($pattern, $normalizedPath) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * Return true when a path is part of the immutable release surface.
 *
 * @param string $relativePath Relative path filesystem path.
 * @param ?array<string,bool> $approvedProductionSet Optional positive membership set from the static inventory.
 * @return bool True when the condition matches.
 */
function manifest_is_core_like_path(
    string $relativePath,
    ?array $approvedProductionSet = null,
): bool {
    // $normalizedPath stores an intermediate value used by the surrounding gallery workflow.
    $normalizedPath = str_replace('\\', '/', ltrim($relativePath, '/'));
    if ($normalizedPath === '') {
        return false;
    }

    $approvedProductionSet ??= array_fill_keys(
        \Gallery\Core\release_file_policy_paths(manifest_root_path()),
        true,
    );
    return (
        isset($approvedProductionSet[$normalizedPath])
            && \Gallery\Core\release_file_policy_is_integrity_path(
                $normalizedPath,
            )
    );
}

/**
 * Return a sorted list of files that should be written into the manifest.
 *
 * @param string $rootPath Root path filesystem path.
 * @return list<string> Sorted production files covered by normalized integrity hashes.
 */
function manifest_discover_files(string $rootPath): array
{
    // $files stores an intermediate value used by the surrounding gallery workflow.
    $files = [];
    $productionPaths = \Gallery\Core\release_file_policy_paths($rootPath);
    $approvedProductionSet = array_fill_keys($productionPaths, true);
    foreach ($productionPaths as $relativePath) {
        if (!manifest_is_core_like_path(
            $relativePath,
            $approvedProductionSet,
        )) {
            continue;
        }

        $files[] = $relativePath;
    }

    sort($files, SORT_STRING);
    return $files;
}

/**
 * Calculate the same normalized hash that the runtime integrity checker uses.
 *
 * @param string $absolutePath Absolute path filesystem path.
 * @return string Text result for the caller.
 */
function manifest_hash_file(string $absolutePath): string
{
    // A manifest digest must come from complete checkout bytes, never a truncated
    // transport/API representation (notably for files larger than 1 MiB).
    clearstatcache(true, $absolutePath);
    $before = @stat($absolutePath);
    if (
        !is_array($before)
        || !is_file($absolutePath)
        || !is_readable($absolutePath)
    ) {
        throw new RuntimeException('Manifest input is missing or unreadable: '
            . $absolutePath);
    }
    $contents = @file_get_contents($absolutePath);
    clearstatcache(true, $absolutePath);
    $after = @stat($absolutePath);
    if (
        !is_string($contents)
        || !is_array($after)
        || strlen($contents) !== (int) $before['size']
        || (int) $before['size'] !== (int) $after['size']
        || (int) $before['mtime'] !== (int) $after['mtime']
        || (int) $before['ino'] !== (int) $after['ino']
    ) {
        throw new RuntimeException('Manifest input changed or was not read completely: '
            . $absolutePath);
    }

    if (str_starts_with($contents, "\xEF\xBB\xBF")) {
        // $contents stores an intermediate value used by the surrounding gallery workflow.
        $contents = substr($contents, 3);
    }

    // $contents stores an intermediate value used by the surrounding gallery workflow.
    $contents = str_replace(["\r\n", "\r"], "\n", $contents);
    return 'sha256:' . hash('sha256', $contents);
}

/**
 * Print CLI usage information.
 *
 * @return void Writes supported options to standard output.
 */
function manifest_print_usage(): void
{
    echo
        "Usage: php scripts/generate_manifest.php [--root=PATH] [--version=0.46] [--check]\n";
    echo "\n";
    echo "Options:\n";
    echo
        "  --version=VERSION  Override the version detected from app/bootstrap.php.\n";
    echo
        "  --root=PATH        Read/write manifests under another project root.\n";
    echo
        "  --check            Exit with code 1 if the generated manifest differs.\n";
    echo
        "  SOURCE_DATE_EPOCH  Optional bounded Unix epoch for a reproducible generated_at timestamp.\n";
}

/**
 * Return the manifest timestamp from a bounded reproducible build epoch or the current clock.
 *
 * @return string UTC ISO 8601 timestamp for manifest generation.
 */
function manifest_generation_timestamp(): string
{
    $epoch = getenv('SOURCE_DATE_EPOCH');
    if ($epoch === false || $epoch === '') {
        return gmdate('c');
    }
    if (
        preg_match('/^(0|[1-9][0-9]{0,11})$/D', $epoch) !== 1
        || (int) $epoch > 253402300799
    ) {
        throw new InvalidArgumentException(
            'SOURCE_DATE_EPOCH must be a nonnegative Unix timestamp before year 10000.',
        );
    }

    return gmdate('c', (int) $epoch);
}

if (manifest_has_flag('--help') || manifest_has_flag('-h')) {
    manifest_print_usage();
    exit(0);
}

// $rootPath stores an intermediate value used by the surrounding gallery workflow.
$rootPath = manifest_root_path();
// $version stores an intermediate value used by the surrounding gallery workflow.
$version = manifest_option_value('--version') ?? manifest_detect_version(
    $rootPath,
);
if ($version === '') {
    fwrite(STDERR, "Unable to detect CMS version. Use --version=VERSION.\n");
    exit(1);
}

// $files stores an intermediate value used by the surrounding gallery workflow.
$files = manifest_discover_files($rootPath);
// $manifest stores an intermediate value used by the surrounding gallery workflow.
$manifest = [
    'version' => $version,
    'generated_at' => manifest_generation_timestamp(),
    'algorithm' => 'sha256',
    'hash_mode' => 'normalized-text-sha256',
    'files' => [],
];

foreach ($files as $relativePath) {
    $manifest['files'][$relativePath] = manifest_hash_file(
        $rootPath . '/' . $relativePath,
    );
}

// $outputPath stores an intermediate value used by the surrounding gallery workflow.
$outputPath = $rootPath . '/app/core-manifest.json';
// $output stores an intermediate value used by the surrounding gallery workflow.
$output =
    json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
if ($output === false) {
    fwrite(STDERR, "Unable to encode manifest JSON.\n");
    exit(1);
}

// Compare substantive inputs in both modes. A reproducible candidate must keep
// its existing generated_at when every version/hash/membership input is unchanged.
$currentJson = is_file($outputPath) && !is_link($outputPath)
    ? file_get_contents($outputPath)
    : false;
$currentManifest = is_string($currentJson)
    ? json_decode($currentJson, true)
    : null;
$currentComparable = is_array($currentManifest)
    ? [
        'version' => (string) ($currentManifest['version'] ?? ''),
        'algorithm' => (string) ($currentManifest['algorithm'] ?? ''),
        'hash_mode' => (string) ($currentManifest['hash_mode'] ?? ''),
        'files' => $currentManifest['files'] ?? [],
    ] : null;
$generatedComparable = [
    'version' => $manifest['version'],
    'algorithm' => $manifest['algorithm'],
    'hash_mode' => $manifest['hash_mode'],
    'files' => $manifest['files'],
];

if (manifest_has_flag('--check')) {
    if (!is_array($currentManifest)) {
        fwrite(
            STDERR,
            "Manifest is missing or invalid. Run php scripts/prepare_candidate.php.\n",
        );
        exit(1);
    }
    if ($currentComparable !== $generatedComparable) {
        // Report actionable membership/hash differences without dumping entire manifests.
        // This remains a read-only check; release preparation owns regeneration.
        $actualFiles = is_array($currentComparable['files'])
            ? $currentComparable['files']
            : [];
        $expectedFiles = $generatedComparable['files'];
        $missing = array_keys(array_diff_key($expectedFiles, $actualFiles));
        $extra = array_keys(array_diff_key($actualFiles, $expectedFiles));
        $changed = [];
        foreach ($expectedFiles as $file => $hash) {
            if (
                array_key_exists($file, $actualFiles)
                && $actualFiles[$file] !== $hash
            ) {
                $changed[] = $file;
            }
        }
        foreach ([
            'missing' => $missing,
            'extra' => $extra,
            'changed' => $changed,
        ] as $label => $paths) {
            if ($paths !== []) {
                fwrite(
                    STDERR,
                    "Manifest {$label} paths ("
                        . count($paths)
                        . '): '
                        . implode(', ', array_slice($paths, 0, 16))
                        . (count($paths) > 16 ? ', ...' : '')
                        . "\n",
                );
            }
        }
        if ($currentComparable['version'] !== $generatedComparable['version']) {
            fwrite(
                STDERR,
                'Manifest version mismatch: expected '
                    . $generatedComparable['version']
                    . "\n",
            );
        }
        fwrite(
            STDERR,
            "Manifest is not current. Run php scripts/prepare_candidate.php.\n",
        );
        exit(1);
    }

    echo 'Manifest is current: ' . count($manifest['files']) . " files.\n";
    exit(0);
}

if ($currentComparable === $generatedComparable) {
    echo "Manifest already current; preserving generated_at (no write).\n";
    exit(0);
}
if (is_link($outputPath)) {
    fwrite(STDERR, "Refusing to overwrite a manifest symlink.\n");
    exit(1);
}

if (file_put_contents($outputPath, $output, LOCK_EX) === false) {
    fwrite(STDERR, "Unable to write manifest: $outputPath\n");
    exit(1);
}

echo
    "Manifest generated for version $version: "
        . count($manifest['files'])
        . " files.\n";
