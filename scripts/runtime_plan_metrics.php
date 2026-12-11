<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/runtime_plan_metrics.php
 * Module Type: Audit Measurement Model
 * Purpose: Compare canonical runtime plans from frozen source trees.
 * Responsibilities: Report dependency changes and enforce route ownership and closure invariants.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace PhpGallery\Audit;

require_once __DIR__ . '/cli_guard.php';
\gallery_guard_cli_entrypoint(__FILE__);
require_once __DIR__ . '/generate_runtime_modules.php';

use function Gallery\Tools\RuntimeModules\runtime_module_transitive_closure;

/**
 * Bound one comparison request carrying two decoded generated graphs.
 * Type: int. Units: bytes. Scope: one CLI comparison request.
 * Consumers: runtime_plan_metrics_cli.
 * Rationale: 16 MiB accommodates two bounded generated plans and their identities.
 */
const RUNTIME_PLAN_REQUEST_MAX_BYTES = 16 * 1024 * 1024;

/**
 * Build deterministic structural measurements for the selected runtime routes.
 *
 * @param array{schema_version:int,route_modules:array<string,string>,modules:array<string,array{depends:list<string>,files:list<string>}>,file_order:list<string>} $plan Generated runtime module plan.
 * @param array<string,string> $routes Evidence identifiers mapped to canonical runtime route names.
 * @return array<string,array{root_module:string,root_count:int,transitive_module_count:int,plan_file_count:int,shared_file_count:int,direct_file_entries:int,direct_duplicate_file_entries:int,modules:list<string>,files:list<string>,duplicate_owners:array<string,list<string>>}> Closure metrics and direct owners by route.
 */
function runtime_plan_route_metrics(array $plan, array $routes): array
{
    if (
        ($plan['schema_version'] ?? null) !== 2
        || !is_array($plan['route_modules'] ?? null)
        || $plan['route_modules'] === []
        || !is_array($plan['modules'] ?? null)
        || !is_array($plan['file_order'] ?? null)
    ) {
        throw new \UnexpectedValueException(
            'Runtime module plan must use the complete schema-2 shape.',
        );
    }

    $metrics = [];
    $fileUses = [];
    foreach ($routes as $id => $route) {
        if (!is_string($id) || $id === '' || !is_string($route) || $route === '') {
            throw new \UnexpectedValueException(
                'Runtime route metric identities must be non-empty strings.',
            );
        }
        $root = $plan['route_modules'][$route] ?? null;
        if (!is_string($root) || $root === '') {
            throw new \UnexpectedValueException(
                'Runtime route has no valid root module: ' . $route . '.',
            );
        }
        $closure = runtime_module_transitive_closure($plan, $root);
        $directOwners = [];
        $entries = 0;
        foreach ($closure['modules'] as $module) {
            foreach ($plan['modules'][$module]['files'] as $file) {
                $directOwners[$file][] = $module;
                $entries++;
            }
        }
        $duplicates = array_filter(
            $directOwners,
            static fn(array $owners): bool => count($owners) > 1,
        );
        ksort($duplicates, SORT_STRING);
        foreach ($duplicates as &$owners) {
            sort($owners, SORT_STRING);
        }
        unset($owners);
        foreach ($closure['files'] as $file) {
            // Different request contexts for the same route share one planned closure.
            $fileUses[$file][$route] = true;
        }
        $metrics[$id] = [
            'root_module' => $root,
            'root_count' => 1,
            'transitive_module_count' => count($closure['modules']),
            'plan_file_count' => count($closure['files']),
            'shared_file_count' => 0,
            'direct_file_entries' => $entries,
            'direct_duplicate_file_entries' => $entries - count($directOwners),
            'modules' => $closure['modules'],
            'files' => $closure['files'],
            'duplicate_owners' => $duplicates,
        ];
    }
    foreach ($metrics as &$routeMetrics) {
        foreach ($routeMetrics['files'] as $file) {
            if (count($fileUses[$file]) > 1) {
                $routeMetrics['shared_file_count']++;
            }
        }
    }
    unset($routeMetrics);
    ksort($metrics, SORT_STRING);
    return $metrics;
}

