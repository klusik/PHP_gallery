<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_source_evidence.php
 * Module Type: Audit Source Evidence
 * Purpose: Identify audited source and render complete failed source-contract evidence.
 * Responsibilities:
 *   - Resolve the comparison base once without executing inspected source.
 *   - Reuse existing value-free findings and category-budget reports.
 *   - Keep passing suites and unrelated child logs out of failure evidence.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace PhpGallery\Audit;

require_once __DIR__ . '/audit_lib.php';
require_once __DIR__ . '/source_contracts/debt_ratchet.php';
require_once __DIR__ . '/source_contracts/inventory.php';

/**
 * Resolve source HEAD, dirty state and the immutable requested comparison base.
 * @param string $root Checkout root used by the audit.
 * @param string|null $git Available Git executable, or null when unavailable.
 * @param string $base Requested comparison ref, normally the branch merge-base SHA.
 * @return array{head_sha:?string,comparison_base:?string,requested_base:string,worktree_dirty:?bool} Observed identity; null fields mean unavailable evidence.
 */
function audit_source_identity(string $root, ?string $git, string $base): array
{
    $identity = [
        'head_sha' => null,
        'comparison_base' => null,
        'requested_base' => $base,
        'worktree_dirty' => null,
    ];
    if ($git === null) {
        return $identity;
    }
    $checkout = run_process([$git, 'rev-parse', '--show-toplevel'], $root, 10);
    if (
        $checkout['exit_code'] !== 0
        || strcasecmp(
            str_replace('\\', '/', trim($checkout['stdout'])),
            str_replace('\\', '/', realpath($root) ?: $root),
        ) !== 0
    ) {
        return $identity;
    }
    foreach ([
        'head_sha' => 'HEAD',
        'comparison_base' => $base,
    ] as $key => $ref) {
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9_\/.^~{}@-]*$/D', $ref) !== 1) {
            continue;
        }
        $result = run_process(
            [$git, 'rev-parse', '--verify', $ref . '^{commit}'],
            $root,
            10,
        );
        $sha = trim($result['stdout']);
        if (
            $result['exit_code'] === 0
            && preg_match('/^[a-f0-9]{40,64}$/D', $sha) === 1
        ) {
            $identity[$key] = $sha;
        }
    }
    $status = run_process(
        [$git, 'status', '--porcelain', '--untracked-files=normal'],
        $root,
        10,
    );
    if ($status['exit_code'] === 0) {
        $identity['worktree_dirty'] = trim($status['stdout']) !== '';
    }
    return $identity;
}

/**
 * Capture the source inputs of one authoring run and bind them to feature BASIC's base.
 *
 * The worktree fingerprint covers the complete admitted source inventory and
 * the text/configuration inputs used by source checks. It is independent of
 * the index fingerprint, which identifies what Git would commit. Private and
 * generated paths are pruned through the source inventory.
 *
 * @param string $root Repository root being audited.
 * @param ?string $git Available Git executable, or null when unavailable.
 * @param string $requestedBase Optional exact source base assertion supplied by the caller.
 * @return array{head_sha:?string,head_tree:?string,head_parents:list<string>,comparison_base:?string,requested_base:string,main_sha:?string,worktree_dirty:?bool,worktree_sha256:?string,index_sha256:?string,status_sha256:?string,staged_paths:int,unstaged_paths:int,untracked_paths:int,partially_staged_paths:int,source_files:int,blocker:?string} Source snapshot and a reason if complete evidence is unavailable.
 */
