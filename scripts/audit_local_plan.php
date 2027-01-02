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
