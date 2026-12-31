<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/audit_failure_inventory_test.php
 * Module Type: Audit regression fixture
 * Purpose: Verify diagnostic evidence normalization and safe batch selection.
 * Responsibilities: Exercise mixed environments, interrupted evidence and rerun comparison.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/audit_failure_inventory.php';

use function PhpGallery\Audit\failure_inventory_compare;
use function PhpGallery\Audit\failure_inventory_read;
use function PhpGallery\Audit\failure_inventory_select;
use function PhpGallery\Audit\failure_inventory_summary;

/**
 * Fail the standalone regression on an unmet inventory assertion.
 * @param bool $condition True when the diagnostic contract is satisfied.
 * @param string $message Explanation of the required behavior.
 * @return void
 */
function inventory_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$source = ['head_sha' => str_repeat('a', 40), 'comparison_base' => str_repeat('b', 40)];
$children = [
    ['name' => 'shared_test.mjs', 'status' => 'FAIL', 'reason' => 'Expected marker',
        'expected' => 'visible', 'actual' => 'hidden', 'assertion_location' => 'tests/shared_test.mjs:12'],
    ['name' => 'second_test.mjs', 'status' => 'FAIL', 'reason' => 'Expected marker',
        'expected' => 'visible', 'actual' => 'hidden', 'assertion_location' => 'tests/shared_test.mjs:12'],
    ['name' => 'browser_test.mjs', 'status' => 'BLOCKED', 'dependency' => 'Chromium',
        'reason' => 'Executable missing', 'environment_problem' => true],
    ['name' => 'deadline_test.mjs', 'status' => 'FAIL', 'timed_out' => true, 'phase' => 'teardown'],
];
$path = tempnam(sys_get_temp_dir(), 'gallery-failure-inventory-');
inventory_check(is_string($path), 'Create a private temporary report.');
try {
    file_put_contents($path, json_encode([
        'source' => $source, 'environment' => [['component' => 'Node', 'value' => 'v22']],
        'tasks' => [['id' => 'browser-map', 'status' => 'FAIL', 'details' => ['tests' => $children]]],
    ], JSON_THROW_ON_ERROR));
    $rows = failure_inventory_read($path);
    inventory_check(count($rows) === 5 && $rows[3]['dependency'] === 'Chromium'
        && $rows[3]['category'] === 'environment' && $rows[4]['status'] === 'TIMEOUT'
        && $rows[4]['original_status'] === 'FAIL' && $rows[4]['phase'] === 'teardown'
        && $rows[4]['cause'] === 'outer_watchdog_failure',
        'Every child survives normalization with original state and explicit phase.');
    inventory_check($rows[1]['assertion_location'] === 'tests/shared_test.mjs:12'
        && $rows[1]['expected'] === 'visible' && $rows[1]['actual'] === 'hidden',
        'Assertion evidence retains available expected and actual values.');
    inventory_check(str_contains(failure_inventory_summary($rows), 'FAIL ×2'),
        'Equivalent failures share a compact signature.');
    $browser = \PhpGallery\Audit\failure_inventory_browser(
        'BROWSER FAILURE {"category":"protocol-timeout","phase":"result","endpoint_state":"verified",'
        . '"cdp":{"method":"Runtime.evaluate","state":"deadline"},"process_exit":null,"process_signal":null}',
    );
    inventory_check($browser['cdp_method'] === 'Runtime.evaluate'
        && $browser['endpoint_state'] === 'verified'
        && \PhpGallery\Audit\failure_inventory_browser('BROWSER FAILURE {"category":"invented"}') === [],
        'Keep typed browser evidence and refuse an unknown category.');
    $pipeFailure = \PhpGallery\Audit\failure_inventory_browser(
        'BROWSER FAILURE {"category":"transport","phase":"protocol","cdp":{"method":"Browser.getVersion","state":"eof"},'
        . '"cleanup_category":"teardown","process_settled":1,"checkpoint":"browser-fixture-owner.json"}',
    );
    inventory_check($pipeFailure['category'] === 'transport'
        && $pipeFailure['cdp_state'] === 'eof' && !isset($pipeFailure['endpoint_state'])
        && $pipeFailure['cleanup_category'] === 'teardown' && $pipeFailure['process_settled'] === 1
        && $pipeFailure['checkpoint'] === 'browser-fixture-owner.json',
        'Retain pipe transport failure without requiring the historical endpoint fields.');
    $summaryPath = tempnam(sys_get_temp_dir(), 'gallery-actions-summary-');
    inventory_check(is_string($summaryPath), 'Create a private job summary file.');
    $oldSummary = getenv('GITHUB_STEP_SUMMARY');
    putenv('GITHUB_STEP_SUMMARY=' . $summaryPath);
    try {
        $report = [
            'profile' => 'hosted-full-db',
            'source' => $source,
            'tasks' => [['id' => 'php-regression', 'status' => 'FAIL', 'details' => ['tests' => [
                ['name' => 'fixture_test.php', 'status' => 'FAIL', 'exit_code' => -11,
                    'phase' => 'teardown', 'expected' => true, 'actual' => false,
                    'reason' => "token=synthetic-secret\n::warning::unsafe"],
                ['name' => 'startup_test.php', 'status' => 'BLOCKED', 'phase' => 'startup',
                    'environment_problem' => true],
                ['name' => 'protocol_test.php', 'status' => 'FAIL', 'browser' => $browser],
            ]]]],
        ];
        \PhpGallery\Audit\failure_inventory_publish($report, $path);
        $summary = file_get_contents($summaryPath);
        inventory_check(str_contains($summary, '"cause":"native_crash"')
            && str_contains($summary, '"cause":"startup_failure"')
            && str_contains($summary, '"cause":"protocol_timeout"')
            && str_contains($summary, '"browser_cdp_method":"Runtime.evaluate"')
            && str_contains($summary, '"expected":true') && str_contains($summary, '"actual":false')
            && str_contains($summary, '"status":"FAIL"') && str_contains($summary, '"exit":-11')
            && str_contains($summary, '"phase":"teardown"') && str_contains($summary, $source['head_sha'])
            && !str_contains($summary, 'synthetic-secret') && !str_contains($summary, "\n::warning"),
            'Actions summary preserves the observed failure and bounds/redacts fixture text.');
    } finally {
        putenv($oldSummary === false ? 'GITHUB_STEP_SUMMARY' : 'GITHUB_STEP_SUMMARY=' . $oldSummary);
        unlink($summaryPath);
    }
    $selection = failure_inventory_select(['schema_version' => 1, 'occurrences' => $rows],
        ['browser-map', 'winapp-partitioned'], ['winapp-partitioned'], $source);
    inventory_check($selection === ['browser-map' => array_column($children, 'name'), 'winapp-partitioned' => null],
        'Include failed and blocked children and an explicitly added owner.');
    foreach ([
        ['rows' => $rows, 'extra' => ['../archive-capacity'], 'source' => $source],
        ['rows' => [array_replace($rows[1], ['test' => '../exec'])], 'extra' => [], 'source' => $source],
        ['rows' => $rows, 'extra' => [], 'source' => [
            'head_sha' => str_repeat('c', 40), 'comparison_base' => str_repeat('d', 40),
        ]],
    ] as $invalid) {
        try {
            failure_inventory_select(['schema_version' => 1, 'occurrences' => $invalid['rows']],
                ['browser-map'], $invalid['extra'], $invalid['source']);
            inventory_check(false, 'Reject unsafe selection or an unrelated candidate.');
        } catch (InvalidArgumentException) {
            // Expected refusal.
        }
    }

    $oldProfilePath = getenv('PHP_GALLERY_CHROMIUM_PROFILE_LEASE');
    $oldProfileNonce = getenv('PHP_GALLERY_CHROMIUM_PROFILE_NONCE');
    $profileRequest = ['schema_version' => 1, 'occurrences' => [], 'chromium_performance' => [
        'mode' => 'trace', 'kind' => 'scenario', 'target' => 'lightbox-map-navigation',
        'candidate_sha' => $source['head_sha'],
    ]];
    if (PHP_OS_FAMILY === 'Linux') {
        try {
            $profileSelection = failure_inventory_select($profileRequest, ['browser-map'], [], $source);
            $leasePath = getenv('PHP_GALLERY_CHROMIUM_PROFILE_LEASE');
            $lease = json_decode((string) file_get_contents($leasePath), true, flags: JSON_THROW_ON_ERROR);
            inventory_check($lease['nonce'] === getenv('PHP_GALLERY_CHROMIUM_PROFILE_NONCE') && (fileperms($leasePath) & 0077) === 0,
                'The audit lease is private and bound to the explicit selection.');
            inventory_check($profileSelection === ['browser-map' => ['lightbox_map_browser_test.mjs']]
                && $lease['audit_parent_pid'] === getmypid() && $lease['candidate_sha'] === $source['head_sha']
                && $lease['mode'] === 'trace', 'Admit one existing Chromium fixture with a parent-bound exact-candidate lease.');
            foreach ([
                ['mode' => 'all'], ['target' => '../exec'], ['candidate_sha' => $source['comparison_base']],
            ] as $invalidProfile) {
                $invalidRequest = $profileRequest;
                $invalidRequest['chromium_performance'] = array_replace($profileRequest['chromium_performance'], $invalidProfile);
                try {
                    failure_inventory_select($invalidRequest, ['browser-map'], [], $source);
                    inventory_check(false, 'Reject invalid explicit Chromium profiling requests.');
                } catch (InvalidArgumentException) {
                    // Expected refusal.
                }
            }
            try {
                failure_inventory_select($profileRequest, ['browser-map', 'node-full'], ['node-full'], $source);
                inventory_check(false, 'An explicit profile must not accompany ordinary or extra suites.');
            } catch (InvalidArgumentException) {
                // Expected refusal.
            }
        } finally {
            putenv($oldProfilePath === false ? 'PHP_GALLERY_CHROMIUM_PROFILE_LEASE'
                : 'PHP_GALLERY_CHROMIUM_PROFILE_LEASE=' . $oldProfilePath);
            putenv($oldProfileNonce === false ? 'PHP_GALLERY_CHROMIUM_PROFILE_NONCE'
                : 'PHP_GALLERY_CHROMIUM_PROFILE_NONCE=' . $oldProfileNonce);
        }
    }

    $otherEnvironment = array_replace($rows[1], ['environment' => ['runtime' => 'different runner']]);
    $pass = array_replace($rows[1], ['status' => 'PASS', 'completed_child' => true]);
    $comparison = failure_inventory_compare(
        [$rows[1], $rows[2], $rows[4], $otherEnvironment],
        [$pass, $rows[2], array_replace($rows[4], ['status' => 'BLOCKED'])],
    );
    inventory_check(array_map('count', $comparison) === [
        'resolved' => 1, 'persistent' => 1, 'new' => 0, 'blocked' => 1, 'unverified' => 1,
    ], 'A passing duplicate ID in one environment cannot resolve an unexecuted case elsewhere.');

    file_put_contents($path, json_encode([
        'schema' => 'php-gallery.integration-diagnostic.v1', 'status' => 'cancelled',
        'run' => ['id' => 24, 'attempt' => 2], 'frozen' => ['candidate_sha' => $source['head_sha']],
        'owners' => [['name' => 'Chromium', 'conclusion' => 'cancelled']],
        'dependencies' => [['name' => 'full', 'result' => 'skipped']],
    ], JSON_THROW_ON_ERROR));
    $ciRows = failure_inventory_read($path);
    inventory_check($ciRows[1]['status'] === 'CANCELLED' && $ciRows[1]['run']['attempt'] === 2
        && $ciRows[2]['dependency'] === 'full', 'Retain hosted cancellations, attempts and dependencies.');

    file_put_contents($path, '{"tasks":[');
    inventory_check(failure_inventory_read($path)[0]['status'] === 'INCOMPLETE', 'Expose corrupt report.');
    inventory_check(failure_inventory_read($path . '.absent')[0]['status'] === 'MISSING', 'Expose missing report.');
    file_put_contents($path, json_encode([
        'status' => 'INTERRUPTED', 'preflight' => ['status' => 'PASS'],
        'suites' => ['php-regression' => ['status' => 'FAIL'], 'node-full' => ['status' => 'NOT RUN']],
    ], JSON_THROW_ON_ERROR));
    $partial = failure_inventory_read($path);
    inventory_check(array_column($partial, 'status') === ['INCOMPLETE', 'INCOMPLETE', 'PASS', 'FAIL', 'NOT_RUN'],
        'Retain completed suite evidence without asserting coverage after interruption.');

    file_put_contents($path, json_encode([
        'phase' => 'partition-child-running',
        'last_started_child' => ['id' => 'partition-2', 'status' => 'running'],
        'completed_children' => [[
            'id' => 'partition-1', 'status' => 'completed', 'exit_code' => 0,
            'report_present' => true, 'report_valid' => true, 'coverage_complete' => true,
        ]],
    ], JSON_THROW_ON_ERROR));
    inventory_check(array_column(failure_inventory_read($path), 'status') === ['INCOMPLETE', 'INCOMPLETE', 'PASS'],
        'A completed WinApp partition and a running partition retain distinct states.');
} finally {
    unlink($path);
}

echo "PASS failure inventory normalization, selection and comparison\n";