function audit_authoring_source_identity(
    string $root,
    ?string $git,
    string $requestedBase,
): array {
    $identity = [
        'head_sha' => null,
        'comparison_base' => null,
        'requested_base' => $requestedBase,
        'main_sha' => null,
        'head_tree' => null,
        'head_parents' => [],
        'worktree_dirty' => null,
        'worktree_sha256' => null,
        'index_sha256' => null,
        'status_sha256' => null,
        'staged_paths' => 0,
        'unstaged_paths' => 0,
        'untracked_paths' => 0,
        'partially_staged_paths' => 0,
        'source_files' => 0,
        'blocker' => null,
    ];
    if ($git === null) {
        $identity['blocker'] = 'Authoring source identity requires a working Git CLI.';
        return $identity;
    }

    $read = static function (array $arguments, string $operation) use ($git, $root): string {
        $result = run_process(array_merge([$git, '--no-optional-locks'], $arguments), $root);
        if ($result['timed_out'] || $result['exit_code'] !== 0) {
            throw new \RuntimeException('Git could not ' . $operation . '.');
        }
        return $result['stdout'];
    };

    clearstatcache(true);
    try {
        $checkout = trim($read(['rev-parse', '--show-toplevel'], 'identify the checkout root'));
        if (
            str_replace('\\', '/', realpath($checkout) ?: $checkout)
            !== str_replace('\\', '/', realpath($root) ?: $root)
        ) {
            throw new \RuntimeException('Git checkout root does not match the audit repository.');
        }
        foreach ([
            'head_sha' => 'HEAD',
            'main_sha' => 'refs/remotes/origin/main',
        ] as $key => $ref) {
            $commit = trim($read(['rev-parse', '--verify', $ref . '^{commit}'], 'resolve ' . $ref));
            if (preg_match('/^[a-f0-9]{40}$/D', $commit) !== 1) {
                throw new \RuntimeException('Git did not return a full commit SHA for ' . $ref . '.');
            }
            $identity[$key] = $commit;
        }
        if (trim($read(['rev-parse', '--is-shallow-repository'], 'inspect checkout history')) !== 'false') {
            throw new \RuntimeException('Feature BASIC comparison requires a complete Git history.');
        }
        $commitMetadata = trim($read(['show', '-s', '--format=%T %P', $identity['head_sha']], 'resolve tree and parents'));
        if (preg_match('/^[a-f0-9]{40}(?: [a-f0-9]{40})*$/D', $commitMetadata) !== 1) {
            throw new \RuntimeException('Git could not provide exact tree and parent identities.');
        }
        $parents = explode(' ', $commitMetadata);
        $identity['head_tree'] = array_shift($parents);
        $identity['head_parents'] = $parents;
        $base = trim($read(
            ['merge-base', '--all', $identity['head_sha'], $identity['main_sha']],
            'find a common ancestor of HEAD and origin/main',
        ));
        if (preg_match('/^[a-f0-9]{40}$/D', $base) !== 1) {
            throw new \RuntimeException('HEAD and origin/main do not have a unique merge base.');
        }
        $identity['comparison_base'] = $base;
        if ($requestedBase !== '' && $requestedBase !== $base) {
            throw new \RuntimeException(
                'PHP_GALLERY_SOURCE_BASE must equal the full HEAD/origin/main merge-base SHA ' . $base . '.',
            );
        }
        $tracked = $read(['ls-files', '-v', '-z'], 'inspect tracked source coverage');
        if (preg_match('/(?:^|\x00)[Sa-z] /', $tracked) === 1) {
            throw new \RuntimeException('Skip-worktree or assume-unchanged flags prevent complete checkout coverage.');
        }
        $status = $read(
            [
                'status', '--porcelain=v1', '-z', '--untracked-files=all',
                '--no-renames', '--ignore-submodules=none', '--', '.', ':(exclude)cache/test-audit',
            ],
            'inspect staged, unstaged and untracked paths',
        );
        $index = $read(['ls-files', '--stage', '-z'], 'read exact index entries');
        foreach ([$status, $index, $tracked] as $records) {
            if ($records !== '' && !str_ends_with($records, "\0")) {
                throw new \RuntimeException('Git returned an incomplete source inventory.');
            }
        }
        $identity['worktree_dirty'] = $status !== '';
        $identity['index_sha256'] = hash('sha256', $index);
        $identity['status_sha256'] = hash('sha256', $status);
        $staged = [];
        $outsideIndex = [];
        foreach (explode("\0", $status) as $entry) {
            if ($entry === '') {
                continue;
            }
            $operation = substr($entry, 0, 2);
            $path = substr($entry, 3);
            if ($path === '' || $entry[2] !== ' ') {
                throw new \RuntimeException('Git returned a malformed worktree status record.');
            }
            if ($operation === '??') {
                $identity['untracked_paths']++;
                $outsideIndex[$path] = true;
                continue;
            }
            if (in_array($operation, ['DD', 'AU', 'UD', 'UA', 'DU', 'AA', 'UU'], true)) {
                throw new \RuntimeException('Resolve unmerged index entries before auditing the worktree.');
            }
            if ($operation[0] !== ' ') {
                $staged[$path] = true;
            }
            if ($operation[1] !== ' ') {
                $identity['unstaged_paths']++;
                $outsideIndex[$path] = true;
            }
        }
        $identity['staged_paths'] = count($staged);
        $identity['partially_staged_paths'] = count(array_intersect_key($staged, $outsideIndex));

        $inventory = \PhpGallery\SourceContracts\inventory($root, [
            'gitattributes', 'gitignore', 'ini', 'json', 'md', 'node-version',
            'nvmrc', 'spec', 'txt',
        ]);
        $digest = hash_init('sha256');
        foreach (array_keys($inventory['files']) as $path) {
            $absolute = $root . '/' . $path;
            $contents = is_link($absolute) ? false : @hash_file('sha256', $absolute);
            if ($contents === false) {
                throw new \RuntimeException('Authoring source could not be read: ' . $path);
            }
            hash_update($digest, $path . "\0" . $contents . "\0");
        }
        $identity['source_files'] = count($inventory['files']);
        $identity['worktree_sha256'] = hash_final($digest);
    } catch (\Throwable $error) {
        $identity['blocker'] = $error->getMessage();
    }
    return $identity;
}

