<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/runtime_plan_ratchet_test.php
 * Module Type: Regression Test
 * Purpose: Qualify runtime-plan comparison independently of historical count limits.
 * Responsibilities: Exercise graph failures, dependency review, and historical incident reproduction.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

require_once __DIR__ . '/../scripts/runtime_plan_metrics.php';

use function PhpGallery\Audit\runtime_plan_compare;
use function PhpGallery\Audit\runtime_plan_route_metrics;

$expect = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
};
$throws = static function (callable $operation): bool {
    try {
        $operation();
    } catch (InvalidArgumentException | UnexpectedValueException) {
        return true;
    }
    return false;
};

$validPlan = [
    'schema_version' => 2,
    'route_modules' => [
        'route_one' => 'feature-one',
        'route_two' => 'feature-two',
    ],
    'modules' => [
        'shared' => ['depends' => [], 'files' => ['app/shared.php']],
        'feature-one' => ['depends' => ['shared'], 'files' => ['app/one.php']],
        'feature-two' => ['depends' => ['shared'], 'files' => ['app/two.php']],
    ],
    'file_order' => ['app/one.php', 'app/shared.php', 'app/two.php'],
];
$requiredRoutes = ['route_one', 'route_two'];
$metrics = runtime_plan_route_metrics($validPlan, [
    'probe_one' => 'route_one',
    'probe_one_other_context' => 'route_one',
    'probe_two' => 'route_two',
]);
$expect(
    $metrics['probe_one']['root_module'] === 'feature-one'
        && $metrics['probe_one']['root_count'] === 1
        && $metrics['probe_one']['transitive_module_count'] === 2
        && $metrics['probe_one']['plan_file_count'] === 2
        && $metrics['probe_one']['shared_file_count'] === 1
        && $metrics['probe_one']['direct_file_entries'] === 2
        && $metrics['probe_one']['direct_duplicate_file_entries'] === 0,
    'Shared route metrics should count overlap between routes and keep contexts of the same route together.',
);
$unchanged = runtime_plan_compare($validPlan, $validPlan, $requiredRoutes);
$expect(
    $unchanged['status'] === 'PASS'
        && $unchanged['dependency_diff']['modules'] === []
        && $unchanged['plan']['candidate']['dependency_edge_count'] === 2,
    'An unchanged, valid graph must pass and retain its edge inventory.',
);

$split = $validPlan;
$split['modules']['feature-one']['depends'][] = 'helper';
$split['modules']['feature-one']['files'] = [];
$split['modules']['helper'] = ['depends' => [], 'files' => ['app/one.php']];
$splitReview = runtime_plan_compare($validPlan, $split, $requiredRoutes);
$expect(
    $splitReview['status'] === 'REVIEW_REQUIRED'
        && $splitReview['problems'] === []
        && $splitReview['dependency_diff']['routes']['route_one']['files']
            === ['added' => [], 'removed' => []]
        && $splitReview['dependency_diff']['modules']['feature-one']['dependencies']['added'] === ['helper'],
    'An intentional split that retains the route closure needs review and has no hard growth violation.',
);

$smaller = $validPlan;
$smaller['modules']['feature-one']['files'] = [];
$smaller['file_order'] = ['app/shared.php', 'app/two.php'];
$expect(
    runtime_plan_compare($validPlan, $smaller, $requiredRoutes)['status'] === 'INFORMATIONAL',
    'A dependency reduction should remain visible without requiring structural growth review.',
);

$wrongOwner = $validPlan;
$wrongOwner['route_modules']['route_one'] = 'feature-two';
$missingOwner = $validPlan;
unset($missingOwner['route_modules']['route_one']);
foreach ([$wrongOwner, $missingOwner] as $mutated) {
    $expect(
        runtime_plan_compare($validPlan, $mutated, $requiredRoutes)['status'] === 'FAIL',
        'Reassigning or removing a trusted probe route owner must block qualification.',
    );
}

$duplicate = $validPlan;
$duplicate['modules']['feature-one']['files'] = ['app/shared.php'];
$duplicate['modules']['feature-two']['files'] = ['app/one.php'];
$duplicate['file_order'] = ['app/one.php', 'app/shared.php'];
$duplicateReview = runtime_plan_compare($validPlan, $duplicate, $requiredRoutes);
$expect(
    $duplicateReview['status'] === 'FAIL'
        && $duplicateReview['plan']['candidate']['direct_file_entries']
            === $duplicateReview['plan']['base']['direct_file_entries'],
    'A new duplicate direct owner in a route must fail even when total direct entries stay constant.',
);

