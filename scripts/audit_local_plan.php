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
 * Build a conservative local qualification plan from the exact changed-path inventory.
 * @param list<array{status:string,path:string}> $changes Git status and path for each change, with renames expressed as a deletion and an addition.
 * @return array{full:bool,owners:array<string,list<string>>,unclassified:list<string>,reasons:array<string,array{status:string,reason:string,owners:array<string,list<string>>}>} Selected central cases and their path-specific reasons, including complete-fixture triggers.
 */
function audit_local_plan(array $changes): array
{
    // These are exact leaf inputs of existing cases. Membership or file-type
    // changes may invalidate the reviewed relationship and take the full path.
    $leaves = [
        'public/assets/styles/admin-logs.css' => [
            'reason' => 'Admin Logs uses the shared component cascade and has separate navigation and archive browser consumers.',
            'owners' => [
                'php-regression' => ['ui_component_ownership_test.php'],
                'browser-map' => ['admin_navigation_browser_test.mjs', 'admin_log_archive_refresh_browser_test.mjs', 'admin_log_export_jobs_browser_test.mjs'],
            ],
        ],
        'public/assets/gallery-modules/admin-logs.js' => [
            'reason' => 'The frontend policy case consumes the module and its export fixtures, and the archive browser case executes its polling UI.',
            'owners' => [
                'node-full' => ['frontend_operational_policy_test.mjs'],
                'browser-map' => ['admin_log_archive_refresh_browser_test.mjs', 'admin_log_export_jobs_browser_test.mjs'],
            ],
        ],
        'tests/admin_log_export_jobs_browser_test.mjs' => [
            'reason' => 'The browser registry executes this standalone export job coordinator case.',
            'owners' => ['browser-map' => ['admin_log_export_jobs_browser_test.mjs']],
        ],
        'tests/admin_log_archive_refresh_browser_test.mjs' => [
            'reason' => 'The browser registry executes this standalone journey as one case and no other cases import it.',
            'owners' => ['browser-map' => ['admin_log_archive_refresh_browser_test.mjs']],
        ],
        'tests/admin_log_export_selection_test.php' => [
            'reason' => 'The PHP regression suite runs this standalone export selection fixture as one isolated case.',
            'owners' => ['php-regression' => ['admin_log_export_selection_test.php']],
        ],
        'tests/fixtures/admin_log_exports.mjs' => [
            'reason' => 'The frontend operational policy case imports this bounded export scenario fixture.',
            'owners' => ['node-full' => ['frontend_operational_policy_test.mjs']],
        ],
        'docs/ADMIN_DESIGN.md' => [
            'reason' => 'This design reference has no case-specific runtime consumer.',
            'owners' => [],
        ],
        'ACCESSIBILITY.md' => [
            'reason' => 'This accessibility reference has no case-specific runtime consumer.',
            'owners' => [],
        ],
    ];
    $owners = [];
    $unclassified = [];
    $reasons = [];
    foreach ($changes as ['path' => $path, 'status' => $status]) {
        if ($status !== 'M' || !isset($leaves[$path])) {
            $unclassified[] = $path;
            $reasons[$path] = [
                'status' => $status,
                'reason' => $status === 'M'
                    ? audit_local_full_reason($path)
                    : 'Membership, type or unresolved status requires complete local qualification.',
                'owners' => [],
            ];
            continue;
        }
        $reasons[$path] = ['status' => $status, ...$leaves[$path]];
        foreach ($leaves[$path]['owners'] as $suite => $tests) {
            $owners[$suite] = array_values(array_unique(array_merge($owners[$suite] ?? [], $tests)));
        }
    }
    return ['full' => $unclassified !== [], 'owners' => $owners, 'unclassified' => $unclassified, 'reasons' => $reasons];
}

/**
 * Explain why a modified path requires complete local qualification.
 * @param string $path Repository-relative changed path.
 * @return string Conservative reason shown in the diagnostic plan.
 */
