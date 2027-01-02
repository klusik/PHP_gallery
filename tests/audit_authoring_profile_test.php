<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/audit_authoring_profile_test.php
 * Module Type: Regression Test
 * Purpose: Exercise the authoring audit against an owned, disposable Git checkout.
 * Responsibilities:
 *   - Verify working-tree and immutable-base coverage through the actual profile
 *   - Prove local diagnostics agree with unchanged source owners
 *   - Preserve source and index bytes across passing, failing and blocked runs
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/audit_lib.php';
require_once dirname(__DIR__) . '/scripts/source_contracts/inventory.php';

use function PhpGallery\Audit\resolve_executable;
use function PhpGallery\Audit\run_process;
use function PhpGallery\SourceContracts\inventory;

$started = microtime(true);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$git = resolve_executable('PHP_GALLERY_GIT', ['git']);
$assert($git !== null, 'The disposable authoring fixture requires Git.');
$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/gallery-authoring-' . bin2hex(random_bytes(8));
$assert(mkdir($fixture, 0700), 'Unable to create the owned authoring fixture.');
$previousEnvironment = [];
/** Set fixture-only child environment overrides and remember their original values. */
$setEnvironment = static function (
    string $name,
    ?string $value,
) use (&$previousEnvironment): void {
    if (!array_key_exists($name, $previousEnvironment)) {
        $previousEnvironment[$name] = getenv($name);
    }
    putenv($value === null ? $name : $name . '=' . $value);
};
$runGit = static function (array $arguments) use ($git, $fixture, $assert): string {
    $result = run_process([$git, '--no-optional-locks', ...$arguments], $fixture);
    $assert(
        $result['exit_code'] === 0 && !$result['timed_out'],
        'Disposable Git command failed (' . implode(' ', $arguments) . '): '
            . $result['stderr'],
    );
    return $result['stdout'];
};
$write = static function (string $path, string $contents) use ($fixture, $assert): void {
    $destination = $fixture . '/' . $path;
    $directory = dirname($destination);
    if (!is_dir($directory)) {
        $assert(mkdir($directory, 0700, true), 'Unable to create ' . $path);
    }
    $assert(
        file_put_contents($destination, $contents) === strlen($contents),
        'Incomplete fixture write: ' . $path,
    );
};
/** Build the native leading comment required for each fixture source format. */
$writeSource = static function (string $path, string $body) use ($write): void {
    $headers = [
        'Project: PHP Gallery',
        'Repository: https://github.com/klusik/PHP_gallery',
        'File: ' . $path,
        'Module Type: Disposable Fixture',
        'Purpose: Provide a checked source for the authoring audit.',
        'Responsibilities: Exercise working-tree source contract verification.',
        'Author: Rudolf Klusal',
        'License: MIT License (see LICENSE file in repository)',
    ];
    $comment = "/**\n * " . implode("\n * ", $headers) . "\n */\n";
    $contents = match (pathinfo($path, PATHINFO_EXTENSION)) {
        'php' => "<?php\n" . $comment . "declare(strict_types=1);\n\n" . $body . "\n",
        'py' => '# ' . implode("\n# ", $headers) . "\n\n" . $body . "\n",
        default => $comment . "\n" . $body . "\n",
    };
    $write($path, $contents);
};
/** Capture the index and authored bytes independently of the audit reporter. */
$observe = static function () use ($fixture, $runGit): array {
    $untracked = $runGit(['ls-files', '--others', '--exclude-standard', '-z']);
    $paths = explode("\0", rtrim($untracked, "\0"));
    $hashes = [];
    foreach ($paths as $path) {
        if ($path !== '') {
            $hashes[$path] = hash_file('sha256', $fixture . '/' . $path);
        }
    }
    return [
        'head' => $runGit(['rev-parse', 'HEAD']),
        'index' => hash_file('sha256', $fixture . '/.git/index'),
        'patch' => $runGit([
            '-c',
            'diff.autoRefreshIndex=false',
            'diff',
            '--no-ext-diff',
            '--binary',
            'HEAD',
            '--',
        ]),
        'untracked' => $hashes,
    ];
};
$readJson = static function (string $path) use ($fixture, $assert): array {
    $absolute = $fixture . '/' . $path;
    $assert(is_file($absolute), 'Expected audit evidence is absent: ' . $path);
    return json_decode(
        (string) file_get_contents($absolute),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
};
/** Run an actual central audit command and inspect its independent evidence. */
$audit = static function (
    string $case,
    array $arguments,
    int $expectedExit,
) use ($fixture, $assert, $observe, $readJson): array {
    $reportPath = 'cache/' . $case . '.json';
    $before = $observe();
    $result = run_process([
        PHP_BINARY,
        'scripts/audit.php',
        ...$arguments,
        '--report=cache/' . $case . '.md',
        '--json=' . $reportPath,
    ], $fixture);
    $assert(
        $result['exit_code'] === $expectedExit && !$result['timed_out'],
        'Unexpected audit exit for ' . $case . ":\n" . $result['stdout']
            . $result['stderr'],
    );
    $after = $observe();
    $changed = array_keys(array_filter(
        $before,
        static fn(string $key): bool => $before[$key] !== $after[$key],
        ARRAY_FILTER_USE_KEY,
    ));
    $assert($changed === [], 'Audit changed ' . implode(', ', $changed) . ' in ' . $case);
    $report = $readJson($reportPath);
    $assert(
        $report['status'] === [0 => 'PASS', 1 => 'FAIL', 2 => 'BLOCKED'][$expectedExit],
        'Audit status disagrees with its exit code: ' . $case,
    );
    return $report;
};
$expectFinding = static function (
    array $findings,
    string $path,
    string $rule,
) use ($assert): void {
    $assert(
        array_filter(
            $findings,
            static fn(array $finding): bool => $finding['path'] === $path
                && $finding['rule'] === $rule,
        ) !== [],
        'Missing expected finding ' . $rule . ' for ' . $path,
    );
};

try {
    // Isolate Git metadata, config and hook discovery before writing any fixture history.
    foreach (explode("\n", trim($runGit(['rev-parse', '--local-env-vars']))) as $name) {
        $setEnvironment(trim($name), null);
    }
    $setEnvironment('GIT_CONFIG_GLOBAL', $fixture . '/cache/no-global-git-config');
    $setEnvironment('GIT_CONFIG_SYSTEM', $fixture . '/cache/no-system-git-config');
    $setEnvironment('PHP_GALLERY_AUDIT_WORKERS', '1');
    $setEnvironment('PHP_GALLERY_SOURCE_BASE', null);
    $runGit(['init', '--initial-branch=fixture', '--template=']);
    $assert(
        trim($runGit(['rev-parse', '--show-toplevel'])) === str_replace(
            '\\',
            '/',
            (string) realpath($fixture),
        ),
        'Git fixture must be the actual root before any Git writes.',
    );
    $runGit(['config', 'user.name', 'Authoring Fixture']);
    $runGit(['config', 'user.email', 'fixture@example.invalid']);
    $runGit(['config', 'core.autocrlf', 'false']);
    $write('.gitignore', "/cache/\n");

    // Keep the copied tools and CI policy inputs unmodified and in their actual paths.
    foreach (array_keys(inventory($root, ['json'])['files']) as $path) {
        if (str_starts_with($path, 'scripts/') || str_starts_with($path, '.github/workflows/')) {
            $write($path, (string) file_get_contents($root . '/' . $path));
        }
    }
    foreach ([
        '.github/scripts/full-ci-logical-proof.mjs',
        '.github/scripts/patch_notes_ai.php',
        '.github/scripts/provision_tinytex.sh',
        '.github/texlive-lock.json',
        '.github/texlive-packages.txt',
        'tests/gallery_workflow_browser_test.php',
        'tests/gallery_workflow_ci_trigger_policy_test.php',
        'tests/public_widget_persistence_browser_test.php',
        'tests/support/gallery_workflow_safety.php',
        'tests/support/php_source.php',
        'winapp/constraints.txt',
        'winapp/requirements-core.txt',
    ] as $path) {
        $write($path, (string) file_get_contents($root . '/' . $path));
    }

    $committedPath = 'app/models/authoring_count.php';
    $returnPath = 'app/services/staged_count.php';
    $policyPath = 'app/services/preview_policy.php';
    $untrackedPath = 'app/services/Pending source.php';
    $deletedPath = 'app/services/deleted.php';
    $moveBefore = 'app/services/move_from.php';
    $moveAfter = 'app/services/move_to.php';
    $consumerPath = 'app/views/authoring_consumer.php';
    $shapePath = 'public/assets/authoring-lookup.js';
    $syntaxPath = 'public/assets/authoring-syntax.mjs';
    $pythonPath = 'winapp/authoring_count.py';
    $phpBody = <<<'PHP'
/**
 * Count the selected fixture records.
 * @param int $count Number of already selected records.
 * @return int Prepared count.
 */
function authoring_count(int $count): int
{
    return $count;
}
PHP;
    $modelBody = "namespace Gallery\\Models;\n\n" . $phpBody;
    $movedBody = str_replace('authoring_count', 'authoring_relocated', $phpBody);
    $jsBody = <<<'JS'
/**
 * Read the display label from a prepared row.
 * @param {{label: string}} row Record holding the prepared label.
 * @returns {string} Display label from the supplied row.
 */
export function authoringLabel(row) {
    return row.label;
}
JS;
    $pythonBody = <<<'PYTHON'
def selected_count(count: int) -> int:
    """Read the selected count from the prepared input.

    Args:
        count (int): Selected record count.
    Returns:
        int: The supplied count.
    """
    return count
PYTHON;
    $policyBody = <<<'PHP'
/**
 * Limit the preview fixture to four active items.
 * Type: int. Units: preview items. Scope: one fixture preview.
 * Consumers: fixture authoring policy check.
 * Rationale: exercise an ordinary runtime limit with all required fields.
 */
const AUTHORING_PREVIEW_LIMIT = 4;
PHP;

    $writeSource($committedPath, $modelBody);
    $writeSource($deletedPath, '// Retired fixture path.');
    $writeSource($moveBefore, $movedBody);
    $writeSource($shapePath, $jsBody);
    // The view is unchanged in the negative batch. MVC must still find its dependency.
    $writeSource($consumerPath, 'use function Gallery\Models\authoring_count;');
    $runGit(['add', '--all']);
    $runGit(['commit', '-qm', 'Fixture comparison base']);
    $base = trim($runGit(['rev-parse', 'HEAD']));
    $main = trim($runGit([
        'commit-tree',
        $base . '^{tree}',
        '-p',
        $base,
        '-m',
        'Observed main advanced independently',
    ]));
    $runGit(['update-ref', 'refs/remotes/origin/main', $main]);

    $missingParameter = strtr($modelBody, [
        'int $count): int' => 'int $count, bool $includePending = false): int',
        'return $count;' => 'return $count + (int) $includePending;',
    ]);
    $writeSource($committedPath, $missingParameter);
    $runGit(['commit', '-qam', 'Fixture branch commit with incomplete contract']);
    $head = trim($runGit(['rev-parse', 'HEAD']));
    $setEnvironment('PHP_GALLERY_SOURCE_BASE', $base);
    $basic = $audit('hosted-basic-owner', ['--profile=basic', '--changed'], 1);
    $expectFinding(
        $readJson($basic['report_files']['run_directory'] . '/source-documentation-changed.json')['findings'],
        $committedPath,
        'parameter.missing:includePending',
    );
    $setEnvironment('PHP_GALLERY_SOURCE_BASE', null);

    $returnBody = str_replace('authoring_count', 'staged_count', $phpBody);
    $writeSource($returnPath, str_replace(
        "\n * @return int Prepared count.",
        '',
        $returnBody,
    ));
    $writeSource($policyPath, str_replace(
        "\n * Rationale: exercise an ordinary runtime limit with all required fields.",
        '',
        $policyBody,
    ));
    $runGit(['mv', $moveBefore, $moveAfter]);
    $writeSource($moveAfter, $movedBody);
    $runGit(['add', '--', $returnPath, $policyPath, $moveAfter]);
    $assert(unlink($fixture . '/' . $deletedPath), 'Unable to remove the obsolete fixture.');
    $writeSource($shapePath, str_replace('{{label: string}}', '{Object}', $jsBody));
    $writeSource($syntaxPath, 'export const syntaxFixture = ;');
    $write($untrackedPath, "<?php\nfunction untracked_count(): int { return 0; }\n");
    $writeSource($pythonPath, "from __future__ import annotations\n\n" . $pythonBody);

    $authoring = ['--profile=authoring'];
    $failed = $audit('negative-batch', $authoring, 1);
    $assert(
        $failed['profile'] === 'authoring'
            && $failed['source']['head_sha'] === $head
            && $failed['source']['comparison_base'] === $base
            && $failed['source']['worktree_dirty'] === true,
        'Negative evidence must identify the committed and uncommitted source.',
    );
    $artifactRoot = $failed['report_files']['run_directory'];
    $declarations = $readJson($artifactRoot . '/source-documentation-changed.json');
    foreach ([
        [$committedPath, 'parameter.missing:includePending'],
        [$returnPath, 'return.missing'],
        [$shapePath, 'shape.unspecified'],
        [$untrackedPath, 'documentation.missing'],
    ] as [$path, $rule]) {
        $expectFinding($declarations['findings'], $path, $rule);
    }
    $tasks = array_column($failed['tasks'], null, 'id');
    $assert(
        $declarations['summary']['moved'] === 1,
        'A moved declaration must retain its identity across file paths.',
    );
    $assert(
        $tasks['php-lint-changed']['status'] === 'PASS'
            && $tasks['php-lint-changed']['counts']['total'] === 5,
        'Select five existing changed PHP files, including the renamed destination. '
            . $tasks['php-lint-changed']['summary'],
    );
    $expectFinding(
        $readJson($artifactRoot . '/source-policy-changed.json')['findings'],
        $policyPath,
        'constant.documentation:rationale',
    );
    $expectFinding(
        $readJson($artifactRoot . '/source-headers-changed.json')['findings'],
        $untrackedPath,
        'header.file',
    );
    $expectFinding(
        $readJson($artifactRoot . '/python-import-policy.json')['findings'],
        $pythonPath,
        'python.future_annotations',
    );
    $expectFinding(
        $readJson($artifactRoot . '/mvc-architecture.json')['strict_mvc']['new'],
        $consumerPath,
        'views.model_dependency',
    );
    $assert(
        $tasks['js-lint-changed']['status'] === 'FAIL'
            && $tasks['js-lint-changed']['counts']['failed'] === 1
            && $tasks['source-contract-inventory']['status'] === 'FAIL'
            && $tasks['ci-workflow-contract']['status'] === 'PASS',
        'The profile must retain real syntax, whole-tree inventory and CI contract outcomes.',
    );

    $writeSource($committedPath, str_replace(
        ' * @return int Prepared count.',
        " * @param bool \$includePending Whether to count the pending record.\n"
            . ' * @return int Count including the selected pending adjustment.',
        $missingParameter,
    ));
    // Keep the old invalid index bytes for a partially staged path. This PASS describes disk bytes.
    $writeSource($returnPath, $returnBody);
    $writeSource($policyPath, $policyBody);
    $runGit(['add', '--', $policyPath]);
    $writeSource($shapePath, $jsBody);
    $writeSource($syntaxPath, 'export const syntaxFixture = [];');
    $writeSource(
        $untrackedPath,
        'array_map(static fn(string $name): string => strtoupper($name), []);',
    );
    $writeSource($pythonPath, "import math\n\n" . $pythonBody);
    $writeSource($consumerPath, "echo 'Prepared fixture label';");

    $passed = $audit('repaired-worktree', $authoring, 0);
    $identity = $passed['source'];
    $assert(
        $identity['comparison_base'] === $base && $identity['main_sha'] === $main
            && $identity['head_sha'] === $head && $identity['worktree_dirty'] === true
            && $identity['staged_paths'] > 0 && $identity['unstaged_paths'] > 0
            && $identity['untracked_paths'] > 0 && $identity['partially_staged_paths'] === 1
            && preg_match('/^[a-f0-9]{64}$/D', $identity['worktree_sha256']) === 1
            && preg_match('/^[a-f0-9]{64}$/D', $identity['index_sha256']) === 1,
        'Passing evidence must identify disk bytes and distinct index state against the branch base.',
    );
    $assert(
        array_unique(array_column($passed['tasks'], 'status')) === ['PASS']
            && !preg_match('/capacity|php-regression|browser-map|manifest/', implode(
                ' ',
                array_column($passed['tasks'], 'id'),
            )),
        'Authoring must pass applicable source owners without running heavier or capacity owners.',
    );

    $setEnvironment('PHP_GALLERY_SOURCE_BASE', $base);
    $repeat = $audit('explicit-same-base', $authoring, 0);
    $assert(
        $repeat['source']['worktree_sha256'] === $identity['worktree_sha256']
            && $repeat['source']['index_sha256'] === $identity['index_sha256'],
        'Repeating identical input with the verified explicit base must bind the same bytes.',
    );
    $writeSource($syntaxPath, 'export const syntaxFixture = {};');
    $later = $audit('same-dirty-paths-new-bytes', $authoring, 0);
    $assert(
        $later['source']['worktree_sha256'] !== $identity['worktree_sha256']
            && $later['source']['index_sha256'] === $identity['index_sha256']
            && $later['source']['status_sha256'] === $identity['status_sha256'],
        'Changing only bytes in an already untracked path must invalidate the previous worktree identity.',
    );

    $before = $observe();
    $overlap = run_process([
        PHP_BINARY,
        'scripts/audit.php',
        ...$authoring,
        '--report=' . $committedPath,
    ], $fixture);
    $assert(
        $overlap['exit_code'] === 2 && !$overlap['timed_out'] && $observe() === $before,
        'A report destination overlapping tracked source must block before writing.',
    );
    $temporary = $fixture . '/cache/no-report-temp';
    $assert(mkdir($temporary, 0700), 'Unable to create the no-report fixture directory.');
    $noReport = run_process([
        PHP_BINARY,
        '-d',
        'sys_temp_dir=' . $temporary,
        'scripts/audit.php',
        ...$authoring,
        '--no-report',
    ], $fixture);
    $assert(
        $noReport['exit_code'] === 0 && !$noReport['timed_out']
            && scandir($temporary) === ['.', '..'] && $observe() === $before,
        'The no-report run must pass while removing its owned temporary data. '
            . $noReport['stderr'],
    );

    $previousNode = getenv('PHP_GALLERY_NODE');
    $setEnvironment('PHP_GALLERY_NODE', $fixture . '/no-such-node');
    $withoutNode = $audit('missing-node', $authoring, 2);
    $assert(
        (array_column($withoutNode['tasks'], 'status', 'id')['js-lint-changed'] ?? null) === 'BLOCKED',
        'An unavailable required runtime must block its actual syntax owner.',
    );
    $setEnvironment('PHP_GALLERY_NODE', $previousNode === false ? null : $previousNode);

    $write('.git/shallow', $head . "\n");
    try {
        $shallow = $audit('shallow-history', $authoring, 2);
        $assert(
            ($shallow['source']['blocker'] ?? null)
                === 'Feature BASIC comparison requires a complete Git history.',
            'Incomplete Git history must block authoring before selecting a merge base.',
        );
    } finally {
        $assert(unlink($fixture . '/.git/shallow'), 'Unable to restore full fixture history.');
    }

    $setEnvironment('PHP_GALLERY_SOURCE_BASE', $head);
    $wrongBase = $audit('incorrect-ancestor', $authoring, 2);
    $setEnvironment('PHP_GALLERY_SOURCE_BASE', null);
    $runGit(['update-ref', '-d', 'refs/remotes/origin/main']);
    $missingBase = $audit('missing-origin-main', $authoring, 2);
    foreach ([$wrongBase, $missingBase] as $report) {
        $assert(
            (array_column($report['tasks'], 'status', 'id')['authoring-source-state'] ?? null) === 'BLOCKED',
            'Unavailable or incorrect base evidence must block the source state.',
        );
    }
} finally {
    foreach ($previousEnvironment as $name => $value) {
        putenv($value === false ? $name : $name . '=' . $value);
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            $assert(rmdir($entry->getPathname()), 'Fixture directory cleanup failed.');
        } else {
            chmod($entry->getPathname(), 0600);
            $assert(unlink($entry->getPathname()), 'Fixture file cleanup failed.');
        }
    }
    $assert(rmdir($fixture), 'Authoring fixture cleanup failed.');
}

printf(
    "PASS authoring diagnostics, immutable source identity, blocked coverage and read-only execution (negative batch %.2fs, fixture %.2fs)\n",
    $failed['duration_seconds'],
    microtime(true) - $started,
);
