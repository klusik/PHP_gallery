<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_local_plan.php
 * Module Type: Audit selection
 * Purpose: Resolve bounded local owner coverage from exact changed paths.
 * Responsibilities: Admit audited leaf consumers and require the complete fixture for uncertain scope.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace PhpGallery\Audit;

/**
 * Build a conservative local qualification plan from the complete changed-path inventory.
 * @param list<string> $paths Changed paths, including both sides of any rename.
 * @return array{full:bool,owners:array<string,list<string>>,unclassified:list<string>} Selected central owner cases or a complete-fixture requirement.
 */
function audit_local_plan(array $paths): array
{
    // Admin Logs loads the shared UI cascade and has separate native navigation
    // and archive-browser consumers. Only these explicitly reviewed leaf owners
    // qualify for narrowing; a shared stylesheet or server owner expands scope.
    $leaves = [
        'public/assets/styles/admin-logs.css' => [
            'php-regression' => ['ui_component_ownership_test.php'],
            'browser-map' => ['admin_navigation_browser_test.mjs', 'admin_log_archive_refresh_browser_test.mjs'],
        ],
        'public/assets/gallery-modules/admin-logs.js' => [
            'node-full' => ['frontend_operational_policy_test.mjs'],
            'browser-map' => ['admin_log_archive_refresh_browser_test.mjs'],
        ],
        'docs/ADMIN_DESIGN.md' => [],
        'ACCESSIBILITY.md' => [],
    ];
    $owners = [];
    $unclassified = [];
    foreach ($paths as $path) {
        if (!array_key_exists($path, $leaves)) {
            $unclassified[] = $path;
            continue;
        }
        foreach ($leaves[$path] as $suite => $tests) {
            $owners[$suite] = array_values(array_unique(array_merge($owners[$suite] ?? [], $tests)));
        }
    }
    return ['full' => $unclassified !== [], 'owners' => $owners, 'unclassified' => $unclassified];
}

/**
 * Identify effective inputs of the single reviewed content-only focused case.
 * @param string $root Repository root owning the source inventory.
 * @param string|null $node Resolved Node executable.
 * @param string $git Git executable that produced the source snapshot.
 * @param array<string,mixed> $source Validated worktree and index snapshot.
 * @param array<string,list<string>> $owners Exact selected case inventory.
 * @return array<string,mixed>|null Contract inputs, or null when reuse would be uncertain.
 */
function audit_focused_node_inputs(string $root, ?string $node, string $git, array $source, array $owners): ?array
{
    $case = 'frontend_operational_policy_test.mjs';
    if (PHP_OS_FAMILY !== 'Linux' || getenv('GITHUB_ACTIONS') === 'true' || $node === null
        || ($owners['node-full'] ?? null) !== [$case] || $source['worktree_dirty'] !== false
        || !isset($source['head_tree'], $source['worktree_sha256'], $source['index_sha256'])) {
        return null;
    }
    // This owner links local modules and runs their bounded DOM/IO fixtures.
    // External loaders and package boundaries can replace that input closure.
    foreach (['NODE_OPTIONS', 'NODE_PATH', 'LD_PRELOAD', 'LD_LIBRARY_PATH', 'LD_AUDIT'] as $override) {
        if (getenv($override)) {
            return null;
        }
    }
    for ($parent = dirname($root); $parent !== dirname($parent); $parent = dirname($parent)) {
        if (file_exists($parent . '/package.json')) {
            return null;
        }
    }
    if (file_exists('/package.json')) {
        return null;
    }
    // Re-review metadata independence if any executable scenario changes.
    $reviewedFixtures = [
        $case => '840d7be969ab3177be9ce8b90d0321f9056168262a5f9bac4385fd0f73b743f3',
        'browser_module_link_scenarios.mjs' => '8779d2d4fa6a87495cc5b54db3b76b717942e9753cc0a462629b90f85f5fe9f3',
        'floating_scroll_controls_scenarios.mjs' => '8f15c458354836d6792ec91c590b525bd44c887fd408c08818b2e7584110ffb5',
        'fixtures/admin_log_exports.mjs' => '94beb24d3e258637e15984c0a5d839438c67ee6f31eac5f71ae55be0e2ea596d',
    ];
    foreach ($reviewedFixtures as $file => $hash) {
        if (@hash_file('sha256', $root . '/tests/' . $file) !== $hash) {
            return null;
        }
    }
    $scope = ['public', 'tests', 'package.json'];
    $ignored = run_process([$git, 'ls-files', '-o', '-i', '--exclude-standard', '--', ...$scope], $root, 10);
    $tracked = run_process([$git, 'ls-files', '--stage', '-z', '--', ...$scope], $root, 10);
    if ($ignored['exit_code'] !== 0 || $ignored['stdout'] !== '' || $tracked['exit_code'] !== 0
        || preg_match('/(?:^|\x00)(?:120000|160000) /', $tracked['stdout']) === 1) {
        return null;
    }
    $program = 'process.stdout.write(JSON.stringify([process.versions, process.report.getReport().sharedObjects]));';
    $probe = run_process([$node, '-e', $program], $root, 10);
    if ($probe['exit_code'] !== 0 || $probe['timed_out']) {
        return null;
    }
    $runtime = json_decode($probe['stdout'], true);
    if (!is_array($runtime[0] ?? null) || !is_array($runtime[1] ?? null)) {
        return null;
    }
    $binaries = [];
    foreach ([$node, ...$runtime[1]] as $library) {
        // The Linux vDSO is part of the running kernel and has no filesystem path.
        if ($library === 'linux-vdso.so.1') {
            continue;
        }
        $digest = is_string($library) && is_file($library) ? @hash_file('sha256', $library) : false;
        if ($digest === false) {
            return null;
        }
        $binaries[$library] = $digest;
    }
    ksort($binaries);
    return [
        'contract' => 1,
        'owner' => 'node-full',
        'case' => $case,
        'arguments' => [$node, 'tests/' . $case],
        'checkout' => $root,
        'tree' => $source['head_tree'],
        'worktree' => $source['worktree_sha256'],
        'index' => $source['index_sha256'],
        'kernel' => php_uname(),
        'runtime' => $runtime[0],
        'binaries' => $binaries,
        'locale' => [getenv('LANG'), getenv('LC_ALL'), getenv('LC_CTYPE'), getenv('TZ')],
        'fixtures' => $reviewedFixtures,
        'workers' => worker_count(),
    ];
}