/**
 * Select recorded inventory findings in failed reliable categories.
 * @param string $family Existing classifier family: documentation or policy.
 * @param array<string,mixed> $inventory Complete existing value-free inventory report.
 * @param array<string,array{cap:int,current:int,increase:int,sites:list<array{family:string,path:string,line:int,name:string,rule:string,missing?:list<string>}>}> $violations Zero-policy failures keyed by category.
 * @return list<array<string,mixed>> Findings in failed categories, retaining declaration identities and missing fields.
 */
function audit_budget_findings(
    string $family,
    array $inventory,
    array $violations,
): array {
    $selected = [];
    foreach ($inventory['findings'] ?? [] as $finding) {
        $path = $finding['path'];
        $category = implode('|', [
            $family,
            \PhpGallery\SourceDebt\source_scope($path),
            $inventory['inventory']['files'][$path],
            $finding['kind'] ?? 'none',
            explode(':', $finding['rule'], 2)[0],
        ]);
        if (isset($violations[$category])) {
            $selected[] = $finding;
        }
    }
    return $selected;
}

/**
 * Collect failed source owners for the shared evidence report.
 * @param array{profile:string,tasks:list<array<string,mixed>>} $report Audit profile and normalized task records.
 * @return list<array<string,mixed>> Failed or blocked tasks in execution order.
 */
function audit_failed_source_tasks(array $report): array
{
    $hostedSourceTasks = [
        'source-documentation-changed',
        'source-policy-changed',
        'source-contract-inventory',
        'python-import-policy',
    ];
    return array_values(array_filter(
        $report['tasks'],
        static fn(array $task): bool =>
            in_array($task['status'], [STATUS_FAIL, STATUS_BLOCKED], true)
            && ($report['profile'] === 'authoring' || in_array($task['id'], $hostedSourceTasks, true)),
    ));
}

/**
 * Render all failed source findings from existing reports without rescanning source.
 * @param array<string,mixed> $report Central audit report with source identity and normalized tasks.
 * @param array<string,array<string,mixed>> $artifacts Decoded value-free reports keyed by their recorded paths.
 * @return string Markdown containing every finding from failed changed-source suites and failed budget categories.
 */
