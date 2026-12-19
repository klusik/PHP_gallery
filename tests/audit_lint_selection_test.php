<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/audit_lint_selection_test.php
 * Module Type: Regression Test
 * Purpose: Verify complete-file immutable-delta syntax selection and evaluator-triggered whole-tree fallback.
 * Responsibilities:
 *   - Cover multi-commit and squashed histories, additions, deletions and renames
 *   - Refuse unavailable baselines and preserve unchanged files when evaluator inputs change
 *   - Exercise explicit JavaScript parse modes for modules and ordinary scripts
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/audit_lib.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$git = \PhpGallery\Audit\resolve_executable('PHP_GALLERY_GIT', ['git']);
if ($git === null) {
    fwrite(STDERR, "BLOCKED immutable lint selection fixture requires Git.\n");
    exit(2);
}
$fixture =
    sys_get_temp_dir() . '/gallery-lint-selection-' . bin2hex(random_bytes(8));
$assert(mkdir($fixture, 0700), 'Unable to create the owned Git fixture.');
$run = static function (array $arguments) use (
    $git,
    $fixture,
    $assert,
): string {
    $result = \PhpGallery\Audit\run_process(
        array_merge([$git], $arguments),
        $fixture,
        15,
    );
    $assert(
        $result['exit_code'] === 0 && !$result['timed_out'],
        'Git fixture command failed: '
            . implode(' ', $arguments)
            . '\n'
            . $result['stderr'],
    );
    return trim($result['stdout']);
};
$write = static function (string $path, string $content) use (
    $fixture,
    $assert,
): void {
    $parent = dirname($fixture . '/' . $path);
    if (!is_dir($parent)) {
        $assert(
            mkdir($parent, 0700, true),
            'Unable to create a fixture source directory.',
        );
    }
    $assert(
        file_put_contents($fixture . '/' . $path, $content) === strlen(
            $content,
        ),
        'Incomplete fixture write: ' . $path,
    );
};
try {
    $run(['init', '--initial-branch=fixture']);
    $run(['config', 'user.name', 'Lint Fixture']);
    $run(['config', 'user.email', 'fixture@example.invalid']);
    foreach ([
        'unchanged.php',
        'deleted.php',
        'old-name.php',
        'unchanged.js',
    ] as $path) {
        $write(
            $path,
            str_ends_with($path, '.php')
                ? '<?php echo "complete-file";'
                : 'const unchanged = 1;',
        );
    }
    $run(['add', '--all']);
    $run(['commit', '-m', 'Immutable baseline']);
    $baseline = $run(['rev-parse', 'HEAD']);
    for ($index = 1; $index <= 17; $index++) {
        $write(
            'sources/Příliš žluťoučký ' . $index . '.php',
            '<?php echo ' . $index . ';',
        );
    }
    for ($index = 1; $index <= 8; $index++) {
        $write(
            'assets/script ' . $index . '.js',
            'const value = ' . $index . ';',
        );
    }
    for ($index = 1; $index <= 4; $index++) {
        $write(
            'assets/module ' . $index . '.mjs',
            'export const value = ' . $index . ';',
        );
    }
    $assert(
        unlink($fixture . '/deleted.php'),
        'Unable to remove the deleted source fixture.',
    );
    $assert(
        rename($fixture . '/old-name.php', $fixture . '/sources/renamed.php'),
        'Unable to rename the PHP fixture.',
    );
    $run(['add', '--all']);
    $run(['commit', '-m', 'First source batch']);
    $write(
        'sources/Příliš žluťoučký 1.php',
        '<?php echo "second commit complete bytes";',
    );
    $run(['add', '--all']);
    $run(['commit', '-m', 'Second source batch']);

    $select = static fn(
        array $extensions,
        bool $changed = true,
        ?string $base = null,
    ): array => \PhpGallery\Audit\select_lint_targets(
        $fixture,
        $extensions,
        $changed,
        $base ?? $baseline,
        true,
    );
    $php = $select(['php']);
    $js = $select(['js', 'mjs']);
    $assert(
        !$php['blocked'] && !$php['fallback'] && count($php['files']) === 18,
        'Two source commits must select 18 complete existing PHP files, including the rename destination.',
    );
    $assert(
        count($js['files']) === 12 && !$js['fallback'],
        'JS and MJS must select all 12 changed files.',
    );
    $assert(
        !in_array($fixture . '/unchanged.php', $php['files'], true)
            && !in_array($fixture . '/deleted.php', $php['files'], true)
            && !in_array($fixture . '/old-name.php', $php['files'], true),
        'Deleted and unchanged source paths must not enter delta lint.',
    );
    $assert(
        file_get_contents($php['files'][0]) !== false,
        'Lint selection must return complete readable source paths.',
    );
    $run(['reset', '--soft', $baseline]);
    $run(['commit', '-m', 'Squashed candidate']);
    $assert(
        $select(['php'])['files'] === $php['files']
            && $select(['js', 'mjs'])['files'] === $js['files'],
        'Squashing the same source tree must preserve the immutable-baseline file selection.',
    );
    foreach ([null, str_repeat('0', 40), 'HEAD^'] as $invalidBase) {
        $invalid = \PhpGallery\Audit\select_lint_targets(
            $fixture,
            ['php'],
            true,
            $invalidBase,
            true,
        );
        $assert(
            $invalid['blocked'] && $invalid['files'] === [],
            'Missing, unresolved and symbolic BASIC baselines must BLOCK.',
        );
    }
    $write('.agent-local/qualification-python/lib/python/site-packages/package.php', '<?php if (');
    $write('.agent-local/qualification-python/lib/python/site-packages/qt/TraceUtils.js', ".pragma library\n");
    $full = $select(['php'], false);
    $fullJs = $select(['js', 'mjs'], false);
    $assert(
        count($full['files']) === 19
            && in_array($fixture . '/unchanged.php', $full['files'], true),
        'Whole-tree syntax must retain unchanged PHP sources and skip the local qualification environment.',
    );
    $assert(
        count($fullJs['files']) === 13
            && in_array($fixture . '/unchanged.js', $fullJs['files'], true),
        'Whole-tree JavaScript syntax must retain unchanged scripts and skip installed Qt sources.',
    );
    $write('scripts/audit_registry.php', '<?php return [];');
    $expanded = $select(['php']);
    $expandedJs = $select(['js', 'mjs']);
    $assert(
        $expanded['fallback']
            && !$expanded['blocked']
            && count($expanded['files']) === 20
            && in_array($fixture . '/unchanged.php', $expanded['files'], true)
            && count($expandedJs['files']) === 13
            && $expandedJs['fallback'],
        'Changed evaluator inputs must execute full PHP and JS/MJS lint, including unchanged sources.',
    );
    $assert(
        unlink($fixture . '/scripts/audit_registry.php'),
        'Unable to remove the checker fixture.',
    );
    $node = \PhpGallery\Audit\resolve_executable('PHP_GALLERY_NODE', ['node']);
    if ($node !== null) {
        $syntaxSources = [
            'valid-module.js' => 'export function fixture() {}',
            'invalid-module.js' => 'export function fixture() {} * @param',
            'ordinary-script.js' => 'with ({value: 1}) {}',
            'explicit-module.mjs' => 'with ({value: 1}) {}',
        ];
        foreach ($syntaxSources as $path => $content) {
            $write($path, $content);
        }
        $results = \PhpGallery\Audit\run_javascript_file_checks(
            array_map(static fn(string $path): string => $fixture . '/' . $path, array_keys($syntaxSources)),
            $node,
            $fixture,
            1,
            \PhpGallery\Audit\AUDIT_RUN_PROCESS_DEFAULT_TIMEOUT_SECONDS,
        );
        $assert(
            array_column($results, 'exit_code') === [0, 1, 0, 1]
                && str_contains($results[1]['stderr'], 'SyntaxError'),
            'Explicit syntax checks must reject malformed ES modules and allow valid ordinary JavaScript.',
        );
    } else {
        fwrite(STDOUT, "SKIP JavaScript parse-mode regression requires Node.\n");
    }
    $write('package.json', '{"type":"module"}');
    $assert(
        $select(['js', 'mjs'])['fallback'],
        'Parser configuration changes must expand syntax selection.',
    );
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            chmod($entry->getPathname(), 0666);
            unlink($entry->getPathname());
        }
    }
    rmdir($fixture);
}
echo
    "PASS immutable BASIC complete-file selection, counts, multi-commit/squash history and full evaluator fallback\n";