function audit_local_full_reason(string $path): string
{
    return match (true) {
        str_starts_with($path, '.github/'),
        str_starts_with($path, 'scripts/audit'),
        $path === 'docs/CI_COVERAGE_REUSE_CONTRACT.md' =>
            'Qualification, evidence or protected integration inputs lack a reviewed isolated contract.',
        str_starts_with($path, 'app/lang/') =>
            'Shared locale bundles are consumed through the runtime translators and generated mirrors.',
        str_starts_with($path, 'app/services/request_scheduler/'),
        str_starts_with($path, 'app/services/admin_log_export_jobs') =>
            'Export and scheduler services are also consumed by shared maintenance entry points.',
        $path === 'public/assets/gallery.js',
        $path === 'public/assets/gallery-modules/admin-operations.js' =>
            'A shared frontend entry point can affect consumers outside Admin Logs.',
        in_array($path, ['app/core-manifest.json', 'app/production-files.json'], true) =>
            'Generated delivery inputs require verification against the complete owned source inventory.',
        default => 'No reviewed local leaf contract covers this path.',
    };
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
 * Limit bytes read from one prior focused report.
 * Type: int. Units: bytes. Scope: one checkout-local focused audit report.
 * Consumers: focused Node evidence reader.
 * Rationale: 1 MiB accommodates a handful of focused owners and bounds malformed input.
 */
const AUDIT_FOCUSED_NODE_REPORT_LIMIT = 1024 * 1024;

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
    $requestedPath = audit_report_path($root, $requested, '');
    $path = realpath($requestedPath);
    $mode = $path === false ? false : @fileperms(dirname($path));
    if ($inputs === null || $reports === false || $path === false || basename($path) !== 'report.json'
        || dirname(dirname($path)) !== $reports || !is_file($path)
        || is_link($requestedPath) || is_link(dirname($requestedPath))
        || $mode === false || ($mode & 0077) !== 0) {
        return null;
    }
    // A focused report has at most a handful of owners; reject oversized input.
    $bytes = @file_get_contents($path, length: AUDIT_FOCUSED_NODE_REPORT_LIMIT);
    $prior = is_string($bytes) && strlen($bytes) < AUDIT_FOCUSED_NODE_REPORT_LIMIT
        // Structural parser depth covers task, owner details, cases and individual result fields.
        ? json_decode($bytes, true, 32)
        : null;
    if (($prior['profile'] ?? null) !== 'local-focused'
        || ($prior['focused_node_inputs'] ?? null) !== $inputs || !is_array($prior['tasks'] ?? null)
        || ($prior['source']['worktree_dirty'] ?? null) !== false
        || ($prior['source']['head_tree'] ?? null) !== $inputs['tree']
        || ($prior['source']['worktree_sha256'] ?? null) !== $inputs['worktree']
        || ($prior['source']['index_sha256'] ?? null) !== $inputs['index']
        || !is_string($prior['source']['head_sha'] ?? null)
        || preg_match('/^[a-f0-9]{40}$/D', $prior['source']['head_sha']) !== 1
        || !is_string($prior['started_at'] ?? null)) {
        return null;
    }
    $tasks = [];
    foreach ($prior['tasks'] as $task) {
        $id = $task['id'] ?? null;
        if (!is_string($id) || isset($tasks[$id])) {
            return null;
        }
        $tasks[$id] = $task;
    }
    $results = $tasks['node-full']['details']['tests'] ?? [];
    $test = $results[0] ?? null;
    $log = dirname($path) . '/node-full.log';
    if (!is_array($results) || !array_is_list($results)
        || count($results) !== 1
        || ($tasks['git-diff-check']['status'] ?? null) !== STATUS_PASS
        || ($tasks['generated-source-check']['status'] ?? null) !== STATUS_PASS
        || ($tasks['local-focused-source-state']['status'] ?? null) !== STATUS_PASS
        || ($tasks['local-focused-source-state']['details']['source_after'] ?? null) !== $prior['source']
        || ($tasks['node-full']['status'] ?? null) !== STATUS_PASS || ($tasks['node-full']['counts']['total'] ?? null) !== 1
        || ($tasks['node-full']['counts']['passed'] ?? null) !== 1 || ($tasks['node-full']['counts']['failed'] ?? null) !== 0
        || ($tasks['node-full']['counts']['skipped'] ?? null) !== 0 || ($tasks['node-full']['counts']['blocked'] ?? null) !== 0
        || ($test['name'] ?? null) !== $inputs['case'] || ($test['status'] ?? null) !== STATUS_PASS
        || ($test['exit_code'] ?? null) !== 0 || ($test['timed_out'] ?? null) !== false
        || ($tasks['node-full']['log'] ?? null) !== relative_path($log, $root)
        || is_link($log) || !is_file($log)) {
        return null;
    }
    return ['report' => relative_path($path, $root), 'head_sha' => $prior['source']['head_sha'],
        'started_at' => $prior['started_at']];
}