/**
 * Select a matching recorded Node execution from one completed focused report.
 * @param string $root Repository root owning the private immutable run directory.
 * @param string $requested Explicit previous run report.json path.
 * @param array<string,mixed>|null $inputs Current effective inputs.
 * @return array{report:string,head_sha:string,started_at:string}|null Historical record pointer if complete and compatible.
 */
function audit_reuse_focused_node(string $root, string $requested, ?array $inputs): ?array
{
    $reports = realpath($root . '/cache/test-audit');
    $path = realpath(audit_report_path($root, $requested, ''));
    if ($inputs === null || $reports === false || $path === false || basename($path) !== 'report.json'
        || dirname(dirname($path)) !== $reports || !is_file($path) || is_link(dirname($path))
        || (fileperms(dirname($path)) & 0077) !== 0) {
        return null;
    }
    // A focused report has at most a handful of owners; reject oversized input.
    $bytes = @file_get_contents($path, length: 1024 * 1024);
    $prior = is_string($bytes) ? json_decode($bytes, true, 32) : null;
    if (($prior['profile'] ?? null) !== 'local-focused'
        || ($prior['focused_node_inputs'] ?? null) !== $inputs || !is_array($prior['tasks'] ?? null)
        || ($prior['source']['worktree_dirty'] ?? null) !== false
        || !is_string($prior['source']['head_sha'] ?? null) || !is_string($prior['started_at'] ?? null)) {
        return null;
    }
    $tasks = array_column($prior['tasks'], null, 'id');
    $test = $tasks['node-full']['details']['tests'][0] ?? null;
    if (($tasks['git-diff-check']['status'] ?? null) !== STATUS_PASS
        || ($tasks['generated-source-check']['status'] ?? null) !== STATUS_PASS
        || ($tasks['local-focused-source-state']['status'] ?? null) !== STATUS_PASS
        || ($tasks['local-focused-source-state']['details']['source_after'] ?? null) !== $prior['source']
        || ($tasks['node-full']['status'] ?? null) !== STATUS_PASS || ($tasks['node-full']['counts']['total'] ?? null) !== 1
        || ($tasks['node-full']['counts']['passed'] ?? null) !== 1
        || ($test['name'] ?? null) !== $inputs['case'] || ($test['status'] ?? null) !== STATUS_PASS
        || ($test['exit_code'] ?? null) !== 0 || ($test['timed_out'] ?? null) !== false
        || !is_file(dirname($path) . '/node-full.log')) {
        return null;
    }
    return ['report' => relative_path($path, $root), 'head_sha' => $prior['source']['head_sha'],
        'started_at' => $prior['started_at']];
}
