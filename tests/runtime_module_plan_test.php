<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/runtime_module_plan_test.php
 * Module Type: Regression Test
 * Purpose: Protect generated route plans and verify each module in an isolated child.
 * Responsibilities: Check plan freshness, dynamic policies and clean loading of every logical module.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tests\RuntimeModulePlan;

require_once dirname(__DIR__) . '/scripts/audit_lib.php';
require_once dirname(__DIR__) . '/scripts/generate_runtime_modules.php';

use function Gallery\Tools\RuntimeModules\compile_runtime_modules;
use function Gallery\Tools\RuntimeModules\render_runtime_modules;
use function Gallery\Tools\RuntimeModules\runtime_module_source_is_current;
use function Gallery\Tools\RuntimeModules\runtime_route_handlers_from_source;
use function Gallery\Tools\RuntimeModules\runtime_module_transitive_closure;
use function Gallery\Tools\RuntimeModules\runtime_assert_module_dependency_closure;
use function PhpGallery\Audit\run_process_pool;

/**
 * Assert one runtime module-plan contract and stop with a direct diagnostic.
 *
 * @param bool $condition Condition expected to hold.
 * @param string $message Failure explanation.
 * @return void Writes a failure and exits when the condition is false.
 */
function assert_contract(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$root = dirname(__DIR__);
$dispatchSource = file_get_contents($root . '/app/bootstrap/dispatch.php');
assert_contract(
    is_string($dispatchSource)
        && (runtime_route_handlers_from_source($dispatchSource)['home'] ?? null)
            === 'Gallery\\Controllers\\cms_home',
    'Route parsing must resolve the real canonical dispatcher entries and escaped handler names.',
);
$routeFixture = <<<'PHP'
<?php
$routes = [
    'home' => 'Gallery\\Controllers\\cms_home',
];
PHP;
$fixtureHandlers = runtime_route_handlers_from_source($routeFixture);
assert_contract(
    $fixtureHandlers === ['home' => 'Gallery\\Controllers\\cms_home'],
    'Literal route parsing must preserve its unique handler mapping.',
);
$duplicateRouteFixture = <<<'PHP'
<?php
$routes = [
    'home' => 'Gallery\\Controllers\\cms_home',
    'home' => 'Gallery\\Controllers\\cms_not_found',
];
PHP;
$duplicateRouteRejected = false;
try {
    runtime_route_handlers_from_source($duplicateRouteFixture);
} catch (\RuntimeException $exception) {
    $duplicateRouteRejected = str_contains(
        $exception->getMessage(),
        'repeats route key: home',
    );
}
assert_contract(
    $duplicateRouteRejected,
    'Duplicate literal route keys must be rejected instead of silently changing ownership.',
);
$nonliteralRouteFixture = <<<'PHP'
<?php
$routes = [
    'home' => cms_home_handler(),
];
PHP;
$nonliteralRouteRejected = false;
try {
    runtime_route_handlers_from_source($nonliteralRouteFixture);
} catch (\RuntimeException $exception) {
    $nonliteralRouteRejected = str_contains(
        $exception->getMessage(),
        'not a literal string',
    );
}
assert_contract(
    $nonliteralRouteRejected,
    'Route handlers must stay literal so the compiler can verify their source ownership.',
);
$overlappingOwnerFixture = [
    'schema_version' => 2,
    'route_modules' => [],
    'file_order' => ['app/services/shared.php'],
    'modules' => [
        'owner-one' => ['depends' => [], 'files' => ['app/services/shared.php']],
        'owner-two' => ['depends' => [], 'files' => ['app/services/shared.php']],
    ],
];
assert_contract(
    runtime_module_transitive_closure(
        $overlappingOwnerFixture,
        'owner-one',
    )['files'] === ['app/services/shared.php'],
    'A source file may be directly owned by separate modules when their closures intentionally overlap.',
);
$duplicateDirectFileFixture = $overlappingOwnerFixture;
$duplicateDirectFileFixture['modules']['owner-one']['files'][] = 'app/services/shared.php';
$duplicateDirectFileRejected = false;
try {
    runtime_module_transitive_closure($duplicateDirectFileFixture, 'owner-one');
} catch (\InvalidArgumentException $exception) {
    $duplicateDirectFileRejected = str_contains(
        $exception->getMessage(),
        'Duplicate direct runtime module file: owner-one',
    );
}
assert_contract(
    $duplicateDirectFileRejected,
    'A module must not list one source file more than once in its direct ownership.',
);
$target = $root . '/app/runtime/modules.php';
$lineEndingFixture = "<?php\nreturn ['route' => 'module'];\n";
assert_contract(
    runtime_module_source_is_current($lineEndingFixture, $lineEndingFixture),
    'Canonical LF plan source must remain current.',
);
assert_contract(
    runtime_module_source_is_current(
        str_replace("\n", "\r\n", $lineEndingFixture),
        $lineEndingFixture,
    ),
    'A Git CRLF checkout must retain the exact canonical generated-plan contract.',
);
assert_contract(
    !runtime_module_source_is_current(
        str_replace("\n", "\r", $lineEndingFixture),
        $lineEndingFixture,
    ),
    'Unsupported bare-CR source must not become a fresh generated plan.',
);
assert_contract(
    !runtime_module_source_is_current(
        str_replace('module', 'other-module', $lineEndingFixture),
        $lineEndingFixture,
    ),
    'Real module content drift must remain stale independently from checkout line endings.',
);
assert_contract(
    !runtime_module_source_is_current(null, $lineEndingFixture)
        && !runtime_module_source_is_current(
            substr($lineEndingFixture, 0, -1),
            $lineEndingFixture,
        ),
    'Missing or truncated generated source must remain stale.',
);
$testStarted = hrtime(true);
$plans = compile_runtime_modules($root);
$rendered = render_runtime_modules($plans);
$compileSeconds = (hrtime(true) - $testStarted) / 1e9;
$checkedIn = file_get_contents($target);
assert_contract(
    runtime_module_source_is_current(
        is_string($checkedIn) ? $checkedIn : null,
        $rendered,
    ),
    'Checked-in runtime module plans must byte-match canonical compiler output after Git CRLF conversion only.',
);
assert_contract(
    ($plans['schema_version'] ?? null) === 2
        && is_array($plans['file_order'] ?? null)
        && array_is_list($plans['file_order']),
    'Runtime module plan must use the validated composed schema.',
);
assert_contract(
    count($plans['file_order']) === count(array_unique($plans['file_order'])),
    'Global runtime file order must contain unique source paths.',
);

$routeModules = $plans['route_modules'];
$themeFiles = runtime_module_transitive_closure($plans, $routeModules['admin_theme'])['files'];
assert_contract(
    in_array('app/views/admin_component_catalog.php', $themeFiles, true)
        && in_array('app/views/ui_components.php', $themeFiles, true),
    'The protected Theme runtime preloads the catalog and its shared view helpers.',
);
$publicFiles = \Gallery\Tools\RuntimeModules\runtime_module_transitive_closure(
    $plans, $routeModules['gallery'],
)['files'];
assert_contract(
    !in_array('app/services/updates_jobs.php', $publicFiles, true),
    'Public gallery discovery and safe error references must not load updater workers.',
);
foreach (['domain-updates', 'updater-work'] as $workerModule) {
    $workerFiles = \Gallery\Tools\RuntimeModules\runtime_module_transitive_closure(
        $plans, $workerModule,
    )['files'];
    assert_contract(in_array('app/services/updates_jobs.php', $workerFiles, true),
        'Explicit Admin/background updater owners must retain the complete worker.');
}
$bulkModule = (string) ($routeModules['admin_bulk_images'] ?? '');
assert_contract(
    $bulkModule === 'domain-admin-images-bulk',
    'The image bulk route must preserve its dedicated authenticated module.',
);
$bulkFiles = \Gallery\Tools\RuntimeModules\runtime_module_transitive_closure(
    $plans,
    $bulkModule,
)['files'];
assert_contract(
    in_array('app/services/gallery_covers.php', $bulkFiles, true),
    'Image bulk routes must preload gallery_covers.php before invoking title-picture selection and refresh helpers.',
);

$requestMaintenancePaths = $plans['modules']['request-maintenance']['files'];
$requestMaintenanceClosure = runtime_module_transitive_closure(
    $plans,
    'request-maintenance',
)['files'];
$updaterWorkClosure = runtime_module_transitive_closure(
    $plans,
    'updater-work',
)['files'];
$unauthorizedWorkerEdgeRejected = false;
try {
    runtime_assert_module_dependency_closure(
        'Explicit',
        'request-maintenance',
        'updater-work',
        $requestMaintenanceClosure,
        $updaterWorkClosure,
    );
} catch (\RuntimeException $exception) {
    $unauthorizedWorkerEdgeRejected = str_contains(
        $exception->getMessage(),
        'Explicit dependency closure is not contained by request-maintenance: updater-work',
    );
}
assert_contract(
    $unauthorizedWorkerEdgeRejected,
    'Request maintenance must reject an eager dependency on the updater worker closure.',
);
assert_contract(
    in_array(
        'app/services/updates_job_lookup.php',
        $requestMaintenancePaths,
        true,
    ),
    'Request maintenance must retain active-job lookup before eligibility gates.',
);
assert_contract(
    !in_array('app/services/updates_jobs.php', $requestMaintenancePaths, true)
        && !in_array(
            'app/services/updates_install.php',
            $requestMaintenancePaths,
            true,
        ),
    'Ineligible requests must not load updater worker or installation modules.',
);
foreach ($plans['modules'] as $modulePlan) {
    assert_contract(
        !in_array(
            'app/diagnostics/admin_test_run_early.php',
            $modulePlan['files'],
            true,
        ),
        'Optional early diagnostics remain owned by the front-controller transport.',
    );
}
$modules = array_keys($plans['modules']);
sort($modules, SORT_STRING);
require_once $root . '/app/bootstrap.php';
assert_contract(
    count($routeModules) === (count(\Gallery\Core\cms_route_handlers()) + 1),
    'Every canonical route plus the dedicated not-found fallback must have a module plan.',
);
assert_contract(
    count($modules) > 0,
    'At least one route-owned logical module must be compiled.',
);

$fixture = $root . '/tests/support/runtime_module_fixture.php';
$jobs = [];
$jobMap = [];
foreach ($modules as $module) {
    foreach (['composed', 'legacy'] as $mode) {
        $jobs[] = [
            'command' => [PHP_BINARY, $fixture, $module, $mode],
            'timeout' => 180,
        ];
        $jobMap[] = ['module' => $module, 'mode' => $mode];
    }
}
$childrenStarted = hrtime(true);
$results = run_process_pool($jobs, $root, 4);
$childrenSeconds = (hrtime(true) - $childrenStarted) / 1e9;
$preparedRoutes = [];
foreach ($results as $index => $result) {
    $module = $jobMap[$index]['module'];
    $mode = $jobMap[$index]['mode'];
    assert_contract(
        !$result['timed_out'],
        'Isolated module preparation timed out: ' . $module . ' / ' . $mode,
    );
    assert_contract(
        $result['exit_code'] === 0,
        'Isolated module preparation failed for '
            . $module
            . ' / '
            . $mode
            . ': '
            . trim($result['stdout'] . ' ' . $result['stderr']),
    );
    $decoded = json_decode($result['stdout'], true);
    assert_contract(
        is_array($decoded) && ($decoded['ok'] ?? false) === true,
        'Fixture output was invalid for ' . $module . '.',
    );
    $observed = $decoded['result'] ?? [];
    assert_contract(
        ($observed['module'] ?? null) === $module,
        'Fixture prepared the wrong module: ' . $module . '.',
    );
    assert_contract(
        ($observed['mode'] ?? null) === $mode,
        'Fixture ran the wrong loader mode for ' . $module . '.',
    );
    assert_contract(
        ($observed['side_effects'] ?? null) === [
            'output' => false,
            'headers' => false,
            'session' => false,
            'umbrellas' => false,
        ],
        'Bootstrap or route preparation caused an include-time side effect for '
            . $module
            . '.',
    );
    foreach ($observed['routes'] ?? [] as $route) {
        assert_contract(
            isset($routeModules[$route]) && $routeModules[$route] === $module,
            'Fixture returned a route outside its module: ' . $route . '.',
        );
        if ($mode === 'composed') {
            assert_contract(
                !isset($preparedRoutes[$route]),
                'Canonical route was prepared more than once: ' . $route . '.',
            );
            $preparedRoutes[$route] = true;
        }
    }
    $pairIndex = ($index % 2) === 0 ? $index + 1 : $index - 1;
    $otherDecoded = json_decode($results[$pairIndex]['stdout'], true);
    $other = is_array($otherDecoded) ? $otherDecoded['result'] ?? [] : [];
    $composed = $mode === 'composed' ? $observed : $other;
    $legacy = $mode === 'legacy' ? $observed : $other;
    assert_contract(
        ($composed['included_app_order'] ?? null)
            === ($legacy['included_app_order'] ?? null),
        'Composed loading must preserve actual PHP include order from the flattened legacy plan: '
            . $module
            . '.',
    );
    assert_contract(
        ($composed['routes'] ?? null) === ($legacy['routes'] ?? null),
        'Composed and flattened loaders must prepare the same routes: '
            . $module
            . '.',
    );
    if ($mode === 'composed') {
        $expectedClosure = \Gallery\Tools\RuntimeModules\runtime_module_transitive_closure(
            $plans,
            $module,
        );
        assert_contract(
            ($observed['loaded_modules'] ?? null)
                === $expectedClosure['modules'],
            'Composed module diagnostics must retain dependency-first module history: '
                . $module
                . '.',
        );
    }
}
assert_contract(
    count($preparedRoutes) === count($routeModules),
    'Prepared route count does not cover the complete canonical route map.',
);
foreach ($routeModules as $route => $_module) {
    assert_contract(
        isset($preparedRoutes[$route]),
        'Canonical route handler was not prepared: ' . $route . '.',
    );
}

$loaderObserverSignature = 'Gallery\\Core\\ModuleLoader::observe'
    . '|variable_callable|$operation()';
$reviewedDynamicSites = \Gallery\Tools\RuntimeDynamicDependencies\runtime_dynamic_dependency_reviewed_sites();
assert_contract(
    ($reviewedDynamicSites[$loaderObserverSignature] ?? null)
        === 'module-loader:private-lexical-operation-no-module-edge',
    'The private loader observer must retain its explicit lexical callback review.',
);
$loaderObserverSite = [
    'caller' => 'Gallery\\Core\\ModuleLoader::observe',
    'kind' => 'variable_callable',
    'expression' => '$operation()',
    // The first source line is a structural fixture; policy identity ignores it.
    'line' => 1,
];
$loaderObserverDrift = \Gallery\Tools\RuntimeDynamicDependencies\runtime_dynamic_dependency_policy_drift([
    $loaderObserverSite,
]);
assert_contract(
    $loaderObserverDrift['unexpected'] === [],
    'The exact reviewed loader observer expression must be accepted.',
);
$loaderObserverSite['expression'] = '$unreviewed()';
$loaderObserverDrift = \Gallery\Tools\RuntimeDynamicDependencies\runtime_dynamic_dependency_policy_drift([
    $loaderObserverSite,
]);
assert_contract(
    $loaderObserverDrift['unexpected'] === [
        'Gallery\\Core\\ModuleLoader::observe|variable_callable|$unreviewed()',
    ],
    'Another callback in the same loader method must still require review.',
);

$unknownDynamic = \Gallery\Tools\RuntimeDynamicDependencies\runtime_dynamic_dependency_policy_drift([
    [
        'caller' => 'Gallery\\Services\\new_unreviewed_callback',
        'kind' => 'variable_callable',
        'expression' => '$unreviewed()',
    ],
]);
assert_contract(
    count($unknownDynamic['unexpected']) === 1,
    'A new unresolved callback must require explicit review.',
);

fwrite(
    STDOUT,
    'PASS: runtime module plan byte freshness and '
        . count($preparedRoutes)
        . ' route handlers across '
        . count($modules)
        . ' modules / '
        . (count($modules) * 2)
        . " isolated comparison children\n",
);
// Retained stdout separates source analysis from process startup/module loading;
// no scenario is omitted or combined into a previously contaminated process.
fwrite(
    STDOUT,
    'AUDIT_METRICS '
        . json_encode([
            'compile_seconds' => round($compileSeconds, 4),
            'isolated_children_wall_seconds' => round($childrenSeconds, 4),
            'isolated_children_runner_seconds' => round(
                array_sum(array_column($results, 'duration')),
                4,
            ),
            'children' => count($results),
            'workers' => 4,
            'total_seconds' => round((hrtime(true) - $testStarted) / 1e9, 4),
        ], JSON_THROW_ON_ERROR)
        . "\n",
);