function render_source_failures(array $report, array $artifacts): string
{
    $source = $report['source'];
    $lines = [
        '# Source contract failures',
        '',
        '- Profile: `' . $report['profile'] . '`',
        '- Source HEAD: `' . ($source['head_sha'] ?? 'unavailable') . '`',
        '- Comparison base: `'
            . ($source['comparison_base'] ?? 'unavailable')
            . '`',
        '- Working tree: ' . match ($source['worktree_dirty']) {
            true
                => 'modified; this is feedback for checkout bytes, not qualification of clean HEAD.',
            false => 'clean at audit start.',
            default => 'unavailable.',
        },
    ];
    if ($report['profile'] === 'authoring') {
        $lines[] = '- Worktree SHA-256: `' . ($source['worktree_sha256'] ?? 'unavailable') . '`';
    }
    array_push(
        $lines,
        '',
        'Fix the complete batch before rerunning. Inventory findings can include violations in unchanged files.',
        '',
    );
    foreach (audit_failed_source_tasks($report) as $task) {
        $lines[] = '## ' . $task['label'] . ' (' . $task['status'] . ')';
        $lines[] = '';
        $lines[] = $task['summary'];
        $lines[] = '';
        if (!empty($task['log'])) {
            $lines[] = 'Failed suite log: `' . $task['log'] . '`';
        }
        $paths = $task['details']['artifacts'] ?? [];
        if ($paths === []) {
            foreach ($task['details']['problems'] ?? [] as $problem) {
                $lines[] = '- ' . $problem;
            }
        }
        $violations = $artifacts[$paths['debt_ratchet_json']
            ?? '']['evaluation']['violations'] ?? [];
        foreach ($paths as $key => $path) {
            $lines[] = '';
            $lines[] = 'Complete JSON: `' . $path . '`';
            if (!isset($artifacts[$path])) {
                $lines[] = 'Evidence unavailable or unreadable; inspect the failed suite diagnostics.';
                continue;
            }
            $data = $artifacts[$path];
            $findings = $data['findings'] ?? [];
            if (
                $task['id'] === 'source-contract-inventory'
                && in_array($key, ['documentation_json', 'policy_json'], true)
            ) {
                $findings = audit_budget_findings(
                    $key === 'documentation_json' ? 'documentation' : 'policy',
                    $data,
                    $violations,
                );
            }
            if ($key === 'architecture_json') {
                $findings = $data['strict_mvc']['new'] ?? [];
                foreach ($data['strict_mvc']['resolved'] ?? [] as $resolved) {
                    $resolved['rule'] = 'baseline.resolved:' . $resolved['rule'];
                    $findings[] = $resolved;
                }
            }
            foreach ($findings as $finding) {
                $lines[] =
                    '- `'
                    . $finding['path']
                    . ':'
                    . ($finding['line'] ?? 1)
                    . '` `'
                    . $finding['rule']
                    . '`'
                    . (
                        ($finding['name'] ?? '') !== ''
                            ? ' — `' . $finding['name'] . '`'
                            : ''
                    )
                    . (
                        isset($finding['missing'])
                            ? ' (missing: '
                            . implode(', ', $finding['missing'])
                            . ')'
                            : ''
                    );
            }
            foreach ($data['blocked'] ?? [] as $blocked) {
                $lines[] = '- BLOCKED ' . (is_string($blocked)
                    ? $blocked
                    : '`' . $blocked['path'] . '`: ' . $blocked['reason']);
            }
        }
        $lines[] = '';
    }
    return implode("\n", $lines) . "\n";
}

/**
 * Persist a complete source-failure view using only artifacts from this audit run.
 * @param array<string,mixed> $report Central report containing normalized tasks and source identity.
 * @param string $root Checkout root for recorded relative artifact paths.
 * @param string $runDirectory Owned directory of the current audit run.
 * @return string|null Repository-relative Markdown path, or null when no source suite failed.
 */
function write_source_failures(
    array $report,
    string $root,
    string $runDirectory,
): ?string {
    $artifacts = [];
    $failures = audit_failed_source_tasks($report);
    if ($failures === []) {
        return null;
    }
    foreach ($failures as $task) {
        foreach ($task['details']['artifacts'] ?? [] as $path) {
            $absolute = $root . '/' . $path;
            if (
                dirname($absolute) !== $runDirectory
                || !is_file($absolute)
                || is_link($absolute)
            ) {
                continue;
            }
            $data = json_decode((string) file_get_contents($absolute), true);
            if (is_array($data)) {
                $artifacts[$path] = $data;
            }
        }
    }
    $path = $runDirectory . '/source-failures.md';
    write_text_file($path, render_source_failures($report, $artifacts));
    return relative_path($path, $root);
}

/**
 * Parse Git's NUL-delimited name/status diff without splitting unusual path names.
 *
 * Rename and copy records contain old and new paths; retain the destination and
 * the original status so the local planner can refuse a leaf-only run.
 * Corrupted, oversized, or ambiguous records are never partially accepted.
 *
 * @param string $raw Complete output of git diff --name-status -z --find-renames.
 * @return list<array{status:string,path:string}>|null Ordered changes, or null for invalid evidence.
 */
function parse_git_name_status_z(string $raw): ?array
{
    if ($raw === '') {
        return [];
    }
    if (strlen($raw) > 1048576 || !str_ends_with($raw, "\0")) {
        return null;
    }
    $tokens = explode("\0", $raw);
    array_pop($tokens);
    $entries = [];
    $count = count($tokens);
    for ($index = 0; $index < $count;) {
        $status = $tokens[$index++];
        if (
            preg_match('/^[A-Z](?:[0-9]{1,3})?$/D', $status) !== 1
            || $index >= $count
        ) {
            return null;
        }
        $path = $tokens[$index++];
        if ($status[0] === 'R' || $status[0] === 'C') {
            if ($index >= $count) {
                return null;
            }
            $path = $tokens[$index++];
        }
        if (
            $path === ''
            || str_starts_with($path, '/')
            || preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1
        ) {
            return null;
        }
        $entries[] = ['status' => $status, 'path' => $path];
        if (count($entries) > 4096) {
            return null;
        }
    }
    return $entries;
}