$cycle = $validPlan;
$cycle['modules']['shared']['depends'] = ['feature-one'];
$missingReference = $validPlan;
$missingReference['modules']['feature-one']['depends'][] = 'missing-module';
$wrongOrder = $validPlan;
$wrongOrder['file_order'] = array_reverse($wrongOrder['file_order']);
foreach ([$cycle, $missingReference, $wrongOrder, ['schema_version' => 1]] as $mutated) {
    $expect(
        $throws(static fn(): array => runtime_plan_compare($validPlan, $mutated, $requiredRoutes)),
        'Cycles, invalid references, noncanonical include order and malformed plans must fail closed.',
    );
}

$root = dirname(__DIR__);
$historicalPath = $root . '/scripts/runtime_plan_baseline.json';
$historical = json_decode((string) file_get_contents($historicalPath), true, flags: JSON_THROW_ON_ERROR);
$expect(
    $historical['scope'] === 'runtime-plan-route-ratchet'
        && $historical['plan']['direct_duplicate_file_entries']
            < $historical['pre_refactor_plan']['direct_duplicate_file_entries'],
    'The retained snapshot must preserve the evidence for the historical composition improvement.',
);

// Issue #487, run 48316788867: the shared incident service raised the planned
// Gallery closure from 164 to 165 and the telemetry closure from 81 to 82.
// Deterministic path identities stand in for the unchanged historical files.
$galleryFiles = array_map(
    static fn(int $index): string => sprintf('app/gallery_fixture_%03d.php', $index),
    range(1, 163),
);
$telemetryFiles = array_map(
    static fn(int $index): string => sprintf('app/telemetry_fixture_%03d.php', $index),
    range(1, 80),
);
$incidentBase = [
    'schema_version' => 2,
    'route_modules' => ['gallery' => 'public-gallery', 'admin_telemetry' => 'domain-admin-telemetry'],
    'modules' => [
        'http-not-found' => ['depends' => [], 'files' => ['app/not_found.php']],
        'public-gallery' => ['depends' => ['http-not-found'], 'files' => $galleryFiles],
        'domain-admin-telemetry' => ['depends' => ['http-not-found'], 'files' => $telemetryFiles],
    ],
    'file_order' => array_merge($galleryFiles, ['app/not_found.php'], $telemetryFiles),
];
$incidentCandidate = $incidentBase;
$incidentFile = 'app/services/log_incidents.php';
$incidentCandidate['modules']['http-not-found']['files'][] = $incidentFile;
$incidentCandidate['file_order'][] = $incidentFile;
$incidentReport = runtime_plan_compare($incidentBase, $incidentCandidate, ['gallery', 'admin_telemetry']);
foreach (['gallery', 'admin_telemetry', 'admin_telemetry_denied'] as $probe) {
    $route = $probe === 'admin_telemetry_denied' ? 'admin_telemetry' : $probe;
    $historicalCount = $historical['routes'][$probe]['plan_file_count'];
    // Historical rule: larger of four files or five percent of that snapshot.
    $oldCap = $historicalCount + max(4, (int) ceil($historicalCount * 0.05));
    $expect(
        $incidentReport['routes'][$route]['base']['plan_file_count'] === $oldCap
            && $incidentReport['routes'][$route]['candidate']['plan_file_count'] === $oldCap + 1
            && $incidentReport['dependency_diff']['routes'][$route]['files']['added'] === [$incidentFile],
        'The equivalent #487 fixture must cross exactly the legacy closure cap for ' . $probe . '.',
    );
}
$expect(
    $incidentReport['status'] === 'REVIEW_REQUIRED' && $incidentReport['problems'] === [],
    'The same #487 closure change must surface exact evidence for review without failing a count ceiling.',
);

$applicationPlan = require $root . '/app/runtime/modules.php';
$registry = require $root . '/scripts/audit_route_probe_registry.php';
$applicationMetrics = runtime_plan_route_metrics($applicationPlan, array_map(
    static fn(array $definition): string => $definition['route'],
    $registry,
));
foreach ($historical['routes'] as $probe => $measurement) {
    $expect(
        ($applicationMetrics[$probe]['root_module'] ?? null) === $measurement['root_module'],
        'The shipped graph must retain the documented owner of probe ' . $probe . '.',
    );
}
$expect(
    in_array(
        'http-not-found',
        $applicationPlan['modules']['domain-admin-images-reorder']['depends'],
        true,
    ),
    'Image reorder must reuse its contained not-found response owner.',
);

fwrite(STDOUT, "PASS runtime plan qualification, graph invariants and historical growth fixture\n");