/**
 * Measure plan-wide direct ownership and graph complexity after closure validation.
 *
 * @param array{modules:array<string,array{depends:list<string>,files:list<string>}>} $plan Validated runtime module plan.
 * @return array{module_count:int,direct_file_entries:int,unique_direct_file_count:int,direct_duplicate_file_entries:int,dependency_edge_count:int,max_dependency_fanout:int} Plan-wide structural measurements.
 */
function runtime_plan_inventory_metrics(array $plan): array
{
    $entries = 0;
    $files = [];
    $edges = 0;
    $fanout = 0;
    foreach ($plan['modules'] as $module) {
        $edges += count($module['depends']);
        $fanout = max($fanout, count($module['depends']));
        foreach ($module['files'] as $file) {
            $entries++;
            $files[$file] = true;
        }
    }
    return [
        'module_count' => count($plan['modules']),
        'direct_file_entries' => $entries,
        'unique_direct_file_count' => count($files),
        'direct_duplicate_file_entries' => $entries - count($files),
        'dependency_edge_count' => $edges,
        'max_dependency_fanout' => $fanout,
    ];
}

/**
 * Explain set changes without depending on traversal order.
 *
 * @param list<string> $before Trusted ordered dependency or path identities.
 * @param list<string> $after Candidate ordered dependency or path identities.
 * @return array{added:list<string>,removed:list<string>} Lexically ordered additions and removals.
 */
function runtime_plan_set_diff(array $before, array $after): array
{
    $added = array_values(array_diff($after, $before));
    $removed = array_values(array_diff($before, $after));
    sort($added, SORT_STRING);
    sort($removed, SORT_STRING);
    return ['added' => $added, 'removed' => $removed];
}

/**
 * Compare independently read plans and distinguish growth review from invariant failure.
 *
 * @param array{schema_version:int,route_modules:array<string,string>,modules:array<string,array{depends:list<string>,files:list<string>}>,file_order:list<string>} $basePlan Plan read from protected develop.
 * @param array{schema_version:int,route_modules:array<string,string>,modules:array<string,array{depends:list<string>,files:list<string>}>,file_order:list<string>} $candidatePlan Plan read from the exact integration candidate.
 * @param list<string> $probes Required route names from the trusted probe registry.
 * @return array{status:string,plan:array<string,array<string,int>>,routes:array<string,array<string,mixed>>,dependency_diff:array<string,mixed>,problems:list<string>} Structural disposition, measurements, causal changes and blocking problems.
 */
function runtime_plan_compare(array $basePlan, array $candidatePlan, array $probes): array
{
    $baseRoutes = array_keys($basePlan['route_modules'] ?? []);
    $candidateRoutes = array_keys($candidatePlan['route_modules'] ?? []);
    $before = runtime_plan_route_metrics($basePlan, array_combine($baseRoutes, $baseRoutes));
    $after = runtime_plan_route_metrics($candidatePlan, array_combine($candidateRoutes, $candidateRoutes));

    $problems = [];
    foreach (array_unique($probes) as $route) {
        if (!isset($before[$route], $after[$route])) {
            $problems[] = 'Route ' . $route . ' is missing a required runtime owner.';
        } elseif ($before[$route]['root_module'] !== $after[$route]['root_module']) {
            $problems[] = 'Route ' . $route . ' must retain its trusted owner '
                . $before[$route]['root_module'] . '. Candidate uses '
                . $after[$route]['root_module'] . '.';
        }
    }

    $routeDiff = runtime_plan_set_diff($baseRoutes, $candidateRoutes);
    $moduleDiff = runtime_plan_set_diff(
        array_keys($basePlan['modules']),
        array_keys($candidatePlan['modules']),
    );
    $review = $routeDiff['added'] !== [] || $moduleDiff['added'] !== [];
    $allRoutes = array_unique(array_merge($baseRoutes, $candidateRoutes));
    sort($allRoutes, SORT_STRING);
    $routes = [];
    $changedRoutes = [];
    foreach ($allRoutes as $route) {
        $base = $before[$route] ?? null;
        $candidate = $after[$route] ?? null;
        $modules = runtime_plan_set_diff($base['modules'] ?? [], $candidate['modules'] ?? []);
        $files = runtime_plan_set_diff($base['files'] ?? [], $candidate['files'] ?? []);
        $ownerChanged = $base !== null && $candidate !== null
            && $base['root_module'] !== $candidate['root_module'];

        foreach ($candidate['duplicate_owners'] ?? [] as $file => $owners) {
            // Reused closures can share files globally. Within a request, never add
            // an extra direct owner for an already duplicated or newly duplicated path.
            if (array_diff($owners, $base['duplicate_owners'][$file] ?? []) !== []) {
                $problems[] = 'Route ' . $route . ' duplicates direct ownership of '
                    . $file . ' in ' . implode(', ', $owners)
                    . '. Move the file to its shared dependency owner.';
            }
        }
        if ($base !== $candidate) {
            $changedRoutes[$route] = ['modules' => $modules, 'files' => $files];
        }
        $review = $review || $ownerChanged || $files['added'] !== [] || $modules['added'] !== [];

        unset($base['files'], $base['modules'], $base['duplicate_owners']);
        unset($candidate['files'], $candidate['modules'], $candidate['duplicate_owners']);
        $routes[$route] = ['base' => $base, 'candidate' => $candidate];
    }

    $allModules = array_unique(array_merge(
        array_keys($basePlan['modules']),
        array_keys($candidatePlan['modules']),
    ));
    sort($allModules, SORT_STRING);
    $changedModules = [];
    foreach ($allModules as $module) {
        $base = $basePlan['modules'][$module] ?? null;
        $candidate = $candidatePlan['modules'][$module] ?? null;
        if ($base === $candidate) {
            continue;
        }
        $depends = runtime_plan_set_diff($base['depends'] ?? [], $candidate['depends'] ?? []);
        $files = runtime_plan_set_diff($base['files'] ?? [], $candidate['files'] ?? []);
        $changedModules[$module] = ['dependencies' => $depends, 'direct_files' => $files];
        $review = $review || $depends['added'] !== [] || $files['added'] !== [];
    }

    return [
        'status' => match (true) {
            $problems !== [] => 'FAIL',
            $review => 'REVIEW_REQUIRED',
            $changedRoutes !== [] || $changedModules !== [] => 'INFORMATIONAL',
            default => 'PASS',
        },
        'plan' => [
            'base' => runtime_plan_inventory_metrics($basePlan),
            'candidate' => runtime_plan_inventory_metrics($candidatePlan),
        ],
        'routes' => $routes,
        'dependency_diff' => [
            'route_membership' => $routeDiff,
            'module_membership' => $moduleDiff,
            'routes' => $changedRoutes,
            'modules' => $changedModules,
        ],
        'problems' => $problems,
    ];
}

/**
 * Return a JSON comparison for immutable graph data read by protected CI.
 *
 * @return int Zero on a valid report (including review requirements), one on a blocking violation.
 */
function runtime_plan_metrics_cli(): int
{
    $report = [
        'schema_version' => 1,
        'scope' => 'runtime-plan-qualification',
        'base_sha' => null,
        'candidate_sha' => null,
    ];
    try {
        $bytes = stream_get_contents(STDIN, RUNTIME_PLAN_REQUEST_MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) > RUNTIME_PLAN_REQUEST_MAX_BYTES) {
            throw new \UnexpectedValueException('Runtime plan request is unreadable or oversized.');
        }
        $request = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        foreach (['base_sha', 'candidate_sha'] as $key) {
            if (!is_string($request[$key] ?? null) || preg_match('/\A[a-f0-9]{40}\z/', $request[$key]) !== 1) {
                throw new \UnexpectedValueException('Missing immutable runtime plan identity: ' . $key . '.');
            }
            $report[$key] = $request[$key];
        }
        if (!is_array($request['base_plan'] ?? null) || !is_array($request['candidate_plan'] ?? null)) {
            throw new \UnexpectedValueException('Both immutable runtime plans are required.');
        }
        $definitions = require __DIR__ . '/audit_route_probe_registry.php';
        $probes = array_column($definitions, 'route');
        $report += runtime_plan_compare($request['base_plan'], $request['candidate_plan'], $probes);
    } catch (\Throwable $error) {
        $report += ['status' => 'FAIL', 'problems' => [$error->getMessage()]];
    }
    fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    return $report['status'] === 'FAIL' ? 1 : 0;
}

if (
    PHP_SAPI === 'cli'
    && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__
) {
    exit(runtime_plan_metrics_cli());
}
