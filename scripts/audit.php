<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: scripts/audit.php
 * Module Type: Central Audit Runner
 *
 * Purpose:
 *   Runs the source-tree quality gate once and emits a compact console result plus drill-down reports.
 *
 * Responsibilities:
 *   - Orchestrate PHP, Node, Python, syntax, contract, browser, manifest, and Git checks
 *   - Preserve process isolation while hiding successful subprocess noise from agent output
 *   - Distinguish PASS, FAIL, SKIP, and BLOCKED coverage
 *   - Apply bounded subprocess timeouts and continue after individual failures
 *   - Produce Markdown, JSON, and per-suite logs under cache/test-audit
 *   - Qualify split hosted owners against one candidate and a complete PHP shard partition
 *   - Route opt-in issue-scoped performance and frozen-installer diagnostics through central reporting
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - The source test tree is intentionally absent from normal production deployment packages.
 *   - Authoring feedback binds the current checkout; hosted jobs qualify the exact prepared SHA.
 *
 * @phpstan-type AuditPhpRegistry array{packaging_tests:list<string>,php_fast_tests:list<string>,thumbnail_batch_tests:list<string>,gallery_request_tests:list<string>,php_test_requirements:array<string,array{extensions?:list<string>,reason?:string,timeout?:int,serial?:bool,serial_reason?:string,missing_status?:string}>,hosted_full_required_php_tests:list<string>,hosted_full_required_database_php_tests:list<string>,hosted_full_php_shard_count:int,hosted_full_database_allowed_skips:array<string,array<string,string>>}
 * @phpstan-type AuditPhpChild array{name:string,status:string,exit_code:?int,timed_out:bool,duration_seconds:float,serial:bool,metrics?:array<string,int|float>,metrics_error?:string}
 * @phpstan-type AuditPhpTask array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems?:list<string>,gaps?:list<string>,workers?:int,serial_tests?:int,tests?:list<AuditPhpChild>,shard?:array{index:int,total:int,selected_tests:int}}}
 * @phpstan-type AuditBuilderReport array{schema_version:int,file_count:int,directory:?string,zip:?string,archive_sha256:?string,timestamp:int,timings:array{source_validation_seconds:float,copy_seconds:float,zip_seconds:float,verification_seconds:float,total_seconds:float}}
 *
 * Last Updated:
 *   2026-11-16
 */

declare(strict_types=1);

use function PhpGallery\Audit\discover_files;
use function PhpGallery\Audit\exit_code_for_status;
use function PhpGallery\Audit\find_executable;
use function PhpGallery\Audit\format_duration;
use function PhpGallery\Audit\git_changed_paths;
use function PhpGallery\Audit\audit_authoring_report_target;
use function PhpGallery\Audit\audit_authoring_environment;
use function PhpGallery\Audit\audit_linux_winapp_command;
use function PhpGallery\Audit\audit_authoring_source_identity;
use function PhpGallery\Audit\audit_cleanup_authoring_reports;
use function PhpGallery\Audit\audit_report_path;
use function PhpGallery\Audit\audit_process_output;
use function PhpGallery\Audit\audit_tool_version;
use function PhpGallery\Audit\missing_required_php_test_passes;
use function PhpGallery\Audit\audit_hosted_full_suite_ownership;
use function PhpGallery\Audit\audit_required_suite_pass;
use function PhpGallery\Audit\audit_delegated_checkout_integrity;
use function PhpGallery\Audit\audit_evaluate_winapp_report;
use function PhpGallery\Audit\audit_validate_winapp_report;
use function PhpGallery\Audit\output_is_skip;
use function PhpGallery\Audit\parse_python_unittest_summary;
use function PhpGallery\Audit\overall_status;
use function PhpGallery\Audit\parse_options;
use function PhpGallery\Audit\project_root;
use function PhpGallery\Audit\relative_path;
use function PhpGallery\Audit\render_markdown_report;
use function PhpGallery\Audit\resolve_browser_executable;
use function PhpGallery\Audit\resolve_executable;
use function PhpGallery\Audit\resolve_python_command;
use function PhpGallery\Audit\run_process;
use function PhpGallery\Audit\run_process_pool;
use function PhpGallery\Audit\run_file_checks;
use function PhpGallery\Audit\run_javascript_file_checks;
use function PhpGallery\Audit\worker_count;
use function PhpGallery\Audit\process_status;
use function PhpGallery\Audit\browser_required;
use function PhpGallery\Audit\task_result;
use function PhpGallery\Audit\write_text_file;
use function PhpGallery\SourceContracts\changed_header_report;
use const PhpGallery\Audit\STATUS_BLOCKED;
use const PhpGallery\Audit\STATUS_FAIL;
use const PhpGallery\Audit\STATUS_PASS;
use const PhpGallery\Audit\STATUS_SKIP;

require_once __DIR__ . '/cli_guard.php';
gallery_require_cli_sapi();

require_once __DIR__ . '/audit_lib.php';
require_once __DIR__ . '/audit_source_evidence.php';
require_once __DIR__ . '/source_contracts/inventory.php';
require_once __DIR__ . '/source_contracts/changes.php';
require_once __DIR__ . '/audit_route_performance.php';
require_once __DIR__ . '/audit_winapp.php';
require_once __DIR__ . '/source_contracts/debt_ratchet.php';

/**
 * Bound PHP audit utilities that do not provide a task-specific timeout.
 * @var int
 * Units: seconds. Scope: one subprocess launched by the central audit.
 * Consumers: audit_run_php_command() and its manifest and contract checks.
 * Rationale: stop stalled utility processes while allowing routine checks to
 * complete without a separate deadline per task.
 */
const AUDIT_PHP_COMMAND_TIMEOUT_SECONDS = 45;

/**
 * Require first plus three warmed HTTP observations per registered route.
 * Type: int. Units: samples per route. Scope: runtime route evidence admission.
 * Consumers: audit_run_runtime_performance().
 * Rationale: repeat samples describe wall-time variability without load testing.
 */
const AUDIT_ROUTE_HTTP_SAMPLE_COUNT = 4;

/**
 * Limit the explicit child deadlines for registered PHP regressions.
 * Type: int. Units: seconds. Scope: one central PHP regression child.
 * Consumers: PHP child scheduler through its registry timeout entries.
 * Rationale: allow 1200 seconds for sequential load and crash recovery
 * scenarios while keeping a hard watchdog. Ordinary tests retain 45 seconds.
 */
const AUDIT_PHP_REGRESSION_MAX_TIMEOUT_SECONDS = 1200;

/**
 * Bound publication of one complete immutable-tree readability report.
 * @var int
 * Units: seconds. Scope: one optional readability-advisory audit child.
 * Consumers: audit_run_readability() through the central process runner.
 * Rationale: retain the 240-second whole-tree budget, including blob reads,
 * tokenization and report writes; terminate a stalled reporter independently.
 */
const AUDIT_READABILITY_REPORT_TIMEOUT_SECONDS = 240;

/**
 * Bound the readability contract bridge independently of report publication.
 * @var int
 * Units: seconds. Scope: one optional readability-contract audit child.
 * Consumers: the readability-contract audit dispatch below.
 * Rationale: retain the 90-second outer budget so the 75-second Python bridge
 * can terminate and return its own diagnostics before the parent deadline.
 */
const AUDIT_READABILITY_CONTRACT_TIMEOUT_SECONDS = 90;

/**
 * Bound the isolated thumbnail batch HTTP and database qualification.
 * Type: int. Units: seconds. Scope: one hosted disposable audit suite.
 * Consumers: audit_run_php_command. Rationale: 600 seconds allows migration,
 * synthetic image seeding and bounded HTTP cases without the long A1 baseline.
 */
const AUDIT_THUMBNAIL_BATCH_HTTP_TIMEOUT_SECONDS = 600;

/**
 * Bound the current-SHA gallery tree HTTP diagnostic independently of B2.
 * @var int
 * Units: seconds. Scope: one hosted disposable C1 tree suite.
 * Consumers: audit_run_php_command.
 * Rationale: allow bounded MariaDB seeding, full/unchanged reads, mutations,
 * authority checks and two overflow/page proofs without replaying A1.
 */
const AUDIT_C1_TREE_HTTP_TIMEOUT_SECONDS = 300;

/**
 * Bound one exact-SHA Qt interaction benchmark child.
 * @var int
 * Units: seconds. Scope: one hosted Windows Qt interaction scenario.
 * Consumers: audit_run_winapp_qt_interactions() via run_process().
 * Rationale: fifteen minutes includes the synthetic soak and report write.
 */
const AUDIT_WINAPP_QT_INTERACTIONS_TIMEOUT_SECONDS = 900;

/**
 * Bound one isolated WinApp frozen executable and installer build.
 * @var int
 * Units: seconds. Scope: one opt-in Windows frozen-installer audit child.
 * Consumers: audit_run_winapp_frozen_installer() through run_process().
 * Rationale: allow the builder's isolated dependency install, onefile build,
 * runtime/helper smokes and Inno compilation while staying below the
 * workflow's 45-minute job ceiling.
 */
const AUDIT_WINAPP_FROZEN_INSTALLER_TIMEOUT_SECONDS = 1800;

/**
 * Bound Git identity verification before the isolated build starts.
 * @var int
 * Units: seconds. Scope: one opt-in frozen-installer audit child.
 * Consumers: audit_run_winapp_frozen_installer() through run_process().
 * Rationale: Git must respond promptly when binding the build to GITHUB_SHA.
 */
const AUDIT_WINAPP_FROZEN_GIT_TIMEOUT_SECONDS = 30;

/**
 * Bound real update installs, helper restarts and uninstall on a Windows runner.
 * Type: int. Units: seconds. Scope: one complete isolated upgrade journey.
 * Consumers: audit_run_winapp_update_qualification.
 * Rationale: 1200 leaves room for the released asset download, multiple
 * silent setups and bounded process shutdowns within the hosted job.
 */
const AUDIT_WINAPP_UPDATE_QUALIFICATION_TIMEOUT_SECONDS = 1200;

/**
 * Require the complete 55,758,576-byte published WinApp 2.2.1 Setup.
 * @var int
 * Units: bytes. Scope: authenticated 2.2.1 installer upgrade evidence.
 * Consumers: audit_run_winapp_update_qualification().
 * Rationale: independently pin the published asset size.
 */
const AUDIT_WINAPP_REPORTED_PREDECESSOR_SETUP_SIZE = 55_758_576;

/**
 * Bound native packaging comparison on a disposable hosted Windows runner.
 * Type: int. Units: seconds. Scope: three exact installer layouts in sequence.
 * Consumers: audit_run_winapp_packaging_metrics. Rationale: 1200 accommodates
 * authenticated download, three real installs and repeated native startup.
 */
const AUDIT_WINAPP_PACKAGING_METRICS_TIMEOUT_SECONDS = 1200;

/**
 * Retain the original complete WinApp unittest discovery deadline.
 * @var int
 * Units: seconds. Scope: one complete WinApp regression child.
 * Consumers: audit_run_winapp() for full unittest discovery.
 * Rationale: preserve the existing 90-second complete-suite deadline;
 * the separate selected-ID diagnostics do not replace mandatory coverage.
 */
const AUDIT_WINAPP_TIMEOUT_SECONDS = 90;

/**
 * Preserve the whole-run ceiling for sequential full-suite WinApp children
 * and inventory/report handling.
 * @var int
 * Units: seconds. Scope: one partitioned WinApp coordinator process.
 * Consumers: audit_run_winapp_partitioned().
 * Rationale: retain the 480-second whole-run ceiling for the hosted
 *     partition inventory and other local platforms.
 */
const AUDIT_WINAPP_PARTITIONED_TIMEOUT_SECONDS = 480;

/**
 * Allow the Linux local coordinator to launch the CI fixture's isolated Qt cases.
 * Type: int. Units: seconds. Scope: one complete Linux local WinApp audit.
 * Consumers: audit_run_winapp_partitioned().
 * Rationale: the shared display configuration starts a fresh process for
 *     each native Qt case. A local run of 128 affected cases took 590 seconds
 *     before the other partitions. Native fixture and partition deadlines
 *     still bound individual children.
 */
const AUDIT_WINAPP_LOCAL_LINUX_COORDINATOR_SECONDS = 1200;

/**
 * Bound the optional WinApp coordinator progress sidecar parser.
 * @var int
 * Units: bytes. Scope: one untrusted WinApp progress snapshot.
 * Consumers: audit_run_winapp_partitioned().
 * Rationale: this summary stores at most fourteen small child records and must
 *     not allow a malformed sidecar to expand central audit memory use.
 */
const AUDIT_WINAPP_PROGRESS_REPORT_MAX_BYTES = 1_048_576;

/**
 * Bound hosted Windows Qt diagnostic discovery without treating runner lag as
 * a functional failure or accepting an incomplete structured result.
 * @var int
 * Units: seconds. Scope: one focused selected-ID WinApp diagnostic child.
 * Consumers: audit_run_winapp() for exact selected diagnostic cases.
 * Rationale: selected Qt desktop diagnostics need a bounded native event-loop
 * window; failures, partial reports and genuine timeouts remain failures.
 */
const AUDIT_WINAPP_NATIVE_TIMEOUT_SECONDS = 150;

$registryPath = __DIR__ . '/audit_registry.php';
if (!is_file($registryPath)) {
    fwrite(STDERR, "Audit registry is missing: scripts/audit_registry.php\n");
    exit(2);
}
$registry = require $registryPath;

try {
    $options = parse_options($argv);
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        $exception->getMessage() . "\nUse --help for supported options.\n",
    );
    exit(2);
}

if ($options['help']) {
    fwrite(STDOUT, <<<'TEXT'
    PHP Gallery central audit

    Usage:
      php scripts/audit.php [--profile authoring|basic|quick|thumbnail-batch|full|local-integration|release|release-preflight|release-stage-b|candidate-preflight|source-contracts|portable|hosted-full|hosted-full-db]
      php scripts/audit.php --suite <suite-id>
      php scripts/audit.php --suite=winapp-partitioned
      php scripts/audit.php --suite=winapp-simbrief-preview
      php scripts/audit.php --suite=winapp-watcher-liveness
      php scripts/audit.php --suite=winapp-watcher-capacity
      php scripts/audit.php --suite=winapp-command-help
      php scripts/audit.php --suite=gallery-request
      php scripts/audit.php --suite=issue-362-c1-tree-http
      php scripts/audit.php --suite=winapp-qt-interactions
      php scripts/audit.php --suite=winapp-frozen-installer
      php scripts/audit.php --profile basic --changed

    Options:
      --profile <name>   Audit profile. Default: full.
      --suite <id>       Run one registered suite for focused coverage or compatibility.
      --changed          Use Git-changed PHP/JS/MJS files; full qualification retains whole-tree lint.
      --report <path>    Also write Markdown to the given path.
      --json <path>      Also write JSON to the given path.
      --no-report        Do not persist reports or logs.
      --diagnostic-inventory FILE  Select a diagnostic batch in the local fixture.
      --diagnostic-extra SUITES    Add comma-separated ordinary local suite IDs.
      --profile=local-focused  Qualify reviewed changed-path consumers or request the complete local fixture.
      --reuse-local-focused FILE  Try one completed focused report for the reviewed content-only Node case.
      --local-preflight  Run only the local-integration prerequisites inside the disposable fixture.
      --local-winapp      Use the canonical Linux display and isolation for --suite=winapp-partitioned.
      --local-status <progress.json>  Read one local audit's compact progress and liveness.
      --help             Show this help.

    Environment overrides:
      PHP_GALLERY_NODE, PHP_GALLERY_PYTHON, PHP_GALLERY_GIT, PHP_GALLERY_BROWSER
      PHP_GALLERY_AUDIT_WORKERS (1..8, default 4), PHP_GALLERY_BROWSER_REQUIRED=1
      PHP_GALLERY_SOURCE_BASE (immutable branch merge-base or previous release tag SHA)

    Profiles:
      authoring  Read-only source feedback for current checkout bytes, from the HEAD/origin/main merge base.
      basic    PHP/JavaScript syntax and changed named-declaration documentation only.
      quick    Curated PHP smoke, fast Node/contracts, bootstrap probes and changed-file syntax checks.
      full     Complete source audit, including slow ZIP64, syntax, and available Chromium fixtures.
      local-integration  Complete pre-integration local audit requiring Qt, Chromium and a disposable database.
      release  Full audit plus release consistency, manifest freshness, and Git validation.
      release-preflight  Source checks before hosted preparation, including zero reliable findings.
      release-stage-b    Medium-cost source-only MVC and mutation contracts before release generation.
      candidate-preflight  Read-only generated-artifact, CI-workflow and changed-source header gate before heavy CI.
      source-contracts  Shared whole-tree syntax, declaration, policy and architecture owners.
      portable  Shared full Node and WinApp owners.
      winapp-partitioned  Complete WinApp inventory in fourteen bounded child processes.
      winapp-simbrief-preview  Exact Qt Photos before-and-after SimBrief preview.
      winapp-watcher-liveness  Exact Qt Watcher liveness and admission regressions.
      winapp-watcher-capacity  Opt-in hosted Watcher journal scaling benchmark.
      log-archive-capacity  Explicit 200,000-row archive capacity qualification.
      log-export-capacity  Explicit 200,000-row export capacity qualification.
      winapp-command-help  Exact Qt command discovery and offline Help regressions.
      issue-362-c1-tree-http Current-SHA disposable gallery tree diagnostics.
      winapp-qt-interactions Exact-SHA native Qt workspace and Photos benchmarks.
      winapp-frozen-installer Opt-in real Windows frozen executable and installer build.
      hosted-full  One exact-candidate PHP/runtime shard (hosted shard environment required).
      hosted-full-db  Complete exact-candidate PHP regression/runtime owner on one disposable database fixture.
      basic --changed  Lint the immutable PHP_GALLERY_SOURCE_BASE delta; evaluator/config changes expand to full tree, missing base blocks.
    TEXT);
    exit(0);
}

$root = project_root();
if ($options['local-status'] !== null) {
    require_once __DIR__ . '/audit_local_progress.php';
    try {
        $progress = PhpGallery\Audit\audit_read_local_progress($root, $options['local-status']);
        fwrite(STDOUT, json_encode($progress, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
        exit(0);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'BLOCKED ' . $exception->getMessage() . "\n");
        exit(2);
    }
}
$profiles = is_array($registry['profiles'] ?? null)
    ? $registry['profiles']
    : [];
$profile = (string) $options['profile'];
if ($options['suite'] !== null) {
    $suiteIds = [(string) $options['suite']];
    $profileLabel = 'suite:' . $options['suite'];
} else {
    if (!isset($profiles[$profile]) || !is_array($profiles[$profile])) {
        fwrite(STDERR, 'Unknown audit profile: ' . $profile . "\n");
        exit(2);
    }
    $suiteIds = array_values($profiles[$profile]);
    $profileLabel = $profile;
}
$isAuthoringProfile = $profileLabel === 'authoring';
$isLocalIntegrationProfile = $profileLabel === 'local-integration';
$isLocalFocusedProfile = $profileLabel === 'local-focused';
$tracksWorktree = $isAuthoringProfile || $isLocalIntegrationProfile || $isLocalFocusedProfile;
$localPreflightOnly = $options['local-preflight'];
$localWinAppOnly = $options['local-winapp'];
$diagnosticInventory = $options['diagnostic-inventory'];
$reuseFocused = $options['reuse-local-focused'];
if ($reuseFocused !== null && (!$isLocalFocusedProfile || $options['no_report'])) {
    fwrite(STDERR, "BLOCKED --reuse-local-focused requires a reporting local-focused invocation.\n");
    exit(2);
}
$diagnosticSelection = [];
if (($diagnosticInventory !== null && (!$isLocalIntegrationProfile || $localPreflightOnly
        || $options['no_report'] || $options['changed']))
    || ($diagnosticInventory === null && $options['diagnostic-extra'] !== null)) {
    fwrite(STDERR, "BLOCKED Diagnostic selection requires a reporting local-integration fixture run.\n");
    exit(2);
}
if ($localPreflightOnly && !$isLocalIntegrationProfile) {
    fwrite(STDERR, "BLOCKED --local-preflight requires --profile=local-integration.\n");
    exit(2);
}
if ($localWinAppOnly) {
    if ($profileLabel !== 'suite:winapp-partitioned' || PHP_OS_FAMILY !== 'Linux') {
        fwrite(STDERR, "BLOCKED --local-winapp requires the winapp-partitioned suite on Linux.\n");
        exit(2);
    }
    putenv('PHP_GALLERY_REQUIRE_QT=1');
    putenv('PHP_GALLERY_REQUIRE_PILLOW=1');
}
if ($isLocalIntegrationProfile) {
    putenv('PHP_GALLERY_BROWSER_REQUIRED=1');
    putenv('PHP_GALLERY_APACHE_REQUIRED=1');
    putenv('PHP_GALLERY_REQUIRE_QT=1');
    putenv('PHP_GALLERY_REQUIRE_PILLOW=1');
    putenv('PYTHONDONTWRITEBYTECODE=1');
    putenv('GALLERY_WORKFLOW_REQUIRED=1');
    putenv('GALLERY_WORKFLOW_BROWSER_REQUIRED=1');
}
if ($tracksWorktree) {
    // Keep optional index refreshes out of every inherited read-only Git invocation.
    putenv('GIT_OPTIONAL_LOCKS=0');
}
$delegatedToPreflight = [];
if ($options['suite'] === null) {
    // The existing central selector delegates only manifest freshness in the
    // verified disposable hosted DB context; other full audits stay complete.
    $ownership = audit_hosted_full_suite_ownership(
        $profiles,
        $profile,
        getenv() ?: [],
    );
    $suiteIds = $ownership['suites'];
    $delegatedToPreflight = $ownership['delegated_to_preflight'];
    // Only the hosted fixture job has a mandatory native FULL sibling whose
    // evidence is joined at the execution seal. Local diagnostics stay complete.
    if ($isLocalIntegrationProfile && $diagnosticInventory === null && !$localPreflightOnly
        && getenv('PHP_GALLERY_INTEGRATION_FULL_SIBLING') === '1'
        && getenv('GITHUB_ACTIONS') === 'true'
        && getenv('GITHUB_REPOSITORY') === 'klusik/PHP_gallery'
        && getenv('GITHUB_JOB') === 'hosted-qualification') {
        $suiteIds = array_values(array_diff($suiteIds, array_keys($registry['develop_integration_full_suites'])));
    }
}

if (
    $options['changed']
    && !in_array(
        $profileLabel,
        ['full', 'local-integration', 'release', 'source-contracts', 'portable', 'hosted-full', 'hosted-full-db'],
        true,
    )
) {
    $suiteIds = array_map(
        static fn(string $suite): string => (
            $suite === 'php-lint'
                ? 'php-lint-changed'
                : ($suite === 'js-lint' ? 'js-lint-changed' : $suite)
        ),
        $suiteIds,
    );
}

$knownSuites = [
    'thumbnail-batch-http',
    'issue-362-c1-tree-http',
    'winapp-qt-interactions',
    'winapp-frozen-installer',
    'thumbnail-batch',
    'gallery-request',
    'log-archive-capacity',
    'log-export-capacity',
    'php-regression',
    'php-fast',
    'packaging',
    'production-package',
    'runtime-performance',
    'mvc-boundaries',
    'source-contract-inventory',
    'python-import-policy',
    'source-documentation-changed',
    'source-headers-changed',
    'source-policy-changed',
    'node-fast',
    'node-full',
    'winapp',
    'winapp-partitioned',
    'winapp-simbrief-preview',
    'winapp-watcher-liveness',
    'winapp-watcher-capacity',
    'winapp-command-help',
    'mutation-contracts',
    'version-audit',
    'php-lint',
    'php-lint-changed',
    'js-lint',
    'js-lint-changed',
    'browser-map',
    'browser-linking',
    'website',
    'release-consistency',
    'manifest',
    'generated-source-check',
    'git-diff-check',
    'ci-workflow-contract',
    'shared-thumbnail-contracts',
    'readability-contract',
    'readability-advisory',
];
foreach ($suiteIds as $suiteId) {
    if (!in_array($suiteId, $knownSuites, true)) {
        fwrite(STDERR, 'Unknown audit suite: ' . $suiteId . "\n");
        exit(2);
    }
}
try {
    $logCapacity = \PhpGallery\Audit\audit_log_capacity_admission(
        $registry,
        $suiteIds,
        $options['suite'],
        getenv('PHP_GALLERY_AUDIT_CLASS'),
    );
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'BLOCKED ' . $exception->getMessage() . PHP_EOL);
    exit(2);
}
putenv('PHP_GALLERY_AUDIT_CLASS=' . ($logCapacity === null ? 'routine' : 'capacity'));

$startedAt = new DateTimeImmutable('now');
$startedClock = microtime(true);
$localStartedClock = $isLocalIntegrationProfile ? hrtime(true) / 1e9 : null;
$persistReports = !$options['no_report'];
$localRunId = $isLocalIntegrationProfile ? (string) getenv('PHP_GALLERY_AUDIT_LOCAL_RUN_ID') : '';
if ($localRunId !== '' && preg_match('/^local-[a-f0-9]{24}$/D', $localRunId) !== 1) {
    fwrite(STDERR, "BLOCKED Invalid disposable local audit run identity.\n");
    exit(2);
}
$runId = $localRunId !== '' ? $localRunId : $startedAt->format('Ymd-His') . '-' . getmypid();
$reportRoot = $root . '/cache/test-audit';
$runDirectory = $persistReports
    ? $reportRoot . '/' . $runId
    : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'php-gallery-audit-' . $runId;
$runMarkdownPath = $runDirectory . '/report.md';
$runJsonPath = $runDirectory . '/report.json';
$markdownPath = audit_report_path(
    $root,
    $options['report'],
    $isAuthoringProfile ? $runMarkdownPath : $reportRoot . '/latest.md',
);
$jsonPath = audit_report_path(
    $root,
    $options['json'],
    $isAuthoringProfile ? $runJsonPath : $reportRoot . '/latest.json',
);

$isBasicProfile = $profileLabel === 'basic';
$isMinimalProfile =
    $isBasicProfile
    || $isAuthoringProfile
    || in_array(
        $profileLabel,
        ['suite:packaging', 'suite:production-package', 'suite:shared-thumbnail-contracts'],
        true,
    );
$authoringEnvironment = null;
$authoringEnvironmentDuration = 0.0;
if ($isAuthoringProfile) {
    $authoringEnvironmentStarted = microtime(true);
    require_once __DIR__ . '/audit_authoring_environment.php';
    $authoringEnvironment = audit_authoring_environment($registry);
    $authoringEnvironmentDuration = microtime(true) - $authoringEnvironmentStarted;
}
$node = $authoringEnvironment === null
    ? resolve_executable('PHP_GALLERY_NODE', ['node'])
    : $authoringEnvironment['node'];
$python = $isMinimalProfile ? null : resolve_python_command();
$linuxLocalWinAppCommand = null;
$linuxHostedWinAppCommand = null;
if ($localWinAppOnly || ($profileLabel === 'suite:winapp-partitioned'
    && PHP_OS_FAMILY === 'Linux' && getenv('GITHUB_ACTIONS') === 'true'
    && getenv('PHP_GALLERY_AUDIT_WINAPP_LINUX_QT_SPLIT') === '1')) {
    try {
        $winAppEnvironment = audit_linux_winapp_command($python, $root, $localWinAppOnly);
        fwrite(STDOUT, $winAppEnvironment['observation'] . "\n");
        if ($localWinAppOnly) {
            $linuxLocalWinAppCommand = $winAppEnvironment['command'];
        } else {
            $linuxHostedWinAppCommand = $winAppEnvironment['command'];
        }
    } catch (RuntimeException $error) {
        fwrite(STDERR, 'BLOCKED Linux WinApp Qt preflight. ' . $error->getMessage() . "\n");
        exit(2);
    }
}
$git = $authoringEnvironment === null
    ? resolve_executable('PHP_GALLERY_GIT', ['git'])
    : $authoringEnvironment['git'];
if ($isAuthoringProfile && $git !== null) {
    putenv('PHP_GALLERY_GIT=' . $git);
}
if ($tracksWorktree && $persistReports) {
    try {
        if (is_link(dirname($reportRoot)) || is_link($reportRoot)) {
            throw new RuntimeException('The audit report directory must be local to the checkout.');
        }
        if ($isAuthoringProfile && $options['report'] !== null) {
            $markdownPath = audit_authoring_report_target($root, $markdownPath, $git);
        }
        if ($isAuthoringProfile && $options['json'] !== null) {
            $jsonPath = audit_authoring_report_target($root, $jsonPath, $git);
        }
        if ($isAuthoringProfile && (
            $markdownPath === $jsonPath
            || $markdownPath === $runJsonPath
            || $jsonPath === $runMarkdownPath
        )) {
            throw new RuntimeException('Markdown and JSON require distinct report destinations.');
        }
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'BLOCKED ' . $exception->getMessage() . PHP_EOL);
        exit(2);
    }
}
$runDirectoryReady = $tracksWorktree
    ? @mkdir($runDirectory, 0700, true)
    : is_dir($runDirectory) || @mkdir($runDirectory, 0775, true) || is_dir($runDirectory);
if (!$runDirectoryReady) {
    fwrite(STDERR, 'BLOCKED Unable to create audit work directory: ' . $runDirectory . PHP_EOL);
    exit(2);
}
$browser = $isMinimalProfile ? null : resolve_browser_executable();
$requestedSourceBase = trim((string) getenv('PHP_GALLERY_SOURCE_BASE'));
$authoringIdentityStarted = microtime(true);
$sourceIdentity = $tracksWorktree
    ? audit_authoring_source_identity($root, $git, $requestedSourceBase)
    : PhpGallery\Audit\audit_source_identity(
        $root,
        $git,
        $requestedSourceBase !== '' ? $requestedSourceBase : 'HEAD',
    );
$authoringIdentityDuration = microtime(true) - $authoringIdentityStarted;
$focusedNodeInputs = null;
$focusedNodeEvidence = null;
if ($isLocalFocusedProfile) {
    require_once __DIR__ . '/audit_local_plan.php';
    require_once __DIR__ . '/audit_local_integration.php';
    try {
        $base = $sourceIdentity['comparison_base'] ?? null;
        if ($sourceIdentity['blocker'] !== null || !is_string($base)
            || $sourceIdentity['untracked_paths'] !== 0 || $sourceIdentity['partially_staged_paths'] !== 0) {
            throw new RuntimeException('Require a verified comparison base and complete tracked inputs for local planning.');
        }
        $branch = run_process([$git, 'symbolic-ref', '--short', 'HEAD'], $root);
        if ($node === null || $branch['exit_code'] !== 0) {
            throw new RuntimeException('Select a working branch and Node for integration eligibility validation.');
        }
        $eligibility = run_process([$node, '--input-type=module', '-e',
            'import {validIntegrationBranch} from "./.github/scripts/integration-branches.mjs";'
            . 'process.exit(validIntegrationBranch(process.argv[1]) ? 0 : 1);',
            trim($branch['stdout'])], $root);
        if ($eligibility['exit_code'] !== 0 || $eligibility['timed_out']) {
            throw new RuntimeException('Select an eligible integration work branch before qualification.');
        }
        $develop = run_process([$git, 'rev-parse', '--verify', 'refs/remotes/origin/develop^{commit}'], $root);
        $base = trim($develop['stdout']);
        if ($develop['exit_code'] !== 0 || !preg_match('/^[a-f0-9]{40}$/D', $base)) {
            throw new RuntimeException('Fetch origin/develop before planning local qualification.');
        }
        $ancestry = run_process([$git, 'merge-base', '--is-ancestor', $base, 'HEAD'], $root);
        if ($ancestry['exit_code'] !== 0 || $ancestry['timed_out']) {
            throw new RuntimeException('Bring the working branch onto the verified develop base before qualifying it.');
        }
        // --no-renames retains both paths and exposes their membership changes.
        $delta = run_process([
            $git, 'diff', '--name-status', '-z', '--no-renames',
            '--no-ext-diff', '--ignore-submodules=none', $base, '--',
        ], $root);
        if ($delta['exit_code'] !== 0 || $delta['timed_out']) {
            throw new RuntimeException('Cannot determine the complete local qualification delta.');
        }
        $changes = PhpGallery\Audit\parse_git_name_status_z($delta['stdout']);
        if ($changes === null) {
            throw new RuntimeException('Cannot classify an incomplete local qualification delta.');
        }
        $plan = PhpGallery\Audit\audit_local_plan($changes);
        $plan['develop'] = $base;
        $plan['branch'] = trim($branch['stdout']);
        $plan['paths'] = array_column($changes, 'path');
        fwrite(STDOUT, json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
        if ($persistReports) {
            file_put_contents($runDirectory . '/local-plan.json',
                json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
        }
        if ($plan['full']) {
            throw new RuntimeException('Unclassified or shared inputs require php scripts/gallery_workflow_run.php --audit-local-integration.');
        }
        $diagnosticSelection = $plan['owners'];
        $suiteIds = [...$suiteIds, ...array_keys($diagnosticSelection)];
        if ($persistReports) {
            $focusedNodeInputs = PhpGallery\Audit\audit_focused_node_inputs($root, $node, $git, $sourceIdentity, $diagnosticSelection);
        }
        if ($reuseFocused !== null) {
            $focusedNodeEvidence = PhpGallery\Audit\audit_reuse_focused_node($root, $reuseFocused, $focusedNodeInputs);
            if ($focusedNodeEvidence === null) {
                fwrite(STDOUT, "No matching focused Node evidence. Selected cases will run fresh.\n");
            }
        }
        if (isset($diagnosticSelection['browser-map'])) {
            putenv('PHP_GALLERY_BROWSER_REQUIRED=1');
        }
    } catch (RuntimeException|InvalidArgumentException $exception) {
        fwrite(STDERR, 'BLOCKED ' . $exception->getMessage() . "\n");
        exit(2);
    }
}
if ($diagnosticInventory !== null) {
    require_once __DIR__ . '/audit_failure_inventory.php';
    try {
        $contents = is_file($diagnosticInventory) ? @file_get_contents($diagnosticInventory) : false;
        $inventory = is_string($contents) ? json_decode($contents, true, flags: JSON_THROW_ON_ERROR) : null;
        $diagnosticSelection = PhpGallery\Audit\failure_inventory_select(
            is_array($inventory) ? $inventory : [],
            $suiteIds,
            $options['diagnostic-extra'] === null ? [] : explode(',', $options['diagnostic-extra']),
            $sourceIdentity,
        );
        $priorHeads = [];
        foreach ($inventory['occurrences'] as $occurrence) {
            $head = $occurrence['source']['head_sha'] ?? null;
            if (isset($occurrence['suite']) && array_key_exists($occurrence['suite'], $diagnosticSelection)
                && in_array($occurrence['status'] ?? null, ['FAIL', 'ERROR', 'TIMEOUT', 'BLOCKED'], true)
                && is_string($head) && $head !== $sourceIdentity['head_sha']) {
                $priorHeads[$head] = true;
            }
        }
        foreach (array_keys($priorHeads) as $head) {
            // The selector has already checked the full SHA and exact base.
            $ancestry = run_process([$git, 'merge-base', '--is-ancestor', $sourceIdentity['comparison_base'], $head], $root);
            if ($ancestry['exit_code'] !== 0 || $ancestry['timed_out']) {
                throw new InvalidArgumentException('Reported candidate is unavailable or outside the verified comparison base.');
            }
        }
        $suiteIds = array_keys($diagnosticSelection);
        $profileLabel = 'local-diagnostics';
    } catch (InvalidArgumentException|JsonException $exception) {
        fwrite(STDERR, 'BLOCKED ' . $exception->getMessage() . "\n");
        exit(2);
    }
}
if ($isAuthoringProfile && !$authoringEnvironment['php_usable']) {
    $sourceIdentity['blocker'] = 'Source identity is unavailable until PHP prerequisites are met.';
}
// Child contract tools consume the same resolved immutable base as this report.
// Manual workflow callers may supply HEAD^; retain that request in the report,
// while passing its exact resolved identity across independent child processes.
if (
    is_string($sourceIdentity['comparison_base'] ?? null)
    && preg_match('/^[a-f0-9]{40}$/D', $sourceIdentity['comparison_base']) === 1
) {
    putenv('PHP_GALLERY_SOURCE_BASE=' . $sourceIdentity['comparison_base']);
}
$phpShard = null;
if (in_array(
    $profileLabel,
    ['source-contracts', 'portable', 'hosted-full', 'hosted-full-db'],
    true,
)) {
    $phpShardCount = (int) ($registry['hosted_full_php_shard_count'] ?? 0);
    $phpShard = PhpGallery\Audit\audit_hosted_parallel_owner(
        getenv() ?: [],
        $profileLabel,
        $sourceIdentity['head_sha'] ?? null,
        $sourceIdentity['comparison_base'] ?? null,
        $phpShardCount,
    );
    if (!$phpShard['valid']) {
        fwrite(
            STDERR,
            'Hosted parallel owner is not bound to this exact candidate: '
                . ($phpShard['error'] ?? 'invalid owner context')
                . "\n",
        );
        @rmdir($runDirectory);
        exit(2);
    }
    // Purpose: Assign the supported PHP 8.1 grammar parse to one hosted shard while PHP 8.5 owns shared source checks.
    // Type: integer PHP_VERSION_ID threshold.
    // Units: PHP_VERSION_ID integer.
    // Scope: hosted-full shard one on runtimes below PHP 8.5.
    // Consumers: Central audit suite selector and the source-contracts owner.
    // Rationale: The shared source owner runs on PHP 8.5; shard one on PHP 8.1 preserves the minimum-parser syntax gate without repeating it across shards.
    if (
        $profileLabel === 'hosted-full'
        && (
            $phpShard['index'] !== 1
            || PHP_VERSION_ID >= 80500
        )
    ) {
        $suiteIds = array_values(array_diff($suiteIds, ['php-lint']));
    }
}
$basicChangedLintBase =
    $profileLabel === 'basic'
    && $options['changed']
    && preg_match('/^[a-f0-9]{40}$/D', $requestedSourceBase) === 1
    && ($sourceIdentity['comparison_base'] ?? null) === $requestedSourceBase
        ? $requestedSourceBase
        : null;
$basicChangedLintRequiresBase =
    $profileLabel === 'basic' && $options['changed'];
$packagingOwnership = \PhpGallery\Audit\audit_hosted_packaging_ownership(
    $suiteIds,
    $profileLabel,
    getenv() ?: [],
    $sourceIdentity['head_sha'] ?? null,
);
$suiteIds = $packagingOwnership['suites'];
$delegatedToPackaging = $packagingOwnership['delegated_to_packaging'];
$delegatedToParallelOwners = [];
if (in_array($profileLabel, ['hosted-full', 'hosted-full-db'], true)) {
    foreach ([
        'candidate-preflight',
        'source-contracts',
        'portable',
    ] as $ownerProfile) {
        $ownerName = match ($ownerProfile) {
            'candidate-preflight' => 'candidate-preflight',
            'source-contracts' => 'shared-source-contracts',
            default => 'portable-node-winapp',
        };
        $delegatedToParallelOwners[] = [
            'owner' => $ownerName,
            'profile' => $ownerProfile,
            'candidate' => $sourceIdentity['head_sha'],
            'comparison_base' => $sourceIdentity['comparison_base'],
            'suites' => $profiles[$ownerProfile] ?? [],
        ];
    }
    $delegatedToParallelOwners[] = [
        'owner' => 'production-package',
        'profile' => null,
        'candidate' => $sourceIdentity['head_sha'],
        'comparison_base' => $sourceIdentity['comparison_base'],
        'suites' => ['production-package'],
    ];
}

$environment = $isMinimalProfile
    ? [
        [
            'component' => 'PHP',
            'status' => STATUS_PASS,
            'value' => PHP_VERSION . ' (' . PHP_BINARY . ')',
        ],
        [
            'component' => 'Node',
            'status' => $node !== null ? STATUS_PASS : STATUS_BLOCKED,
            'value' => $node !== null
                ? audit_tool_version([$node], ['--version'])
                : 'not found',
        ],
        [
            'component' => 'Git',
            'status' => $git !== null && is_dir($root . '/.git')
                ? STATUS_PASS
                : STATUS_SKIP,
            'value' => $git !== null
                ? $git
                . (is_dir($root . '/.git') ? '' : ' (no checkout metadata)')
                : 'not found',
        ],
    ]
    : [
        [
            'component' => 'PHP',
            'status' => STATUS_PASS,
            'value' => PHP_VERSION . ' (' . PHP_BINARY . ')',
        ],
        [
            'component' => 'PHP GD',
            'status' => extension_loaded('gd') ? STATUS_PASS : STATUS_BLOCKED,
            'value' => extension_loaded('gd') ? 'loaded' : 'not loaded',
        ],
        [
            'component' => 'pdo_mysql',
            'status' => extension_loaded('pdo_mysql')
                ? STATUS_PASS
                : STATUS_SKIP,
            'value' => extension_loaded('pdo_mysql') ? 'loaded' : 'not loaded',
        ],
        [
            'component' => 'Node',
            'status' => $node !== null ? STATUS_PASS : STATUS_BLOCKED,
            'value' => $node !== null
                ? audit_tool_version([$node], ['--version'])
                : 'not found',
        ],
        [
            'component' => 'Python',
            'status' => $python !== null ? STATUS_PASS : STATUS_BLOCKED,
            'value' => $python !== null
                ? audit_tool_version($python, ['--version'])
                : 'not found',
        ],
        [
            'component' => 'Git',
            'status' => $git !== null && is_dir($root . '/.git')
                ? STATUS_PASS
                : STATUS_SKIP,
            'value' => $git !== null
                ? $git
                . (is_dir($root . '/.git') ? '' : ' (no checkout metadata)')
                : 'not found',
        ],
        [
            'component' => 'Chromium browser',
            'status' => $browser !== null
                ? STATUS_PASS
                : (browser_required() ? STATUS_BLOCKED : STATUS_SKIP),
            'value' =>
                $browser
                    ?? (
                        trim((string) getenv('PHP_GALLERY_BROWSER'))
                        === 'disabled'
                            ? 'explicitly disabled by PHP_GALLERY_BROWSER'
                            : 'not found'
                    ),
        ],
    ];

$tasks = [];
$selectedSuiteIds = $suiteIds;
$localProgress = null;
$localPreflight = null;
if ($isLocalIntegrationProfile) {
    require_once __DIR__ . '/audit_local_progress.php';
    require_once __DIR__ . '/audit_local_integration.php';
    if ($persistReports) {
        $localProgress = new PhpGallery\Audit\LocalAuditProgress(
            $runDirectory, $startedAt->format(DATE_ATOM), $localStartedClock,
            $suiteIds, $sourceIdentity, $environment, $localPreflightOnly, $diagnosticInventory !== null,
        );
        fwrite(STDOUT, 'Progress: ' . relative_path($runDirectory, $root) . "/progress.json\n");
    }
    $localProgress?->start('preflight');
    $preflightStarted = microtime(true);
    $observations = [];
    $problem = null;
    $prerequisite = 'checkout';
    try {
        if ($sourceIdentity['blocker'] !== null) {
            throw new RuntimeException($sourceIdentity['blocker']);
        }
        // A diagnostic batch wholly within these independent owners does not
        // need unrelated web capabilities. Unknown owners keep the full probe.
        $independentOwners = ['browser-map', 'node-full', 'winapp-partitioned'];
        $requiresWeb = $diagnosticInventory === null || array_diff($suiteIds, $independentOwners) !== [];
        if ($requiresWeb) {
            $prerequisite = 'runtime';
            $observations = PhpGallery\Audit\audit_local_runtime($root, $node);
            $prerequisite = 'database';
            $observations[] = 'Disposable database ' . PhpGallery\Audit\audit_local_database();
            $prerequisite = 'apache';
            PhpGallery\Audit\audit_local_apache($runDirectory);
            $observations[] = 'Apache executed the PHP loopback fixture marker.';
        }
        if (($diagnosticInventory === null || in_array('winapp-partitioned', $suiteIds, true))
            && PHP_OS_FAMILY === 'Linux') {
            $prerequisite = 'native-qt';
            $winAppEnvironment = audit_linux_winapp_command($python, $root, true);
            $linuxLocalWinAppCommand = $winAppEnvironment['command'];
            $observations[] = $winAppEnvironment['observation'];
        }
        if ($diagnosticInventory === null || in_array('browser-map', $suiteIds, true)) {
            $prerequisite = 'chromium';
            PhpGallery\Audit\audit_local_browser($root, $node ?? '', $browser, $requiresWeb);
            $observations[] = 'Chromium passed the sandboxed loopback probe.';
        }
    } catch (RuntimeException|InvalidArgumentException $exception) {
        $problem = $exception->getMessage();
        $observations[] = $problem;
    }
    $browserPreflight = [];
    if ($problem !== null && $prerequisite === 'chromium') {
        require_once __DIR__ . '/audit_failure_inventory.php';
        $browserPreflight = PhpGallery\Audit\failure_inventory_browser($problem);
    }
    $preflightStatus = $problem === null ? STATUS_PASS : STATUS_BLOCKED;
    $localPreflight = task_result(
        'local-preflight', 'Local integration prerequisites', $preflightStatus,
        microtime(true) - $preflightStarted, [],
        $problem ?? 'Required local capabilities verified.',
        audit_write_log('local-preflight', $observations),
        ['problems' => $problem === null ? [] : [$problem], 'observations' => $observations],
    );
    if ($browserPreflight !== []) {
        $localPreflight['browser'] = $browserPreflight;
    }
    $localProgress?->record('preflight', $localPreflight);
    fwrite(STDOUT, '[prerequisites] ' . $preflightStatus . ' ' . $localPreflight['summary'] . "\n");
    if ($localPreflightOnly || $preflightStatus !== STATUS_PASS) {
        $exitCode = exit_code_for_status($preflightStatus);
        $localProgress?->finish($preflightStatus, $exitCode);
        if ($preflightStatus !== STATUS_PASS && getenv('GITHUB_ACTIONS') === 'true') {
            require_once __DIR__ . '/audit_failure_inventory.php';
            PhpGallery\Audit\failure_inventory_publish([
                'profile' => $profileLabel,
                'source' => $sourceIdentity,
                'environment' => $environment,
                'tasks' => [$localPreflight + [
                    'phase' => in_array($prerequisite, ['chromium', 'apache', 'native-qt'], true) ? 'startup' : 'preflight',
                    'dependency' => $prerequisite,
                    'environment_problem' => $prerequisite !== 'checkout',
                ]],
            ], relative_path($runDirectory . '/progress.json', $root));
        }
        if (!$persistReports && !audit_cleanup_authoring_reports($runDirectory)) {
            fwrite(STDERR, "BLOCKED Could not remove the local preflight scratch directory.\n");
            exit(2);
        }
        exit($exitCode);
    }
}
if ($authoringEnvironment !== null) {
    $environment = $authoringEnvironment['environment'];
    $problems = $authoringEnvironment['problems'];
    $tasks[] = task_result(
        'authoring-environment',
        'Authoring runtime prerequisites',
        $problems === [] ? STATUS_PASS : STATUS_BLOCKED,
        $authoringEnvironmentDuration,
        [],
        $problems === [] ? 'Required source-check runtimes available.' : 'Required source-check runtimes unavailable.',
        null,
        ['problems' => $problems],
    );
}
if ($tracksWorktree && $sourceIdentity['blocker'] !== null) {
    $suiteIds = [];
}
$slowChecks = [];

/**
 * Write one suite log and return its repository-relative path.
 *
 * @param string $suiteId Stable suite identifier.
 * @param list<string> $lines Ordered suite log lines.
 * @return ?string Repository-relative log path, or null when report persistence is disabled.
 */
function audit_write_log(string $suiteId, array $lines): ?string
{
    global $persistReports, $runDirectory, $root;
    if (!$persistReports) {
        return null;
    }
    $path =
        $runDirectory
        . '/'
        . preg_replace('/[^a-z0-9._-]+/i', '-', $suiteId)
        . '.log';
    write_text_file($path, implode("\n", $lines) . "\n");
    return relative_path($path, $root);
}

/**
 * Append a timed atomic check for the report's slowest-check section.
 *
 * @param string $name Human-readable check name.
 * @param float $duration Duration in seconds.
 * @return void
 */
function audit_record_slow_check(string $name, float $duration): void
{
    global $slowChecks;
    $slowChecks[] = [
        'name' => $name,
        'duration_seconds' => round($duration, 4),
    ];
}

/**
 * Run complete or curated standalone PHP regressions through the isolated worker pool.
 *
 * @param AuditPhpRegistry $registry Central child registries, extension requirements, isolation settings and mandatory child names.
 * @param string $suiteId Complete regression, fast feedback, thumbnail batch
 *     fixtures, focused gallery request paths, packaging or an explicit log capacity suite.
 * @param array{valid:bool,index:?int,total:?int,owner:?string,candidate:?string,error:?string}|null $shard Validated hosted FULL shard context, or null for an unsharded suite.
 * @return AuditPhpTask Normalized child counts, individual timed outcomes and actionable failures; missing requirements block the suite.
 */
function audit_run_php_regression(
    array $registry,
    string $suiteId = 'php-regression',
    ?array $shard = null,
): array {
    global $root, $isLocalIntegrationProfile, $diagnosticSelection;
    $started = microtime(true);
    $testDirectory = $root . '/tests';
    $label = match ($suiteId) {
        'thumbnail-batch' => 'Thumbnail batch PHP regression',
        'gallery-request' => 'Gallery request-path PHP regression',
        'php-fast' => 'PHP regression (fast)',
        'packaging' => 'Production packaging policy and smoke',
        'log-archive-capacity' => 'Admin log archive capacity',
        'log-export-capacity' => 'Admin log TXT export capacity',
        default => 'PHP regression',
    };
    if (!is_dir($testDirectory)) {
        return task_result(
            $suiteId,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'tests/ source tree is unavailable.',
            null,
            ['problems' => [
                'The tracked tests/ directory is required for source-tree regression coverage.',
            ]],
        );
    }

    $packagingNames = $registry['packaging_tests'] ?? [];
    $capacity = $registry['log_capacity_tests'][$suiteId] ?? null;
    $routineWorkloads = array_column($registry['log_capacity_tests'] ?? [], 'routine_workload', 'test');
    $files = match ($suiteId) {
        'log-archive-capacity', 'log-export-capacity' => [
            $testDirectory . '/' . $capacity['test'],
        ],
        'gallery-request' => array_map(
            static fn(string $name): string => $testDirectory . '/' . $name,
            $registry['gallery_request_tests'] ?? [],
        ),
        'thumbnail-batch' => array_map(
            static fn(string $name): string => $testDirectory . '/' . $name,
            $registry['thumbnail_batch_tests'] ?? [],
        ),
        'php-fast' => array_map(
            static fn(string $name): string => $testDirectory . '/' . $name,
            $registry['php_fast_tests'] ?? [],
        ),
        'packaging' => array_map(
            static fn(string $name): string => $testDirectory . '/' . $name,
            $packagingNames,
        ),
        default => array_values(array_filter(
            glob($testDirectory . '/*_test.php') ?: [],
            static fn(string $path): bool => !in_array(
                basename($path),
                $packagingNames,
                true,
            ),
        )),
    };
    if ($suiteId === 'php-regression' && $shard !== null) {
        if (
            ($shard['valid'] ?? false) !== true
            || !is_int($shard['index'] ?? null)
            || !is_int($shard['total'] ?? null)
        ) {
            return task_result(
                $suiteId,
                $label,
                STATUS_BLOCKED,
                0.0,
                [],
                'Hosted PHP shard context is invalid.',
            );
        }
        $selectedNames = PhpGallery\Audit\audit_partition_php_tests(
            array_map('basename', $files),
            $shard['index'],
            $shard['total'],
        );
        $files = array_map(
            static fn(string $name): string => $testDirectory . '/' . $name,
            $selectedNames,
        );
    }
    $selectedChildren = $diagnosticSelection[$suiteId] ?? null;
    if ($selectedChildren !== null) {
        $eligible = array_combine(array_map('basename', $files), $files);
        if (array_diff($selectedChildren, array_keys($eligible)) !== []) {
            return task_result($suiteId, $label, STATUS_BLOCKED, 0.0, [], 'Unknown PHP diagnostic test ID.');
        }
        $files = array_values(array_intersect_key($eligible, array_fill_keys($selectedChildren, true)));
    }
    sort($files, SORT_STRING);
    if ($files === []) {
        return task_result(
            $suiteId,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'No PHP tests were selected.',
        );
    }
    try {
        $workers = worker_count();
    } catch (InvalidArgumentException $exception) {
        return task_result(
            $suiteId,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            $exception->getMessage(),
        );
    }

    $requirements = is_array($registry['php_test_requirements'] ?? null)
        ? $registry['php_test_requirements']
        : [];
    $counts = [
        'passed' => 0,
        'failed' => 0,
        'skipped' => 0,
        'blocked' => 0,
        'total' => count($files),
    ];
    $problems = [];
    $gaps = [];
    $log = [$label . ' suite; worker limit=' . $workers];
    $jobs = [];
    $jobNames = [];
    $results = [];
    $serialCount = 0;

    foreach ($files as $file) {
        $name = basename($file);
        $requirement = is_array($requirements[$name] ?? null)
            ? $requirements[$name]
            : [];
        $missingExtensions = [];
        foreach ($requirement['extensions'] ?? [] as $extension) {
            if (!extension_loaded((string) $extension)) {
                $missingExtensions[] = (string) $extension;
            }
        }
        if (!is_file($file) || $missingExtensions !== []) {
            $reason = !is_file($file)
                ? 'Registered PHP test is missing.'
                : (string) (
                    $requirement['reason']
                    ?? 'Missing PHP extension(s): '
                    . implode(', ', $missingExtensions)
                );
            $results[$name] = [
                'exit_code' => 127,
                'blocked' => true,
                'stdout' => '',
                'stderr' => $reason,
                'timed_out' => false,
                'duration' => 0.0,
            ];
            continue;
        }
        $timeout = max(1, min(
            AUDIT_PHP_REGRESSION_MAX_TIMEOUT_SECONDS,
            (int) ($capacity['timeout'] ?? $requirement['timeout'] ?? AUDIT_PHP_COMMAND_TIMEOUT_SECONDS),
        ));
        $serial = !empty($requirement['serial']);
        $serialCount += $serial ? 1 : 0;
        $jobs[$name] = [
            'command' => $capacity === null ? [PHP_BINARY, $file] : [PHP_BINARY, $file, '--capacity'],
            'timeout' => $timeout,
            'serial' => $serial,
        ];
    }
    // Drain the parallel batch once, then retain the relative order of exclusive fixtures.
    uasort(
        $jobs,
        static fn(array $left, array $right): int => (
            $left['serial'] <=> $right['serial']
        ),
    );
    $jobNames = array_keys($jobs);
    foreach (run_process_pool($jobs, $root, $workers) as $index => $process) {
        $results[$jobNames[$index]] = $process;
    }
    // Reporting follows discovery order, never completion order; streams remain attributed to one child.
    $testResults = [];
    foreach ($files as $file) {
        $name = basename($file);
        $process = $results[$name];
        // The PHP CLI web server cannot start multiple workers on Windows.
        $windowsWorkerException = PHP_OS_FAMILY === 'Windows'
            && $name === 'autoupdate_background_http_test.php';
        $status = process_status($process, $isLocalIntegrationProfile && !$windowsWorkerException);
        audit_record_slow_check('PHP ' . $name, (float) $process['duration']);
        $output = audit_process_output($process);
        $metricRecord = \PhpGallery\Audit\parse_php_audit_metrics(
            (string) $process['stdout'],
        );
        if ($capacity !== null && $status === STATUS_PASS
            && ($metricRecord['metrics']['verified_capacity_rows'] ?? null) !== $capacity['workload']) {
            $metricRecord = array_replace($metricRecord, [
                'valid' => false,
                'error' => 'capacity-verified-row-count',
            ]);
        }
        if (!$metricRecord['valid']) {
            $status = STATUS_FAIL;
        }
        $counter = match ($status) {
            STATUS_PASS => 'passed',
            STATUS_FAIL => 'failed',
            STATUS_SKIP => 'skipped',
            default => 'blocked',
        };
        $counts[$counter]++;
        $testResult = [
            'name' => $name,
            'status' => $status,
            'exit_code' => $process['exit_code'],
            'timed_out' => $process['timed_out'],
            'duration_seconds' => round((float) $process['duration'], 4),
            'serial' => !empty($requirements[$name]['serial']),
            'environment_problem' => ($process['blocked'] ?? false) === true && is_file($file),
        ];
        if ($metricRecord['present']) {
            if ($metricRecord['valid']) {
                $testResult['metrics'] = $metricRecord['metrics'];
                $log[] =
                    '[METRICS] '
                    . $name
                    . ' '
                    . json_encode(
                        $metricRecord['metrics'],
                        JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
                    );
            } else {
                $testResult['metrics_error'] = $metricRecord['error'];
            }
        }
        $log[] =
            '['
            . $status
            . '] '
            . $name
            . ' '
            . format_duration((float) $process['duration'])
            . ' exit='
            . $process['exit_code'];
        if (in_array($status, [STATUS_FAIL, STATUS_BLOCKED], true)) {
            $reason = !$metricRecord['valid']
                ? 'malformed AUDIT_METRICS evidence ('
                . $metricRecord['error']
                . ')'
                : (
                    $process['timed_out']
                        ? 'timed out after '
                            . ($requirements[$name]['timeout'] ?? 45)
                            . ' seconds'
                        : 'exit code ' . $process['exit_code']
                );
            $problems[] =
                $name
                . ': '
                . $reason
                . '.'
                . ($status === STATUS_BLOCKED ? ' ' . trim($output) : '');
            $log[] = '[stdout] ' . rtrim($process['stdout']);
            $log[] = '[stderr] ' . rtrim($process['stderr']);
            $assertion = PhpGallery\Audit\node_failure_detail($output);
            $testResult['reason'] = $assertion === '' || $process['timed_out'] || !$metricRecord['valid']
                ? $reason : $assertion;
        }
        $testResults[] = $testResult;
        if (in_array($status, [STATUS_SKIP, STATUS_BLOCKED], true)) {
            $reason = preg_replace('/\s+/', ' ', trim($output));
            $gaps[] = $name . ': ' . $reason;
            $log[] = $reason;
        }
    }

    $status = $counts['failed'] > 0
        ? STATUS_FAIL
        : ($counts['blocked'] > 0 ? STATUS_BLOCKED : STATUS_PASS);
    $summary =
        $counts['passed']
        . ' pass / '
        . $counts['failed']
        . ' fail / '
        . $counts['skipped']
        . ' skip / '
        . $counts['blocked']
        . ' blocked';
    $logPath = audit_write_log($suiteId, $log);
    $details = [
        'problems' => $problems,
        'gaps' => $gaps,
        'workers' => $workers,
        'serial_tests' => $serialCount,
        'tests' => $testResults,
        'execution_inventory' => array_map(
            static fn(string $name): array => [
                'test' => $name,
                'classification' => $capacity === null ? 'routine' : 'capacity',
                'arguments' => array_slice($jobs[$name]['command'], 2),
                'workload' => $capacity['workload'] ?? $routineWorkloads[$name] ?? null,
            ],
            array_keys($jobs),
        ),
    ];
    if ($shard !== null) {
        $details['shard'] = [
            'index' => $shard['index'],
            'total' => $shard['total'],
            'selected_tests' => count($files),
        ];
    }
    $task = task_result(
        $suiteId,
        $label,
        $status,
        microtime(true) - $started,
        $counts,
        $summary,
        $logPath,
        $details,
    );

    // Packaging and focused gallery children are mandatory outside Actions too;
    // optional SKIPs cannot hide their required individual PASS evidence.
    if (
        (
            $capacity !== null
            || $suiteId === 'packaging'
            || $suiteId === 'gallery-request'
            || (
                $suiteId === 'php-regression'
                && getenv('GITHUB_ACTIONS') === 'true'
            )
        )
        && $status === STATUS_PASS
    ) {
        $required = $capacity !== null ? [$capacity['test']] : ($suiteId === 'packaging'
            ? $packagingNames
            : ($suiteId === 'gallery-request'
                ? $registry['gallery_request_tests'] ?? null
                : $registry['hosted_full_required_php_tests'] ?? null));
        if ($suiteId === 'php-regression' && getenv('GALLERY_WORKFLOW_REQUIRED') === '1') {
            $databaseRequired = $registry['hosted_full_required_database_php_tests'] ?? null;
            $required = is_array($required) && is_array($databaseRequired)
                ? array_merge($required, $databaseRequired) : null;
        }
        $validRequired =
            is_array($required) && array_is_list($required) && $required !== [];
        if ($validRequired) {
            $seenRequired = [];
            foreach ($required as $testName) {
                if (
                    !is_string($testName)
                    || preg_match('/^[a-z0-9_]+_test[.]php$/D', $testName) !== 1
                    || isset($seenRequired[$testName])
                ) {
                    $validRequired = false;
                    break;
                }
                $seenRequired[$testName] = true;
            }
        }
        $ownedRequired =
            $validRequired && $suiteId === 'php-regression' && $shard !== null
                ? array_values(array_intersect($required, array_map(
                    'basename',
                    $files,
                )))
                : $required;
        $missing = !$validRequired
            ? [$suiteId === 'gallery-request'
                ? 'invalid gallery_request_tests registry'
                : 'invalid hosted_full_required_php_tests registry']
            : (
                $ownedRequired === []
                    ? []
                    : missing_required_php_test_passes(
                        $task,
                        $ownedRequired,
                        $capacity === null ? null : $suiteId,
                    )
            );
        if ($missing !== []) {
            $reason =
                'Missing mandatory hosted PHP child PASS: '
                . implode(', ', $missing)
                . '.';
            $task['status'] = STATUS_BLOCKED;
            $task['summary'] .= '; ' . $reason;
            $task['details']['problems'][] = $reason;
        }
    }

    return $task;
}

/**
 * Execute compact policy/smoke coverage and build one complete verified production folder and ZIP.
 *
 * @param AuditPhpRegistry $registry Central packaging child list, mandatory outcomes and extension requirements.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array{required_owners:int,failed_owners:int},summary:string,log:?string,details:array{problems:list<string>,owners:list<AuditPhpTask|array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{builder?:AuditBuilderReport|null,problems?:list<string>}}>,builder:AuditBuilderReport|null,source:array{head_sha:?string,comparison_base:?string,requested_base:string,worktree_dirty:?bool}}} Required owner outcomes and timings; any missing or unsuccessful owner fails the complete package proof.
 */
function audit_run_production_package(array $registry): array
{
    global $root, $sourceIdentity;
    $started = microtime(true);
    $children = [audit_run_php_command(
        'packaging-freshness',
        'Production generated-state freshness',
        'scripts/prepare_candidate.php',
        ['--check'],
        180,
    )];
    $children[] = audit_run_php_regression($registry, 'packaging');
    $temporaryRoot = realpath(sys_get_temp_dir());
    if (!is_string($temporaryRoot)) {
        return task_result(
            'production-package',
            'Required production packaging',
            STATUS_BLOCKED,
            microtime(true) - $started,
            ['required_owners' => count($children) + 1, 'failed_owners' => 1],
            'The canonical temporary root is unavailable.',
            null,
            [
                'problems' => ['The canonical temporary root is unavailable.'],
                'owners' => $children,
                'builder' => null,
                'source' => $sourceIdentity,
            ],
        );
    }
    $temporary =
        $temporaryRoot
        . DIRECTORY_SEPARATOR
        . 'gallery-production-'
        . bin2hex(random_bytes(12));
    $ownsTemporary = false;
    $builderReport = null;
    $problems = [];
    try {
        if (!mkdir($temporary, 0700)) {
            throw new RuntimeException(
                'Unable to create the owned production package fixture.',
            );
        }
        $ownsTemporary = true;
        $build = run_process(
            [
                PHP_BINARY,
                $root . '/scripts/package_production.php',
                '--root=' . $root,
                '--directory=' . $temporary . '/production',
                '--zip=' . $temporary . '/production.zip',
            ],
            $root,
            180,
        );
        $builderReport = json_decode($build['stdout'], true);
        $valid =
            process_status($build) === STATUS_PASS
            && is_array($builderReport)
            && ($builderReport['schema_version'] ?? null) === 1
            && is_int($builderReport['file_count'] ?? null)
            && $builderReport['file_count'] > 0
            && is_file($temporary . '/production.zip')
            && is_dir($temporary . '/production')
            && is_string($builderReport['archive_sha256'] ?? null)
            && hash_file('sha256', $temporary . '/production.zip')
                === $builderReport['archive_sha256'];
        $log = audit_write_log('production-package-build', [audit_process_output(
            $build,
        )]);
        $children[] = task_result(
            'production-package-build',
            'Complete production folder and ZIP',
            $valid ? STATUS_PASS : STATUS_FAIL,
            (float) $build['duration'],
            [],
            $valid
                ? 'Complete folder and ZIP membership and every source-byte digest verified.'
                : 'Production builder or its retained integrity evidence failed.',
            $log,
            [
                'builder' => $builderReport,
                'problems' => $valid ? [] : [audit_process_output($build)],
            ],
        );
    } catch (Throwable $exception) {
        $problems[] = $exception->getMessage();
        $children[] = task_result(
            'production-package-build',
            'Complete production folder and ZIP',
            STATUS_FAIL,
            microtime(true) - $started,
            [],
            $exception->getMessage(),
        );
    } finally {
        // This freshly created random temporary root is the only recursive
        // cleanup target; never follow filesystem links outside that owned root.
        if ($ownsTemporary && is_dir($temporary)) {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $temporary,
                    FilesystemIterator::SKIP_DOTS,
                ),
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
            rmdir($temporary);
        }
    }
    foreach ($children as $child) {
        if (($child['status'] ?? null) !== STATUS_PASS) {
            $problems[] = $child['label'] . ': ' . $child['summary'];
        }
    }
    return task_result(
        'production-package',
        'Required production packaging',
        $problems === [] ? STATUS_PASS : STATUS_FAIL,
        microtime(true) - $started,
        [
            'required_owners' => count($children),
            'failed_owners' => count($problems),
        ],
        $problems === []
            ? 'Policy, compact smoke and complete folder/ZIP proofs passed.'
            : implode(' ', $problems),
        null,
        [
            'problems' => $problems,
            'owners' => $children,
            'builder' => $builderReport,
            'source' => $sourceIdentity,
        ],
    );
}

/**
 * Measure include phases and real route lifecycles when an owned disposable fixture is supplied.
 *
 * @param array<string,mixed> $registry Registered probes and deterministic regression ceilings.
 * @return array<string,mixed> Normalized suite result with raw clean-process metrics.
 */
function audit_run_runtime_performance(array $registry): array
{
    global $root;
    $started = microtime(true);
    $definitions = $registry['performance_probes'] ?? [];
    $metrics = [];
    $routeEvidence = null;
    $problems = [];
    $counts = [
        'passed' => 0,
        'failed' => 0,
        'blocked' => 0,
        'skipped' => 0,
        'total' => count($definitions),
    ];
    $log = [
        'Fresh-child include-only bootstrap probes; route probes below execute cms_run() and use the owned disposable database/session when available.',
    ];
    if ($definitions === []) {
        return task_result(
            'runtime-performance',
            'Runtime performance probes',
            STATUS_BLOCKED,
            0.0,
            [],
            'No bootstrap performance probes registered.',
        );
    }
    foreach ($definitions as $id => $definition) {
        $process = run_process(
            [PHP_BINARY, $root . '/scripts/audit_runtime_probe.php', $id],
            $root,
            30,
        );
        $output = audit_process_output($process);
        $metric = json_decode($process['stdout'], true);
        $status = process_status($process);
        if ($status !== STATUS_PASS || !is_array($metric)) {
            $status = $status === STATUS_BLOCKED ? STATUS_BLOCKED : STATUS_FAIL;
            $problems[] =
                $id
                . ': measurement failed, exit='
                . $process['exit_code']
                . ($process['timed_out'] ? ' (timeout)' : '')
                . '. '
                . trim($output);
        } else {
            $errors = \PhpGallery\Audit\performance_metric_problems(
                $metric,
                $id,
                $definition,
            );
            if ($errors !== []) {
                $status = STATUS_FAIL;
                foreach ($errors as $error) {
                    $problems[] = $id . ': ' . $error;
                }
            }
            // Persist valid-shaped measurements even when a ceiling fails, for later diagnosis.
            if (
                isset(
                    $metric['included_php_files'],
                    $metric['peak_memory_bytes'],
                    $metric['bootstrap_wall_ms'],
                )
            ) {
                $metric['limits'] = $definition;
                $metrics[] = $metric;
            }
        }
        $counts[match ($status) {
            STATUS_PASS => 'passed',
            STATUS_BLOCKED => 'blocked',
            default => 'failed',
        }]++;
        $log[] = '[' . $status . '] ' . $id . ' exit=' . $process['exit_code'];
        $log[] = $output;
    }
    $expectedRouteIds = [
        'robots',
        'home',
        'gallery',
        'thumb',
        'media',
        'admin',
        'admin_telemetry',
        'admin_denied',
        'admin_telemetry_denied',
        'admin_maintenance_center',
    ];
    $routeDefinitions = $registry['route_performance_probes'] ?? null;
    $definitionIds = is_array($routeDefinitions)
        ? array_keys($routeDefinitions)
        : [];
    $sortedDefinitionIds = $definitionIds;
    $sortedExpectedIds = $expectedRouteIds;
    sort($sortedDefinitionIds, SORT_STRING);
    sort($sortedExpectedIds, SORT_STRING);
    $validDefinitions =
        is_array($routeDefinitions)
        && $sortedDefinitionIds === $sortedExpectedIds;
    if ($validDefinitions) {
        foreach ($expectedRouteIds as $routeId) {
            if (!is_array($routeDefinitions[$routeId] ?? null)) {
                $validDefinitions = false;
                break;
            }
        }
    }
    $counts['total'] += count($expectedRouteIds);
    if (!$validDefinitions) {
        $counts['failed'] += count($expectedRouteIds);
        $problems[] = 'Route performance registry must define the complete expected route matrix.';
        $log[] = '[FAIL] Route performance registry is missing, malformed, or incomplete.';
    } elseif (
        getenv('GALLERY_WORKFLOW_FIXTURE') === false
        || getenv('GALLERY_WORKFLOW_FIXTURE') === ''
    ) {
        $counts['skipped'] += count($expectedRouteIds);
        $log[] = '[SKIP] Registered real route lifecycles require an explicitly owned disposable workflow fixture.';
    } else {
        $process = run_process(
            [PHP_BINARY, $root . '/scripts/audit_route_performance.php'],
            $root,
            600,
        );
        $report = json_decode($process['stdout'], true);
        $routeMetrics = is_array($report) ? $report['routes'] ?? null : null;
        $cliMetrics = is_array($report)
            ? $report['cli_reference'] ?? null
            : null;
        $baselineRoutes = is_array($report)
            ? $report['baseline_routes'] ?? null
            : null;
        $baselineCliMetrics = is_array($report)
            ? $report['baseline_cli_reference'] ?? null
            : null;
        $routeEvidence = $report;
        $routeHead = run_process(['git', 'rev-parse', 'HEAD'], $root, 10);
        $expectedObservedSha = trim((string) $routeHead['stdout']);
        $expectedBaseSha = trim((string) getenv('PHP_GALLERY_ROUTE_BASE_SHA'));
        $expectedCandidateSha = trim(
            (string) getenv('PHP_GALLERY_ROUTE_CANDIDATE_SHA'),
        );
        if ($expectedCandidateSha === '') {
            $expectedCandidateSha = $expectedObservedSha;
        }
        $baseComparisonRequired = $expectedBaseSha !== '';
        $httpMemoryScope = str_starts_with(
            (string) ($report['php_version'] ?? ''),
            '8.1.',
        )
            ? 'server-worker-high-watermark'
            : 'request';
        $validBaseIdentity = $baseComparisonRequired
            ? preg_match('/^[a-f0-9]{40,64}$/D', (string) ($report['base_sha'] ?? '')) === 1
                && ($report['baseline_observed_sha'] ?? null) === $expectedBaseSha
            : ($report['base_sha'] ?? null) === null
                && ($report['baseline_observed_sha'] ?? null) === null;
        $validEnvelope =
            is_array($report)
            && ($report['schema_version'] ?? null) === 2
            && ($report['scope'] ?? null)
                === 'disposable-mysql-cms-run-route-lifecycle'
            && ($report['status'] ?? null) === 'PASS'
            && preg_match('/^[a-f0-9]{40,64}$/D', (string) ($report['observed_sha'] ?? '')) === 1
            && preg_match('/^[a-f0-9]{40,64}$/D', (string) ($report['candidate_sha'] ?? '')) === 1
            && $validBaseIdentity
            && ($report['observed_sha'] ?? null) === $expectedObservedSha
            && ($report['candidate_sha'] ?? null) === $expectedCandidateSha
            && ($report['base_sha'] ?? null) === ($expectedBaseSha === '' ? null : $expectedBaseSha)
            && is_string($report['php_version'] ?? null)
            && is_array($report['database'] ?? null)
            && is_string($report['database']['driver'] ?? null)
            && is_string($report['database']['version'] ?? null)
            && is_array($report['fixture'] ?? null)
            && is_int($report['fixture']['gallery_count'] ?? null)
            && is_int($report['fixture']['image_count'] ?? null)
            && is_array($report['filesystem_activity'] ?? null)
            && ($report['filesystem_activity']['method'] ?? null) === 'getrusage'
            && is_bool($report['filesystem_activity']['observable'] ?? null)
            && is_string($report['filesystem_activity']['scope'] ?? null)
            && is_array($report['measurement_limits'] ?? null)
            && is_string($report['measurement_limits']['wall_time'] ?? null)
            && is_string($report['measurement_limits']['http_memory'] ?? null)
            && is_array($report['run_timing_seconds'] ?? null)
            && (is_float($report['run_timing_seconds']['candidate_route_capture'] ?? null)
                || is_int($report['run_timing_seconds']['candidate_route_capture'] ?? null))
            && is_finite($report['run_timing_seconds']['candidate_route_capture'])
            && (
                !$baseComparisonRequired
                || (
                    is_array($report['baseline_database'] ?? null)
                    && ($report['baseline_database']['version'] ?? null)
                        === ($report['database']['version'] ?? null)
                    && is_array($report['baseline_fixture'] ?? null)
                    && ($report['baseline_fixture']['gallery_count'] ?? null)
                        === ($report['fixture']['gallery_count'] ?? null)
                    && ($report['baseline_fixture']['image_count'] ?? null)
                        === ($report['fixture']['image_count'] ?? null)
                )
            );
        $validMatrix =
            process_status($process) === STATUS_PASS
            && $validEnvelope
            && is_array($routeMetrics)
            && count($routeMetrics) === count($expectedRouteIds)
            && is_array($cliMetrics)
            && array_is_list($cliMetrics)
            && count($cliMetrics) === count($expectedRouteIds)
            && (
                !$baseComparisonRequired
                || (
                    is_array($baselineRoutes)
                    && count($baselineRoutes) === count($expectedRouteIds)
                    && is_array($baselineCliMetrics)
                    && array_is_list($baselineCliMetrics)
                    && count($baselineCliMetrics) === count($expectedRouteIds)
                )
            );
        if (!$validEnvelope) {
            $problems[] = 'Real route matrix report envelope has an invalid schema, scope, or status.';
        }
        if (
            !is_array($routeMetrics)
            || !is_array($cliMetrics)
            || !array_is_list($cliMetrics)
            || (
                $baseComparisonRequired
                && (
                    !is_array($baselineRoutes)
                    || !is_array($baselineCliMetrics)
                    || !array_is_list($baselineCliMetrics)
                )
            )
        ) {
            $problems[] = 'Real route matrix must contain candidate and baseline HTTP evidence plus CLI references.';
        }
        $seen = [];
        foreach (array_merge(
            is_array($cliMetrics) ? $cliMetrics : [],
            $baseComparisonRequired && is_array($baselineCliMetrics)
                ? $baselineCliMetrics
                : [],
        ) as $metricIndex => $metric) {
            $id = is_array($metric) ? $metric['probe'] ?? '' : '';
            $baselineMetric = $baseComparisonRequired
                && $metricIndex >= count($expectedRouteIds);
            if (
                !is_string($id)
                || (!$baselineMetric && isset($seen[$id]))
                || ($baselineMetric && !isset($seen[$id]))
                || !isset($routeDefinitions[$id])
            ) {
                $validMatrix = false;
                continue;
            }
            if (!$baselineMetric) {
                $seen[$id] = true;
            }
            $errors = \PhpGallery\Audit\route_metric_problems(
                $metric,
                $id,
                $routeDefinitions[$id],
            );
            if ($errors !== []) {
                $validMatrix = false;
                foreach ($errors as $error)
                    $problems[] = $id . ': ' . $error;
            }
            $httpRoute = $baselineMetric
                ? ($baselineRoutes[$id] ?? null)
                : ($routeMetrics[$id] ?? null);
            $samples = is_array($httpRoute) ? $httpRoute['samples'] ?? null : null;
            if (
                !is_array($samples)
                || !array_is_list($samples)
                || count($samples)
                    !== AUDIT_ROUTE_HTTP_SAMPLE_COUNT
                || ($httpRoute['expected_outcome'] ?? null)
                    !== $routeDefinitions[$id]['expected_outcome']
            ) {
                $validMatrix = false;
                $problems[] = $id . ': HTTP sample set or expected outcome is missing.';
                continue;
            }
            foreach ($samples as $sampleIndex => $sample) {
                $status = is_array($sample) ? $sample['http_status'] ?? null : null;
                $outcome = is_array($sample) ? $sample['outcome'] ?? null : null;
                $paths = is_array($sample) ? $sample['included_paths'] ?? null : null;
                $expectedOutcome = $routeDefinitions[$id]['expected_outcome'];
                $statusMatches = $expectedOutcome === 'success'
                    ? is_int($status) && $status >= 200 && $status < 300
                    : in_array($status, [302, 401, 403, 404], true);
                $safePaths = is_array($paths)
                    && count(array_filter($paths, static fn(mixed $path): bool =>
                        is_string($path)
                            && !str_contains($path, '..')
                            && !str_contains($path, '\\')
                            && str_ends_with(strtolower($path), '.php')
                            && (str_starts_with($path, 'app/')
                                || $path === 'public/index.php')
                    )) === count($paths)
                    && count(array_unique($paths, SORT_STRING)) === count($paths);
                if (
                    !is_array($sample)
                    || ($sample['sample_index'] ?? null) !== $sampleIndex
                    || ($sample['temperature'] ?? null) !== ($sampleIndex === 0 ? 'first' : 'warm')
                    || !$statusMatches
                    || $outcome !== $expectedOutcome
                    || !$safePaths
                    || !array_is_list($paths)
                    || !is_int($sample['peak_memory_bytes'] ?? null)
                    || ($sample['peak_memory_scope'] ?? null) !== $httpMemoryScope
                    || (
                        $sample['peak_memory_scope'] === 'request'
                        && $sample['peak_memory_bytes'] > $routeDefinitions[$id]['max_peak_memory_bytes']
                    )
                    || !is_int($sample['query_count'] ?? null)
                    || !is_int($sample['failed_query_count'] ?? null)
                    || $sample['query_count'] < 0
                    || $sample['failed_query_count'] < 0
                    || $sample['failed_query_count'] > $sample['query_count']
                    || !is_string($sample['php_version'] ?? null)
                    || ($sample['sapi'] ?? null) !== 'cli-server'
                    || (!is_float($sample['wall_ms'] ?? null)
                        && !is_int($sample['wall_ms'] ?? null))
                    || !is_finite((float) $sample['wall_ms'])
                    || (!is_float($sample['bootstrap_ms'] ?? null)
                        && !is_int($sample['bootstrap_ms'] ?? null))
                    || !is_finite((float) $sample['bootstrap_ms'])
                    || !is_int($sample['http_status'])
                    || !is_int($sample['sample_index'])
                    || (!is_float($sample['client_elapsed_ms'] ?? null)
                        && !is_int($sample['client_elapsed_ms'] ?? null))
                    || !is_finite((float) $sample['client_elapsed_ms'])
                    || (!is_float($sample['curl_total_time_ms'] ?? null)
                        && !is_int($sample['curl_total_time_ms'] ?? null))
                    || !is_finite((float) $sample['curl_total_time_ms'])
                    || ($sample['response_contract_matches'] ?? null) !== true
                    || !is_array($sample['filesystem_activity'] ?? null)
                    || !is_bool($sample['filesystem_activity']['observable'] ?? null)
                    || (
                        ($sample['filesystem_activity']['observable'] ?? false)
                        && (
                            !is_int($sample['filesystem_activity']['read_block_operations'] ?? null)
                            || !is_int($sample['filesystem_activity']['write_block_operations'] ?? null)
                            || $sample['filesystem_activity']['read_block_operations'] < 0
                            || $sample['filesystem_activity']['write_block_operations'] < 0
                        )
                    )
                ) {
                    $validMatrix = false;
                    $problems[] = $id . ': malformed or over-budget HTTP sample ' . $sampleIndex . '.';
                }
            }
            if (!$baselineMetric) {
                $summaryMetric = array_merge($metric, $httpRoute);
                $summaryMetric['probe'] = $id;
                $summaryMetric['included_paths'] = $samples[0]['included_paths'];
                $summaryMetric['included_php_files'] = count(
                    $samples[0]['included_paths'] ?? [],
                );
                $summaryMetric['peak_memory_bytes'] = $metric['peak_memory_bytes'] ?? null;
                $summaryMetric['wall_ms'] = $httpRoute['wall_ms']['median'] ?? null;
                $summaryMetric['query_count'] = $samples[0]['query_count'] ?? null;
                $metrics[] = $summaryMetric;
            }
            $log[] = '[' . ($errors === [] ? STATUS_PASS : STATUS_FAIL)
                . '] route ' . $id
                . ' samples=' . count($samples)
                . ' files=' . count($samples[0]['included_paths'] ?? [])
                . ' peak=' . ($samples[0]['peak_memory_bytes'] ?? '?')
                . ' wall_median_ms=' . ($httpRoute['wall_ms']['median'] ?? '?');
        }
        if (count($seen) !== count($expectedRouteIds)) {
            $validMatrix = false;
        }
        if (!$validMatrix) {
            $counts['failed'] += count($expectedRouteIds);
            $problems[] = 'Real route matrix failed, was incomplete, or contained invalid/duplicate identities.';
            $log[] = audit_process_output($process);
        } else {
            $counts['passed'] += count($expectedRouteIds);
        }
    }
    $status = $counts['failed'] > 0
        ? STATUS_FAIL
        : ($counts['blocked'] > 0 ? STATUS_BLOCKED : STATUS_PASS);
    return task_result(
        'runtime-performance',
        'Runtime performance probes',
        $status,
        microtime(true) - $started,
        $counts,
        $counts['passed']
            . '/'
            . $counts['total']
            . ' measurements; '
            . $counts['skipped']
            . ' route cases skipped; wall time observational',
        audit_write_log('runtime-performance', $log),
        [
            'problems' => $problems,
            'metrics' => $metrics,
            'route_evidence' => $routeEvidence,
        ],
    );
}

/**
 * Return explicit Node test definitions for one source-tree suite.
 *
 * @param array{node_tests?:array<string,array{browser?:bool,slow?:bool,timeout?:int,temporary_output?:string,php_argument?:bool,serial?:bool,diagnostic_only?:bool}>} $registry Audit registry with explicit Node test definitions.
 * @param bool $includeSlow True to include slow deterministic tests.
 * @param bool $browserOnly True to select only the browser integration test.
 * @param bool $diagnosticsOnly True to select registry entries reserved for opt-in browser diagnostics.
 * @return array<string,array{browser?:bool,slow?:bool,timeout?:int,temporary_output?:string,php_argument?:bool,serial?:bool,diagnostic_only?:bool}> Selected Node test definitions keyed by filename.
 */
function audit_select_node_tests(
    array $registry,
    bool $includeSlow,
    bool $browserOnly = false,
    bool $diagnosticsOnly = false,
): array {
    $tests = is_array($registry['node_tests'] ?? null)
        ? $registry['node_tests']
        : [];
    return array_filter(
        $tests,
        static function (array $definition) use (
            $includeSlow,
            $browserOnly,
            $diagnosticsOnly,
        ): bool {
            $isBrowser = !empty($definition['browser']);
            if (!empty($definition['diagnostic_only']) !== $diagnosticsOnly) {
                return false;
            }
            if ($browserOnly) {
                return $isBrowser;
            }
            if ($isBrowser) {
                return false;
            }
            if (!$includeSlow && !empty($definition['slow'])) {
                return false;
            }
            return true;
        },
    );
}

/**
 * Run explicit Node regression definitions, including tests that require temporary file arguments.
 *
 * @param string $suiteId Stable suite identifier.
 * @param string $label Human-readable label.
 * @param array<string,array{browser?:bool,temporary_output?:string,timeout?:int,slow?:bool,php_argument?:bool,serial?:bool,diagnostic_only?:bool}> $definitions Registry-owned test paths and explicit invocation requirements.
 * @param ?string $node Node executable.
 * @param ?string $browser Browser executable for browser-only tests.
 * @return array<string,mixed> Normalized suite result with pass/fail/skip/blocked counts and a bounded log link.
 */
function audit_run_node_suite(
    string $suiteId,
    string $label,
    array $definitions,
    ?string $node,
    ?string $browser = null,
): array {
    global $root, $runDirectory, $isLocalIntegrationProfile, $diagnosticSelection, $profileLabel;
    $started = microtime(true);
    $selectedChildren = $diagnosticSelection[$suiteId] ?? null;
    if ($selectedChildren !== null) {
        if (array_diff($selectedChildren, array_keys($definitions)) !== []) {
            return task_result($suiteId, $label, STATUS_BLOCKED, 0.0, [], 'Unknown Node diagnostic test ID.');
        }
        $definitions = array_intersect_key($definitions, array_fill_keys($selectedChildren, true));
    }
    if ($node === null) {
        return task_result(
            $suiteId,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Node executable was not found.',
            null,
            ['problems' => [
                'Set PHP_GALLERY_NODE or install Node.js to execute JavaScript regression tests.',
            ]],
        );
    }
    if ($definitions === []) {
        return task_result(
            $suiteId,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'No registered Node tests were selected.',
        );
    }
    try {
        $workers = worker_count();
    } catch (InvalidArgumentException $exception) {
        return task_result(
            $suiteId,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            $exception->getMessage(),
        );
    }

    $counts = [
        'passed' => 0,
        'failed' => 0,
        'skipped' => 0,
        'blocked' => 0,
        'total' => count($definitions),
    ];
    $problems = [];
    $gaps = [];
    $log = [$label . '; worker limit=' . $workers];
    $requiredBrowser =
        $suiteId === 'website'
        || ($suiteId === 'browser-map' && browser_required())
        || $suiteId === 'browser-linking';
    $required = $requiredBrowser || $isLocalIntegrationProfile
        || ($profileLabel === 'portable' && $suiteId === 'node-full');
    $jobs = [];
    $outputs = [];
    $testResults = [];

    foreach ($definitions as $name => $definition) {
        $file = $root . '/tests/' . $name;
        if (!is_file($file)) {
            $counts['blocked']++;
            $problems[] = $name . ': registered file is missing.';
            $log[] = '[BLOCKED] ' . $name . ' - registered file is missing';
            $testResults[] = ['name' => $name, 'status' => STATUS_BLOCKED, 'reason' => 'Registered file is missing.'];
            continue;
        }

        $command = [$node, $file];
        $temporaryOutput = null;
        if (!empty($definition['temporary_output'])) {
            $temporaryOutput =
                $runDirectory
                . '/'
                . basename((string) $definition['temporary_output']);
            $command[] = $temporaryOutput;
        }
        if (!empty($definition['browser'])) {
            if ($browser === null) {
                $counts[$requiredBrowser ? 'blocked' : 'skipped']++;
                $reason = trim((string) getenv('PHP_GALLERY_BROWSER'))
                === 'disabled'
                    ? 'Chromium explicitly disabled by PHP_GALLERY_BROWSER'
                    : 'no Chrome/Chromium/Edge executable detected';
                $testResults[] = [
                    'name' => $name, 'status' => $requiredBrowser ? STATUS_BLOCKED : STATUS_SKIP,
                    'reason' => $reason, 'environment_problem' => true,
                ];
                $gaps[] = $name . ': ' . $reason;
                if ($requiredBrowser) {
                    $problems[] =
                        $name
                        . ': Required Chromium dependency is unavailable. '
                        . $reason;
                }
                $log[] =
                    '['
                    . ($requiredBrowser ? STATUS_BLOCKED : STATUS_SKIP)
                    . '] '
                    . $name
                    . ' - '
                    . $reason;
                continue;
            }
            $command[] = $browser;
        }
        if (!empty($definition['php_argument'])) {
            // Use the already-running PHP binary; PATH need not contain a PHP command.
            $command[] = PHP_BINARY;
        }

        $timeout = max(5, (int) ($definition['timeout'] ?? 30));
        $jobs[$name] = [
            'command' => $command,
            'timeout' => $timeout,
            'serial' => !empty($definition['serial']),
        ];
        $outputs[$name] = $temporaryOutput;
    }
    $jobNames = array_keys($jobs);
    foreach (run_process_pool($jobs, $root, $workers) as $index => $process) {
        $name = $jobNames[$index];
        $timeout = $jobs[$name]['timeout'];
        $temporaryOutput = $outputs[$name];
        $status = process_status($process, $required);
        $resultIndex = count($testResults);
        $testResults[] = [
            'name' => $name,
            'status' => $status,
            'exit_code' => $process['exit_code'],
            'timed_out' => $process['timed_out'],
            'duration_seconds' => round((float) $process['duration'], 4),
        ];
        audit_record_slow_check('Node ' . $name, (float) $process['duration']);
        $output = audit_process_output($process);
        if (preg_match_all('/^BROWSER PHASE ([a-z0-9-]+)$/m', $output, $browserPhases) > 0) {
            $testResults[$resultIndex]['phase'] = end($browserPhases[1]);
        }
        if (in_array($status, [STATUS_FAIL, STATUS_BLOCKED], true) && !empty($definitions[$name]['browser'])) {
            require_once __DIR__ . '/audit_failure_inventory.php';
            $testResults[$resultIndex]['browser'] = PhpGallery\Audit\failure_inventory_browser($output);
        }
        if ($status === STATUS_FAIL) {
            $detail = PhpGallery\Audit\node_failure_detail($output);
            $testResults[$resultIndex]['reason'] = $detail !== '' ? $detail : null;
        }
        if ($temporaryOutput !== null && is_file($temporaryOutput)) {
            @unlink($temporaryOutput);
        }

        if ($status === STATUS_BLOCKED) {
            $counts['blocked']++;
            $problems[] =
                $name
                . ': required coverage could not execute (exit='
                . $process['exit_code']
                . '). '
                . preg_replace('/\s+/', ' ', trim($output));
            $gaps[] = end($problems);
            $log[] = '[BLOCKED] ' . $name . ' exit=' . $process['exit_code'];
            $log[] = $output;
            continue;
        }
        if ($process['timed_out']) {
            $counts['failed']++;
            $problem = $name . ': timed out after ' . $timeout . ' seconds.';
            if (isset($testResults[$resultIndex]['phase'])) {
                $lastBrowserPhase = $testResults[$resultIndex]['phase'];
                if (is_string($lastBrowserPhase) && $lastBrowserPhase !== '') {
                    $problem .= ' Last browser stage: ' . $lastBrowserPhase . '.';
                }
            }
            $problems[] = $problem;
            $log[] =
                '[FAIL] '
                . $name
                . ' '
                . format_duration((float) $process['duration'])
                . ' - timeout';
            $log[] = $output;
            continue;
        }
        if ((int) $process['exit_code'] !== 0) {
            $counts['failed']++;
            $problem = $name . ': exit code ' . $process['exit_code'] . '.';
            $detail = $testResults[$resultIndex]['reason'] ?? '';
            if ($detail !== '') {
                $problem .= ' ' . $detail;
            }
            $problems[] = $problem;
            $log[] =
                '[FAIL] '
                . $name
                . ' '
                . format_duration((float) $process['duration'])
                . ' exit='
                . $process['exit_code'];
            $log[] = $output;
            continue;
        }
        if (output_is_skip($output)) {
            $counts['skipped']++;
            $skipReason = $output !== ''
                ? preg_replace('/\s+/', ' ', trim($output))
                : 'test reported SKIP';
            $gaps[] = $name . ': ' . $skipReason;
            $log[] =
                '[SKIP] '
                . $name
                . ' '
                . format_duration((float) $process['duration'])
                . (
                    $output !== ''
                        ? ' - ' . preg_replace('/\s+/', ' ', trim($output))
                        : ''
                );
            continue;
        }
        $counts['passed']++;
        $log[] =
            '[PASS] '
            . $name
            . ' '
            . format_duration((float) $process['duration']);
    }

    $status = $counts['failed'] > 0
        ? STATUS_FAIL
        : ($counts['blocked'] > 0 ? STATUS_BLOCKED : STATUS_PASS);
    if (
        $counts['passed'] === 0
        && $counts['failed'] === 0
        && $counts['blocked'] === 0
        && $counts['skipped'] > 0
    ) {
        $status = STATUS_SKIP;
    }
    $summary =
        $counts['passed']
        . ' pass / '
        . $counts['failed']
        . ' fail / '
        . $counts['skipped']
        . ' skip / '
        . $counts['blocked']
        . ' blocked';
    $logPath = audit_write_log($suiteId, $log);
    return task_result(
        $suiteId,
        $label,
        $status,
        microtime(true) - $started,
        $counts,
        $summary,
        $logPath,
        [
            'problems' => $problems,
            'gaps' => $gaps,
            'workers' => $workers,
            'tests' => $testResults,
        ],
    );
}

/**
 * Run the selected Windows companion suite and validate its named outcome report.
 *
 * @param list<string>|null $python Python executable and option prefix, or null when no usable interpreter is configured.
 * @param 'winapp'|'winapp-simbrief-preview'|'winapp-watcher-liveness'|'winapp-watcher-capacity'|'winapp-command-help' $taskId Full discovery or an exact SimBrief, Watcher or command Help selection.
 * @return array{id:'winapp'|'winapp-simbrief-preview'|'winapp-watcher-liveness'|'winapp-watcher-capacity'|'winapp-command-help',label:string,status:'PASS'|'FAIL'|'BLOCKED'|'SKIP',duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{}|array{problems:list<string>}|array{report_file:?string,report_schema_valid:bool,successful:?bool,runtime:array{python_version:string,python_implementation:string,platform:string,executable:string,suite_settings:array{start_directory:string,pattern:string,runner:string,verbosity:int}}|null,tests:list<array{id:string,status:string,reason:?string,duration_seconds:float,subtests:list<array{id:string,status:string,reason:string}>}>,fixture_errors:list<array{phase:string,id:string,reason:string}>,fixture_skips:list<array{phase:string,id:string,reason:string}>,gaps:list<string>,process:array{exit_code:?int,timed_out:bool,duration_seconds:float},result_reason:?string,problems:list<string>}} Normalized task result with explicit missing prerequisites or the validated test report and process outcome.
 */
function audit_run_winapp(?array $python, string $taskId = 'winapp'): array
{
    global $root, $runDirectory, $persistReports;
    $started = microtime(true);
    $testDirectory = $root . '/winapp/tests';
    $label = audit_suite_console_label($taskId);
    $selectedTestIds = match ($taskId) {
        'winapp-simbrief-preview' => [
            \PhpGallery\Audit\AUDIT_WINAPP_SIMBRIEF_PREVIEW_TEST_ID,
        ],
        'winapp-watcher-liveness' =>
            \PhpGallery\Audit\AUDIT_WINAPP_WATCHER_LIVENESS_TEST_IDS,
        'winapp-watcher-capacity' =>
            \PhpGallery\Audit\AUDIT_WINAPP_WATCHER_CAPACITY_TEST_IDS,
        'winapp-command-help' =>
            \PhpGallery\Audit\AUDIT_WINAPP_COMMAND_HELP_TEST_IDS,
        default => null,
    };
    $livenessPartition = getenv('PHP_GALLERY_WATCH_LIVENESS_PARTITION');
    if ($taskId === 'winapp-watcher-liveness' && $livenessPartition !== false) {
        $partitions = \PhpGallery\Audit\audit_winapp_watcher_liveness_partitions();
        if (!isset($partitions[$livenessPartition])) {
            return task_result(
                $taskId,
                $label,
                STATUS_BLOCKED,
                microtime(true) - $started,
                [],
                'The requested Watcher liveness partition is unknown.',
            );
        }
        $selectedTestIds = $partitions[$livenessPartition];
    }
    if (!is_dir($testDirectory)) {
        return task_result(
            $taskId,
            $label,
            STATUS_SKIP,
            0.0,
            [],
            'winapp/tests is not present in this source tree.',
        );
    }
    if ($python === null) {
        return task_result(
            $taskId,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Python executable was not found.',
            null,
            ['problems' => [
                'Set PHP_GALLERY_PYTHON or install Python 3 to execute WinApp regression tests.',
            ]],
        );
    }

    $reportPath = $runDirectory . '/winapp-report.json';
    $command = array_merge($python, [
        '-m',
        'scripts.audit_winapp_report',
        $reportPath,
    ]);
    $idsPath = null;
    if ($selectedTestIds !== null) {
        $idsPath = $runDirectory . '/winapp-selected-ids.json';
        if (file_put_contents($idsPath, json_encode($selectedTestIds, JSON_THROW_ON_ERROR)) === false) {
            return task_result(
                $taskId,
                $label,
                STATUS_BLOCKED,
                microtime(true) - $started,
                [],
                'Could not retain the exact selected WinApp test identities.',
            );
        }
        $command[] = '--test-ids-file=' . $idsPath;
    }
    $reportExistedBeforeRun = file_exists($reportPath);
    $timeoutSeconds = $selectedTestIds !== null
        ? AUDIT_WINAPP_NATIVE_TIMEOUT_SECONDS
        : AUDIT_WINAPP_TIMEOUT_SECONDS;
    $process = run_process($command, $root, $timeoutSeconds);
    audit_record_slow_check(
        'Python WinApp unittest discovery',
        (float) $process['duration'],
    );
    $output = audit_process_output($process);
    $logPath = audit_write_log($taskId, [
        $label,
        $output,
    ]);
    $reportProduced = !$reportExistedBeforeRun && is_file($reportPath);
    $reportContents = $reportProduced ? file_get_contents($reportPath) : false;
    $evaluated = audit_evaluate_winapp_report(
        is_string($reportContents) ? $reportContents : null,
        [
            'exit_code' => is_int($process['exit_code'] ?? null)
                ? $process['exit_code']
                : null,
            'timed_out' => (bool) ($process['timed_out'] ?? false),
            'duration_seconds' => (float) ($process['duration'] ?? 0.0),
        ],
        false,
        false,
        false,
        $selectedTestIds,
    );
    $adapterReportPath = $persistReports && $reportProduced
        ? relative_path($reportPath, $root)
        : null;
    if (!$persistReports && $reportProduced) {
        @unlink($reportPath);
    }
    if (!$persistReports && $idsPath !== null) {
        @unlink($idsPath);
    }
    $details = [
        'report_file' => $adapterReportPath,
        'report_schema_valid' => $evaluated['valid'],
        'successful' => $evaluated['successful'],
        'runtime' => $evaluated['runtime'],
        'tests' => $evaluated['tests'],
        'fixture_errors' => $evaluated['fixture_errors'],
        'fixture_skips' => $evaluated['fixture_skips'],
        'gaps' => $evaluated['gaps'],
        'process' => $evaluated['process'],
        'result_reason' => $evaluated['reason'],
    ];
    $status = $evaluated['status'];
    $counts = $evaluated['counts'];
    $summary =
        $counts['total']
        . ' tests: '
        . $counts['passed']
        . ' pass / '
        . $counts['failed']
        . ' fail / '
        . $counts['errors']
        . ' error ('
        . $counts['fixture_errors']
        . ' fixture) / '
        . $counts['skipped']
        . ' skip / '
        . $counts['subtest_skips']
        . ' subtest skip / '
        . $counts['fixture_skips']
        . ' fixture skip / '
        . $counts['expected_failures']
        . ' expected failure / '
        . $counts['unexpected_successes']
        . ' unexpected success';
    if (!$evaluated['valid']) {
        $summary = 'Structured WinApp report unavailable or invalid.';
    }
    if ($selectedTestIds !== null && $status === STATUS_PASS
        && $counts['passed'] !== count($selectedTestIds)) {
        $status = STATUS_FAIL;
        $summary = 'The exact selected WinApp cases did not all pass.';
        $evaluated['problems'][] = $summary;
    }
    return task_result(
        $taskId,
        $label,
        $status,
        microtime(true) - $started,
        $counts,
        $summary,
        $logPath,
        array_merge($details, ['problems' => $evaluated['problems']]),
    );
}

/**
 * Validate and project only safe identifiers from the optional coordinator checkpoint.
 * @param array<string,mixed>|null $progress Decoded sidecar JSON, or null when absent/malformed.
 * @return array{phase:string,last_started_child:?array{id:string,status:string,report_file:?string,log_file:?string,exit_code:?int,report_present:?bool,report_valid:?bool,coverage_complete:?bool},completed_children:list<array{id:string,status:string,report_file:?string,log_file:?string,exit_code:?int,report_present:?bool,report_valid:?bool,coverage_complete:?bool}>}|null Safe summary fields only; malformed evidence remains unavailable.
 */
function audit_winapp_partition_progress(?array $progress): ?array
{
    $phases = [
        'discovering', 'partition-planning', 'baseline-inventory',
        'partition-ready', 'partition-child-running',
        'partition-child-complete', 'aggregate-report-written',
        'baseline-inventory-verification', 'complete',
        'coordinator-error', 'windows-collection',
    ];
    $statuses = ['running', 'completed', 'timed_out', 'outcome_unknown'];
    if (!is_array($progress)
        || ($progress['schema_version'] ?? null) !== 1
        || !in_array($progress['phase'] ?? null, $phases, true)) {
        return null;
    }
    $normalizeChild = static function (mixed $child, bool $isCompleted) use ($statuses): ?array {
        if (!is_array($child)
            || !is_string($child['id'] ?? null)
            || !is_string($child['status'] ?? null)
            || !in_array($child['status'], $statuses, true)
            || ($isCompleted && !in_array($child['status'], ['completed', 'timed_out'], true))) {
            return null;
        }
        $id = $child['id'];
        if (!in_array($id, [
            'canonical-discovery', 'baseline-inventory',
            'baseline-inventory-verification', 'windows-collection',
        ], true) && preg_match('/^partition-[1-9][0-9]*$/D', $id) !== 1) {
            return null;
        }
        $reportFile = $child['report_file'] ?? null;
        $logFile = $child['log_file'] ?? null;
        $exitCode = $child['exit_code'] ?? null;
        $reportPresent = $child['report_present'] ?? null;
        $reportValid = $child['report_valid'] ?? null;
        $coverageComplete = $child['coverage_complete'] ?? null;
        if (($reportFile !== null && (!is_string($reportFile)
                || preg_match('/^(?:partition-[1-9][0-9]*-report\.json|winapp-baseline-inventory\.json|winapp-partitioned-report\.json)$/D', $reportFile) !== 1))
            || ($logFile !== null && (!is_string($logFile)
                || preg_match('/^partition-[1-9][0-9]*\.log$/D', $logFile) !== 1))
            || ($exitCode !== null && !is_int($exitCode))
            || ($reportPresent !== null && !is_bool($reportPresent))
            || ($reportValid !== null && !is_bool($reportValid))
            || ($coverageComplete !== null && !is_bool($coverageComplete))) {
            return null;
        }
        return [
            'id' => $id,
            'status' => $child['status'],
            'report_file' => $reportFile,
            'log_file' => $logFile,
            'exit_code' => $exitCode,
            'report_present' => $reportPresent,
            'report_valid' => $reportValid,
            'coverage_complete' => $coverageComplete,
        ];
    };
    $lastChild = $progress['last_started_child'] ?? null;
    if ($lastChild !== null && !is_array($normalizeChild($lastChild, false))) {
        return null;
    }
    $completed = $progress['completed_children'] ?? [];
    if (!is_array($completed) || !array_is_list($completed)
        || count($completed) > \PhpGallery\Audit\AUDIT_WINAPP_PARTITION_COUNT) {
        return null;
    }
    $normalizedCompleted = [];
    foreach ($completed as $child) {
        $normalized = $normalizeChild($child, true);
        if ($normalized === null) {
            return null;
        }
        $normalizedCompleted[] = $normalized;
    }
    return [
        'phase' => $progress['phase'],
        'last_started_child' => $lastChild === null
            ? null
            : $normalizeChild($lastChild, false),
        'completed_children' => $normalizedCompleted,
    ];
}

/**
 * Run complete WinApp discovery or an explicitly scoped Windows segment.
 *
 * The Linux local integration profile uses the verified CI display and
 * process split. QtBackendTests keeps its eight exact selected-ID groups.
 *
 * @param list<string>|null $python Python executable and option prefix, or null when unavailable.
 * @return array{id:'winapp-partitioned',label:string,status:'PASS'|'FAIL'|'BLOCKED'|'SKIP',duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{}|array{problems:list<string>}|array{report_file:?string,progress_file:?string,progress_snapshot:array{phase:string,last_started_child:?array{id:string,status:string,report_file:?string,log_file:?string,exit_code:?int,report_present:?bool,report_valid:?bool,coverage_complete:?bool},completed_children:list<array{id:string,status:string,report_file:?string,log_file:?string,exit_code:?int,report_present:?bool,report_valid:?bool,coverage_complete:?bool}>}|null,report_schema_valid:bool,successful:?bool,runtime:array{python_version:string,python_implementation:string,platform:string,executable:string,suite_settings:array{start_directory:string,pattern:string,runner:string,verbosity:int}}|null,tests:list<array{id:string,status:string,reason:?string,duration_seconds:float,subtests:list<array{id:string,status:string,reason:string}>}>,fixture_errors:list<array{phase:string,id:string,reason:string}>,fixture_skips:list<array{phase:string,id:string,reason:string}>,partition_processes:list<array{partition:int,test_count:int,exit_code:?int,timed_out:bool,duration_seconds:float,report_present:bool,report_valid:bool,report_successful:?bool,coverage_complete:bool,expected_test_ids:list<string>,observed_test_ids:list<string>}>,partition_proof:array{partition_count:int,complete:bool,exact_union:bool,expected_test_ids:list<string>,observed_test_ids:list<string>,total_duration_seconds:int|float,delegated_test_ids?:list<string>,canonical_test_ids?:list<string>,windows_segment?:'first'|'second'}|null,delegated_test_ids:list<string>,canonical_test_ids:list<string>,gaps:list<string>,process:array{exit_code:?int,timed_out:bool,duration_seconds:float},result_reason:?string,problems:list<string>}} Complete-suite or explicitly partial segment outcomes, with an optional non-authoritative phase and child checkpoint.
 */
function audit_run_winapp_partitioned(?array $python): array
{
    global $root, $runDirectory, $persistReports, $isLocalIntegrationProfile;
    global $linuxLocalWinAppCommand, $linuxHostedWinAppCommand;
    $started = microtime(true);
    $id = 'winapp-partitioned';
    $label = 'WinApp complete Qt regression (fourteen bounded partitions)';
    $windowsMode = getenv('PHP_GALLERY_AUDIT_WINAPP_WINDOWS_MODE');
    if ($windowsMode === '') {
        $windowsMode = false;
    }
    if ($windowsMode !== false) {
        $allowedWindowsModes = ['first', 'second', 'collect'];
        if (
            PHP_OS_FAMILY !== 'Windows'
            || getenv('GITHUB_ACTIONS') !== 'true'
            || !in_array($windowsMode, $allowedWindowsModes, true)
        ) {
            return task_result(
                $id,
                $label,
                STATUS_BLOCKED,
                0.0,
                [],
                'Windows partition mode is invalid for this audit scope.',
                null,
                ['problems' => [
                    'PHP_GALLERY_AUDIT_WINAPP_WINDOWS_MODE accepts first, second, or collect only for the ordinary suite on Windows.',
                ]],
            );
        }
        $label = match ($windowsMode) {
            'first' => 'WinApp Windows diagnostic segment 1/2 (canonical partitions 1–6; partial scope)',
            'second' => 'WinApp Windows diagnostic segment 2/2 (canonical partitions 7–14; partial scope)',
            'collect' => 'WinApp Windows collected full regression (fourteen canonical partitions)',
        };
    }
    if (!is_dir($root . '/winapp/tests')) {
        return task_result(
            $id,
            $label,
            STATUS_SKIP,
            0.0,
            [],
            'winapp/tests is not present in this source tree.',
        );
    }
    if ($python === null) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Python executable was not found.',
            null,
            ['problems' => [
                'Set PHP_GALLERY_PYTHON or install Python 3 to run WinApp partitions.',
            ]],
        );
    }

    $reportPath = $runDirectory . '/' . $id . '-report.json';
    $progressPath = $runDirectory . '/' . $id . '-progress.json';
    $partitionTimeoutSeconds = $isLocalIntegrationProfile
        ? AUDIT_WINAPP_NATIVE_TIMEOUT_SECONDS
        : AUDIT_WINAPP_TIMEOUT_SECONDS;
    if ($linuxLocalWinAppCommand !== null) {
        $partitionTimeoutSeconds = \PhpGallery\Audit\AUDIT_WINAPP_LOCAL_LINUX_PARTITION_SECONDS;
    }
    $command = array_merge($linuxLocalWinAppCommand ?? $linuxHostedWinAppCommand ?? $python, [
        '-m', 'scripts.audit_winapp_partitioned', $reportPath,
        (string) \PhpGallery\Audit\AUDIT_WINAPP_PARTITION_COUNT,
        (string) $partitionTimeoutSeconds,
    ]);
    if ($linuxLocalWinAppCommand !== null) {
        $command[] = \PhpGallery\Audit\AUDIT_WINAPP_LINUX_LOCAL_MODE;
    }
    if ($windowsMode !== false) {
        $command[] = match ($windowsMode) {
            'first' => '--windows-first',
            'second' => '--windows-second',
            'collect' => '--windows-collect',
        };
    }
    $reportExistedBeforeRun = file_exists($reportPath);
    $process = run_process(
        $command,
        $root,
        $linuxLocalWinAppCommand === null
            ? AUDIT_WINAPP_PARTITIONED_TIMEOUT_SECONDS
            : AUDIT_WINAPP_LOCAL_LINUX_COORDINATOR_SECONDS,
    );
    $output = audit_process_output($process);
    $logPath = audit_write_log($id, [$label, $output]);
    $reportProduced = !$reportExistedBeforeRun && is_file($reportPath);
    $reportContents = $reportProduced ? file_get_contents($reportPath) : false;
    $progressContents = is_file($progressPath)
        ? file_get_contents($progressPath)
        : false;
    $progressDecoded = is_string($progressContents)
        && strlen($progressContents) <= AUDIT_WINAPP_PROGRESS_REPORT_MAX_BYTES
        ? json_decode($progressContents, true)
        : null;
    $progressSnapshot = audit_winapp_partition_progress($progressDecoded);
    $evaluated = audit_evaluate_winapp_report(
        is_string($reportContents) ? $reportContents : null,
        [
            'exit_code' => is_int($process['exit_code'] ?? null)
                ? $process['exit_code']
                : null,
            'timed_out' => (bool) ($process['timed_out'] ?? false),
            'duration_seconds' => (float) ($process['duration'] ?? 0.0),
        ],
        false,
        true,
        false,
        null,
        $windowsMode === 'first'
            ? \PhpGallery\Audit\AUDIT_WINAPP_WINDOWS_FIRST_SEGMENT_PARTITION_COUNT
            : ($windowsMode === 'second'
                ? \PhpGallery\Audit\AUDIT_WINAPP_WINDOWS_SECOND_SEGMENT_PARTITION_COUNT
                : null),
        in_array($windowsMode, ['first', 'second'], true)
            ? $windowsMode
            : null,
    );
    $adapterReportPath = $persistReports && $reportProduced
        ? relative_path($reportPath, $root)
        : null;
    if (!$persistReports && $reportProduced) {
        @unlink($reportPath);
    }
    if (!$persistReports && is_file($progressPath)) {
        @unlink($progressPath);
    }
    $counts = $evaluated['counts'];
    $partitionLabel = match ($windowsMode) {
        'first' => 'PARTIAL: canonical Windows partitions 1–6',
        'second' => 'PARTIAL: canonical Windows partitions 7–14',
        'collect' => 'all fourteen collected canonical partition children',
        default => 'fourteen partition children',
    };
    $summary = $counts['total'] . ' tests across ' . $partitionLabel . ': '
        . $counts['passed'] . ' pass / ' . $counts['failed'] . ' fail / '
        . $counts['errors'] . ' error / ' . $counts['skipped'] . ' skip.';
    if (is_array($evaluated['partition_proof'])) {
        $summary .= ' Coordinator elapsed '
            . number_format(
                (float) $evaluated['partition_proof']['total_duration_seconds'],
                2,
                '.',
            ) . ' seconds.';
    }
    if (!$evaluated['valid']) {
        $summary = 'Partitioned WinApp structured report unavailable or invalid.';
    }
    if ($evaluated['status'] !== STATUS_PASS && is_array($progressSnapshot)) {
        $summary .= ' Coordinator checkpoint: '
            . $progressSnapshot['phase'] . '.';
        $lastChild = $progressSnapshot['last_started_child'];
        if (is_array($lastChild)) {
            $summary .= ' Last started '
                . $lastChild['id'] . ' (' . $lastChild['status'] . ')';
            if (is_int($lastChild['exit_code'])) {
                $summary .= ' exit ' . $lastChild['exit_code'];
            }
            if (is_string($lastChild['log_file'])) {
                $summary .= '; log ' . $lastChild['log_file'];
            }
            if (is_string($lastChild['report_file'])) {
                $summary .= '; report ' . $lastChild['report_file'];
            }
            $summary .= '.';
        }
        $summary .= ' '
            . count($progressSnapshot['completed_children'])
            . ' child process(es) have completed.';
    }
    return task_result(
        $id,
        $label,
        $evaluated['status'],
        microtime(true) - $started,
        $counts,
        $summary,
        $logPath,
        [
            'report_file' => $adapterReportPath,
            'progress_file' => $persistReports && is_array($progressSnapshot)
                ? relative_path($progressPath, $root)
                : null,
            'progress_snapshot' => $progressSnapshot,
            'report_schema_valid' => $evaluated['valid'],
            'successful' => $evaluated['successful'],
            'runtime' => $evaluated['runtime'],
            'tests' => $evaluated['tests'],
            'fixture_errors' => $evaluated['fixture_errors'],
            'fixture_skips' => $evaluated['fixture_skips'],
            'partition_processes' => $evaluated['partition_processes'],
            'partition_proof' => $evaluated['partition_proof'],
            'delegated_test_ids' => $evaluated['partition_proof']['delegated_test_ids'] ?? [],
            'canonical_test_ids' => $evaluated['partition_proof']['canonical_test_ids'] ?? [],
            'gaps' => $evaluated['gaps'],
            'process' => $evaluated['process'],
            'result_reason' => $evaluated['reason'],
            'problems' => $evaluated['problems'],
        ],
    );
}


/**
 * Run one exact-SHA native Qt interaction benchmark through the audit runner.
 *
 * @param list<string>|null $python Resolved Python command, or null if unavailable.
 * @return array{id:string,label:string,status:'PASS'|'FAIL'|'BLOCKED',duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems:list<string>,report_file?:string,report_status?:'PASS'|'FAIL'|'BLOCKED'}} Normalized Qt interaction result.
 */
function audit_run_winapp_qt_interactions(?array $python): array
{
    global $root, $runDirectory, $sourceIdentity;
    $id = 'winapp-qt-interactions';
    $protocol = trim((string) getenv('PHP_GALLERY_QT_PERF_PROTOCOL'));
    $scenarios = [
        'issue_445_qt_shell' => [
            'issue_445_qt_shell_benchmark.py', 'qt-shell-representative',
            'Workspace, Watcher and Import Qt interactions', 'issue-445-qt-shell',
        ],
        'issue_445_qt_photos_interactions' => [
            'issue_445_qt_photos_interactions.py', 'qt-photos-interactions',
            'Photos and Lightbox Qt interactions', 'issue-445-qt-photos-interactions',
        ],
    ];
    $scenario = $scenarios[$protocol] ?? null;
    $label = is_array($scenario) ? $scenario[2] : 'Native Qt interaction benchmark';
    if ($python === null) {
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [],
            'Python executable was not found.', null,
            ['problems' => ['Set PHP_GALLERY_PYTHON or install Python 3.']]);
    }
    $candidate = trim((string) (getenv('PHP_GALLERY_ISSUE_445_CANDIDATE') ?: getenv('GITHUB_SHA')));
    if ($scenario === null || preg_match('/^[a-f0-9]{40}$/D', $candidate) !== 1
        || $candidate !== ($sourceIdentity['head_sha'] ?? null)) {
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [],
            'A supported Qt scenario and exact checked-out candidate SHA are required.', null,
            ['problems' => ['The Qt interaction request does not match the hosted source.']]);
    }
    [$driver, $expectedStage, $label, $outputDirectory] = $scenario;
    $reportPath = $runDirectory . '/' . $outputDirectory . '/report.json';
    $process = run_process(array_merge($python, [
        $root . '/tools/perf/' . $driver, '--output', $reportPath,
        '--source-sha', $candidate,
    ]), $root, AUDIT_WINAPP_QT_INTERACTIONS_TIMEOUT_SECONDS);
    $report = is_file($reportPath)
        ? json_decode((string) file_get_contents($reportPath), true) : null;
    $output = audit_process_output($process);
    $log = audit_write_log($id, ['Candidate: ' . $candidate, $output]);
    $valid = is_array($report)
        && ($report['schema_version'] ?? null) === 1
        && in_array($report['status'] ?? null, ['PASS', 'FAIL', 'BLOCKED'], true)
        && ($report['stage'] ?? null) === $expectedStage
        && ($report['source_sha'] ?? null) === $candidate;
    if (!$valid) {
        $message = !is_file($reportPath)
            ? 'Qt interaction benchmark did not produce report.json.'
            : 'Qt interaction report is invalid or does not match the exact candidate.';
        return task_result($id, $label, STATUS_FAIL, (float) $process['duration'], [],
            $message, $log, ['problems' => [$message, $output],
                'report_file' => relative_path($reportPath, $root)]);
    }
    $reportStatus = $report['status'];
    $status = $reportStatus === 'BLOCKED' ? STATUS_BLOCKED
        : ($reportStatus === 'PASS' ? STATUS_PASS : STATUS_FAIL);
    if (process_status($process) !== STATUS_PASS && $status === STATUS_PASS) {
        $status = STATUS_FAIL;
    }
    $reason = trim((string) ($report['summary'] ?? $report['failure'] ?? ''));
    if ($reason === '') {
        $reason = $reportStatus === 'PASS' ? 'Qt interaction report validated.'
            : 'Qt interaction report returned ' . $reportStatus . '.';
    }
    return task_result($id, $label, $status, (float) $process['duration'], [],
        $reason, $log, ['problems' => $status === STATUS_PASS ? [] : [$reason, $output],
            'report_file' => relative_path($reportPath, $root),
            'report_status' => $reportStatus]);
}

/**
 * Return the patch number used only by the disposable frozen-update successor.
 *
 * @param string $version Canonical major.minor.patch candidate build version.
 * @return string The next patch version, validated by the isolated compiler.
 */
function audit_winapp_update_successor_version(string $version): string
{
    [$major, $minor, $patch] = explode('.', $version);
    return $major . '.' . $minor . '.' . ((int) $patch + 1);
}

/**
 * Verify a retained candidate installer and exact matching build descriptor.
 *
 * @param string $artifactRoot Root of the exact-source frozen-build artifacts.
 * @param string $version Expected WinApp version in the filename and descriptor.
 * @return array{path:string,sha256:string}|null Exact verified pair identity or null if absent or inconsistent.
 */
function audit_winapp_update_artifact(string $artifactRoot, string $version): ?array
{
    $filename = 'PHPGalleryUploader-' . $version . '-Setup.exe';
    $matches = glob($artifactRoot . '/*/winapp-frozen-installer/' . $filename);
    if (!is_array($matches) || count($matches) !== 1) {
        return null;
    }
    $path = $matches[0];
    $descriptorPath = dirname($path) . '/winapp-update.json';
    $descriptor = is_file($descriptorPath)
        ? json_decode((string) file_get_contents($descriptorPath), true)
        : null;
    $assets = is_array($descriptor) ? ($descriptor['assets'] ?? null) : null;
    $asset = is_array($assets) && count($assets) === 1 ? ($assets[0] ?? null) : null;
    $digest = hash_file('sha256', $path);
    if (
        !is_array($asset)
        || ($asset['name'] ?? null) !== $filename
        || ($asset['version'] ?? null) !== $version
        || ($asset['size'] ?? null) !== filesize($path)
        || !is_string($digest)
        || ($asset['sha256'] ?? null) !== $digest
    ) {
        return null;
    }
    return ['path' => $path, 'sha256' => $digest];
}

/**
 * Verify required installed-UI upgrade evidence and the legacy first-hop outcome.
 *
 * @param array{published?:array<string,scalar|null>,first_hop?:array<string,scalar|list<string>|null>,graceful?:array<string,scalar|list<string>|null>,forced?:array<string,scalar|list<string>|null>}|string|int|float|bool|null $live Decoded live update report section or invalid JSON scalar.
 * @param string $targetVersion Version of the exact source's frozen installer.
 * @param string $targetDigest SHA-256 of the exact source's frozen installer.
 * @param string $successorVersion Test-only next patch version.
 * @param string $successorDigest SHA-256 of the test-only successor installer.
 * @return bool Whether both corrected journeys and the separately classified published first hop are proven.
 */
function audit_winapp_live_update_passed(
    mixed $live,
    string $targetVersion,
    string $targetDigest,
    string $successorVersion,
    string $successorDigest,
): bool {
    if (!is_array($live)) {
        return false;
    }
    $published = $live['published'] ?? null;
    $firstHop = $live['first_hop'] ?? null;
    if (
        !is_array($published)
        || ($published['version'] ?? null) !== '2.4.0'
        || ($published['tag'] ?? null) !== 'v_1.14.0'
        || ($published['commit'] ?? null) !== 'acf00de51d714a525b68d8a5bf8f54c397dbc94b'
        || ($published['sha256'] ?? null) !== 'c14ccf330c890f5b9b0b132f1e07f3d1cbb26beaecd6e49062be5eb025c41f15'
        || !is_array($firstHop)
        || ($firstHop['from'] ?? null) !== $published['version']
        || ($firstHop['to'] ?? null) !== $targetVersion
        || ($firstHop['installer_sha256'] ?? null) !== $targetDigest
    ) {
        return false;
    }
    $journeys = [
        [$live['graceful'] ?? null, $targetVersion, $successorVersion, $successorDigest, false],
        [$live['forced'] ?? null, $targetVersion, $successorVersion, $successorDigest, true],
    ];
    if (($firstHop['status'] ?? null) === 'PASS') {
        $journeys[] = [$firstHop, $published['version'], $targetVersion, $targetDigest, false];
    } elseif (
        ($firstHop['status'] ?? null) !== 'LEGACY_SHUTDOWN_REFUSAL'
        || !in_array($firstHop['reason'] ?? null, [
            'shutdown_open_process_failed', 'shutdown_wait_failed',
            'shutdown_path_query_failed', 'shutdown_pid_unverified',
            'shutdown_snapshot_failed', 'shutdown_enumeration_failed',
        ], true)
    ) {
        return false;
    }
    foreach ($journeys as [$journey, $from, $to, $digest, $forced]) {
        if (
            !is_array($journey)
            || ($journey['status'] ?? null) !== 'PASS'
            || ($journey['from'] ?? null) !== $from
            || ($journey['to'] ?? null) !== $to
            || ($journey['installer_sha256'] ?? null) !== $digest
            || ($journey['force_quit'] ?? null) !== $forced
            || ($journey['actual_ui_handoff'] ?? null) !== true
            || ($journey['automatic_relaunch'] ?? null) !== true
            || ($journey['normal_close'] ?? null) !== true
            || ($journey['profile_preserved'] ?? null) !== true
        ) {
            return false;
        }
    }
    return true;
}

/**
 * Verify real installed updates against the exact staged candidate setup.
 *
 * @param non-empty-list<string> $python Resolved hosted Python command.
 * @param string $candidate Exact current source SHA admitted by the parent audit.
 * @param string $targetArtifactDirectory Directory containing the candidate setup artifact.
 * @return array{id:string,label:string,status:'PASS'|'FAIL'|'BLOCKED',duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems:list<string>,artifact_directory?:string}} Installed journey result and sanitized evidence directory.
 */
function audit_run_winapp_update_qualification(
    array $python,
    string $candidate,
    string $targetArtifactDirectory,
): array {
    global $root, $runDirectory;
    $id = 'winapp-frozen-installer';
    $label = 'Real Windows WinApp upgrade qualification';
    $targetVersion = trim((string) file_get_contents($root . '/winapp/VERSION'));
    if (preg_match('/^\d+\.\d+\.\d+$/D', $targetVersion) !== 1) {
        $message = 'The tracked WinApp target version is invalid.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }
    $target = audit_winapp_update_artifact($targetArtifactDirectory, $targetVersion);
    if ($target === null) {
        $message = 'The exact candidate setup and descriptor must agree before upgrade qualification.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }
    $targetSetup = $target['path'];
    $requiresLiveUpdate = getenv('PHP_GALLERY_LIVE_UPDATE_QUALIFICATION') === '1';
    $successorVersion = audit_winapp_update_successor_version($targetVersion);
    $successor = $requiresLiveUpdate
        ? audit_winapp_update_artifact($targetArtifactDirectory, $successorVersion)
        : null;
    if ($requiresLiveUpdate && $successor === null) {
        $message = 'The test-only successor setup and descriptor must agree before live qualification.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }

    $artifactDirectory = $runDirectory . '/winapp-update-qualification';
    if (!mkdir($artifactDirectory)) {
        $message = 'Unable to create the sanitized upgrade evidence directory.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }
    $work = sys_get_temp_dir() . '/php-gallery-winapp-upgrade-' . basename($runDirectory);
    $report = $artifactDirectory . '/report.json';
    $command = array_merge($python, [
        $root . '/winapp/qualify_installer_updates.py',
        '--target-installer', $targetSetup,
        '--target-version', $targetVersion,
        '--source-sha', $candidate,
        '--work', $work,
        '--report', $report,
    ]);
    if ($successor !== null) {
        array_push(
            $command, '--successor-installer', $successor['path'],
            '--successor-version', $successorVersion,
        );
    }
    $process = run_process($command, $root, AUDIT_WINAPP_UPDATE_QUALIFICATION_TIMEOUT_SECONDS);
    $output = audit_process_output($process);
    $log = audit_write_log($id, [
        'Candidate SHA: ' . $candidate,
        'Target setup SHA-256: ' . $target['sha256'],
        $output,
    ]);
    $evidence = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;
    $status = process_status($process);
    $currentTargetSha256 = hash_file('sha256', $targetSetup);
    if (
        $status === STATUS_PASS
        && (!is_array($evidence) || ($evidence['status'] ?? null) !== 'PASS'
            || ($evidence['schema_version'] ?? null) !== 2
            || ($evidence['source_sha'] ?? null) !== $candidate
            || $currentTargetSha256 !== $target['sha256']
            || ($evidence['target_setup_sha256'] ?? null) !== $currentTargetSha256)
    ) {
        $status = STATUS_FAIL;
    }
    $baselinePredecessorVersion = '2.1.2';
    $reportedPredecessorVersion = '2.2.1';
    if ($status === STATUS_PASS) {
        $predecessor = $evidence['predecessor'] ?? null;
        $reportedPredecessor = $evidence['reported_predecessor'] ?? null;
        $scenarios = $evidence['scenarios'] ?? null;
        $scenarioStatuses = is_array($scenarios)
            ? array_column($scenarios, 'status', 'name')
            : [];
        if (
            !version_compare($targetVersion, $reportedPredecessorVersion, '>')
            || !is_array($predecessor)
            || !is_array($reportedPredecessor)
            || !is_array($scenarios)
            || !array_is_list($scenarios)
            || count(array_keys($scenarioStatuses, 'PASS', true)) !== count($scenarios)
            || ($predecessor['version'] ?? null) !== $baselinePredecessorVersion
            || ($predecessor['tag'] ?? null) !== 'v_1.10.1'
            || ($predecessor['commit'] ?? null) !== '1888993de210d998c9ce11a31b3b2f2064b4df78'
            || ($predecessor['asset'] ?? null) !== 'PHPGalleryUploader-2.1.2-Setup.exe'
            || ($predecessor['authenticated'] ?? null) !== true
            || !is_int($predecessor['size'] ?? null)
            || ($predecessor['size'] ?? 0) <= 0
            || !is_string($predecessor['sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $predecessor['sha256']) !== 1
            || ($reportedPredecessor['version'] ?? null) !== $reportedPredecessorVersion
            || ($reportedPredecessor['tag'] ?? null) !== 'v_1.11.1'
            || ($reportedPredecessor['commit'] ?? null) !== 'a4db2c0821f3eda9cd816010155485ee17ae8a93'
            || ($reportedPredecessor['asset'] ?? null) !== 'PHPGalleryUploader-2.2.1-Setup.exe'
            || ($reportedPredecessor['authenticated'] ?? null) !== true
            || ($reportedPredecessor['size'] ?? null) !== AUDIT_WINAPP_REPORTED_PREDECESSOR_SETUP_SIZE
            || ($reportedPredecessor['sha256'] ?? null)
                !== '2d80fa39397d7033130b9b740f0de5b3147ea93a170510f31d40661c87d81b6b'
            || ($evidence['target_version'] ?? null) !== $targetVersion
            || ($scenarioStatuses['public-qt-predecessor'] ?? null) !== 'PASS'
            || ($scenarioStatuses['qt-baseline-lifecycle'] ?? null) !== 'PASS'
            || ($scenarioStatuses['unowned-runtime-refused'] ?? null) !== 'PASS'
            || ($scenarioStatuses['stale-runtime-preserved'] ?? null) !== 'PASS'
            || ($scenarioStatuses['qt-in-place-upgrade'] ?? null) !== 'PASS'
            || ($scenarioStatuses['published-2-2-1-predecessor'] ?? null) !== 'PASS'
            || ($scenarioStatuses['published-2-2-1-helper'] ?? null) !== 'PASS'
            || ($scenarioStatuses['published-2-2-1-upgrade'] ?? null) !== 'PASS'
        ) {
            $status = STATUS_FAIL;
        }
    }
    if ($status === STATUS_PASS && $successor !== null && !audit_winapp_live_update_passed(
        $evidence['live_updates'] ?? null, $targetVersion, $target['sha256'],
        $successorVersion, $successor['sha256'],
    )) {
        $status = STATUS_FAIL;
    }
    $success = $requiresLiveUpdate
        ? 'Live Qt updates and the historic compatibility journeys passed.'
        : 'Authenticated published 2.1.2 and 2.2.1 Qt in-place upgrades passed.';
    $summary = $status === STATUS_PASS
        ? $success
        : 'Qt in-place update qualification did not establish all required evidence.';
    return task_result($id, $label, $status, (float) $process['duration'], [], $summary, $log, [
        'problems' => $status === STATUS_PASS ? [] : [$summary],
        'artifact_directory' => relative_path($artifactDirectory, $root),
    ]);
}

/**
 * Compare the published onefile, historical dual-build and current onedir layouts.
 *
 * @param non-empty-list<string> $python Resolved hosted Python command.
 * @param string $candidate Exact verified candidate checkout identity.
 * @param string $inputRoot Root containing the current and historical artifacts.
 * @return array{id:string,label:string,status:'PASS'|'FAIL'|'BLOCKED',duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems:list<string>,artifact_directory?:string}} Native layout measurements or the reason the run failed.
 */
function audit_run_winapp_packaging_metrics(array $python, string $candidate, string $inputRoot): array
{
    global $root, $runDirectory;
    $id = 'winapp-frozen-installer';
    $label = 'Hosted WinApp packaging layout measurements';
    $version = trim((string) file_get_contents($root . '/winapp/VERSION'));
    $names = [
        'candidate' => 'PHPGalleryUploader-' . $version . '-Setup.exe',
        // Use the prior qualified dual-build fixture only for historical measurement.
        'prior' => 'PHPGalleryUploader-1.8.0-Qt-Setup.exe',
    ];
    $setups = [];
    foreach ($names as $variant => $name) {
        $matches = glob($inputRoot . '/' . $variant . '/*/winapp-frozen-installer/' . $name);
        if (!is_array($matches) || count($matches) !== 1) {
            break;
        }
        $setup = $matches[0];
        $metadata = dirname($setup) . '/winapp-update.json';
        $descriptor = is_file($metadata)
            ? json_decode((string) file_get_contents($metadata), true)
            : null;
        $asset = is_array($descriptor) ? ($descriptor['assets'][0] ?? null) : null;
        if (
            !is_array($asset) || ($asset['name'] ?? null) !== $name
            || ($asset['size'] ?? null) !== filesize($setup)
            || ($asset['sha256'] ?? null) !== hash_file('sha256', $setup)
        ) {
            break;
        }
        $setups[$variant] = $setup;
    }
    if (!isset($setups['candidate'], $setups['prior'])) {
        $message = 'Candidate and historical setup artifacts must match their retained descriptors.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }
    $artifactDirectory = $runDirectory . '/winapp-packaging-metrics';
    if (!mkdir($artifactDirectory)) {
        $message = 'Unable to create the packaging evidence directory.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }
    $reportPath = $artifactDirectory . '/report.json';
    $process = run_process(array_merge($python, [
        $root . '/winapp/qualify_packaging_metrics.py',
        '--setup', $setups['candidate'],
        '--prior-setup', $setups['prior'],
        '--output', $reportPath,
        '--source-sha', $candidate,
    ]), $root, AUDIT_WINAPP_PACKAGING_METRICS_TIMEOUT_SECONDS);
    $log = audit_write_log($id, ['Candidate SHA: ' . $candidate, audit_process_output($process)]);
    $report = is_file($reportPath) ? json_decode((string) file_get_contents($reportPath), true) : null;
    $status = process_status($process, required: true);
    if (
        $status === STATUS_PASS
        && (!is_array($report) || ($report['status'] ?? null) !== 'PASS'
            || ($report['source_sha'] ?? null) !== $candidate)
    ) {
        $status = STATUS_FAIL;
    }
    $summary = $status === STATUS_PASS
        ? 'Three authenticated WinApp layouts were installed and measured.'
        : 'Installed layout comparison could not establish complete evidence.';
    return task_result($id, $label, $status, (float) $process['duration'], [], $summary, $log, [
        'problems' => $status === STATUS_PASS ? [] : [$summary],
        'artifact_directory' => relative_path($artifactDirectory, $root),
    ]);
}

/**
 * Verify frontend switching and failure recovery on the exact staged setup.
 *
 * @param non-empty-list<string> $python Exact hosted Python command.
 * @param string $candidate SHA of the checkout and current build artifact name.
 * @param string $inputRoot Root of the downloaded candidate build artifact.
 * @return array{id:string,label:string,status:'PASS'|'FAIL'|'BLOCKED',duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems:list<string>,artifact_directory?:string}} Native installed UI evidence.
 */
function audit_run_winapp_installed_frontends(array $python, string $candidate, string $inputRoot): array
{
    global $root, $runDirectory;
    $id = 'winapp-frozen-installer';
    $label = 'Windows installed desktop and Settings verification';
    $version = trim((string) file_get_contents($root . '/winapp/VERSION'));
    $filename = 'PHPGalleryUploader-' . $version . '-Setup.exe';
    $matches = glob($inputRoot . '/*/winapp-frozen-installer/' . $filename);
    $setup = is_array($matches) && count($matches) === 1 ? $matches[0] : null;
    $descriptor = $setup === null ? null : dirname($setup) . '/winapp-update.json';
    $metadata = $descriptor !== null && is_file($descriptor)
        ? json_decode((string) file_get_contents($descriptor), true) : null;
    $asset = is_array($metadata) ? ($metadata['assets'][0] ?? null) : null;
    if (
        $setup === null || !is_array($asset) || ($asset['name'] ?? null) !== $filename
        || ($asset['version'] ?? null) !== $version || ($asset['size'] ?? null) !== filesize($setup)
        || ($asset['sha256'] ?? null) !== hash_file('sha256', $setup)
    ) {
        $message = 'The exact staged setup and descriptor must agree before native verification.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }
    $artifactDirectory = $runDirectory . '/winapp-installed-ui';
    if (!mkdir($artifactDirectory)) {
        $message = 'Unable to create the installed UI evidence directory.';
        return task_result($id, $label, STATUS_BLOCKED, 0.0, [], $message, null, ['problems' => [$message]]);
    }
    $process = run_process(array_merge($python, [
        $root . '/winapp/qt_installer_tools.py',
        '--verify-installed', $setup, $version, $artifactDirectory,
    ]), $root, AUDIT_WINAPP_UPDATE_QUALIFICATION_TIMEOUT_SECONDS);
    $log = audit_write_log($id, [
        'Candidate SHA: ' . $candidate,
        'Setup SHA-256: ' . $asset['sha256'],
        audit_process_output($process),
    ]);
    $status = process_status($process, required: true);
    $summary = $status === STATUS_PASS
        ? 'The exact installed setup passed both frontends, Settings switching and Qt fault recovery.'
        : 'Installed Settings or Qt fault recovery could not be verified.';
    return task_result($id, $label, $status, (float) $process['duration'], [], $summary, $log, [
        'problems' => $status === STATUS_PASS ? [] : [$summary],
        'artifact_directory' => relative_path($artifactDirectory, $root),
    ]);
}

/**
 * Build a real frozen WinApp executable and Inno installer in an isolated copy.
 * Use the central resolver's non-empty Git path to verify the event SHA before
 * copying tracked build inputs into the owned temporary directory.
 *
 * @param list<string>|null $python Resolved Python command, or null if unavailable.
 * @return array{id:string,label:string,status:'PASS'|'FAIL'|'BLOCKED',duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems:list<string>,artifact_directory?:?string}} Normalized build result with retained installer evidence.
 */
function audit_run_winapp_frozen_installer(?array $python): array
{
    global $root, $runDirectory, $git, $sourceIdentity;
    $id = 'winapp-frozen-installer';
    $label = 'Real WinApp frozen executable and installer build';
    $started = microtime(true);
    $candidate = trim((string) (getenv('PHP_GALLERY_ISSUE_445_CANDIDATE') ?: getenv('GITHUB_SHA')));
    // PHP_INT_SIZE is the host's native pointer-width proxy for the x64 builder.
    if (PHP_OS_FAMILY !== 'Windows' || PHP_INT_SIZE !== 8) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'The real frozen installer build requires hosted 64-bit Windows.',
            null,
            ['problems' => ['This suite requires a native Windows x64 runner.']],
        );
    }
    if ($python === null) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Python executable was not found.',
            null,
            ['problems' => [
                'Python 3.14 x64 is required to build the WinApp installer.',
            ]],
        );
    }
    if (
        preg_match('/^[a-f0-9]{40}$/D', $candidate) !== 1
        || !is_string($git)
        || $git === ''
    ) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'The exact GitHub event SHA or Git executable is unavailable.',
            null,
            ['problems' => [
                'The build requires a valid GITHUB_SHA and Git executable.',
            ]],
        );
    }
    $head = run_process(
        [$git, 'rev-parse', 'HEAD'],
        $root,
        AUDIT_WINAPP_FROZEN_GIT_TIMEOUT_SECONDS,
    );
    $checkedOutSha = trim((string) $head['stdout']);
    if (
        process_status($head) !== STATUS_PASS
        || $checkedOutSha !== $candidate
        || ($sourceIdentity['head_sha'] ?? null) !== $candidate
    ) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            (float) $head['duration'],
            [],
            'The audit checkout does not match the exact GitHub event SHA.',
            null,
            ['problems' => [
                'Refusing to build from a checkout with unverified identity.',
            ]],
        );
    }

    $updateInputs = trim((string) getenv('PHP_GALLERY_FROZEN_UPDATE_INPUTS'));
    if ($updateInputs !== '') {
        return audit_run_winapp_update_qualification($python, $candidate, $updateInputs);
    }
    $layoutInputs = trim((string) getenv('PHP_GALLERY_FROZEN_LAYOUT_INPUTS'));
    if ($layoutInputs !== '') {
        return audit_run_winapp_packaging_metrics($python, $candidate, $layoutInputs);
    }
    $uiInputs = trim((string) getenv('PHP_GALLERY_FROZEN_UI_INPUTS'));
    if ($uiInputs !== '') {
        return audit_run_winapp_installed_frontends($python, $candidate, $uiInputs);
    }

    $compiler = 'C:\\Program Files (x86)\\Inno Setup 6\\ISCC.exe';
    if (!is_file($compiler)) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Hosted Inno Setup 6 is unavailable.',
            null,
            ['problems' => [
                'Expected hosted compiler at ' . $compiler . '.',
            ]],
        );
    }

    $temporaryPath = tempnam(sys_get_temp_dir(), 'php-gallery-winapp-build-');
    if (
        $temporaryPath === false
        || !unlink($temporaryPath)
        || !mkdir($temporaryPath)
    ) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Unable to create an owned temporary build directory.',
            null,
            ['problems' => [
                'The isolated WinApp source copy could not be prepared.',
            ]],
        );
    }
    // Windows tempnam() keeps only three prefix characters. Retain the exact
    // exclusively created name as ownership proof instead of assuming a prefix.
    $temporaryOwnedBasename = basename($temporaryPath);
    $temporaryRealPath = realpath($temporaryPath);
    $temporaryRoot = realpath(sys_get_temp_dir());
    if (
        $temporaryRealPath === false
        || $temporaryRoot === false
        || strncasecmp(
            $temporaryRealPath,
            $temporaryRoot . DIRECTORY_SEPARATOR,
            strlen($temporaryRoot . DIRECTORY_SEPARATOR),
        ) !== 0
        || strcasecmp(dirname($temporaryRealPath), $temporaryRoot) !== 0
        || basename($temporaryRealPath) !== $temporaryOwnedBasename
    ) {
        @rmdir($temporaryPath);
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'The temporary build directory did not resolve inside the system temp root.',
            null,
            ['problems' => [
                'Refusing to copy or clean an unverified temporary directory.',
            ]],
        );
    }

    $sourceDirectory = $root . '/winapp';
    $copyDirectory = $temporaryRealPath . '/winapp';
    $artifactDirectory = $runDirectory . '/winapp-frozen-installer';
    $log = null;
    $status = STATUS_FAIL;
    $summary = 'The real frozen installer build failed.';
    $problems = [];
    $artifactRelativePath = null;
    $duration = 0.0;

    try {
        // installer.iss reads the repository license above SourceRoot.
        // Retain that tracked input beside the isolated winapp directory.
        if (!is_file($root . '/LICENSE') || !copy(
            $root . '/LICENSE',
            $temporaryRealPath . '/LICENSE',
        )) {
            throw new RuntimeException(
                'Unable to copy the tracked installer license input.',
            );
        }
        if (!is_dir($sourceDirectory) || !mkdir($copyDirectory)) {
            throw new RuntimeException('Tracked winapp source directory is unavailable.');
        }
        $excludedDirectories = [
            '.git',
            '__pycache__',
            '.pytest_cache',
            'build',
            'dist',
        ];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $sourceDirectory,
                FilesystemIterator::SKIP_DOTS,
            ),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $sourcePrefixLength = strlen($sourceDirectory) + 1;
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo || $entry->isLink()) {
                continue;
            }
            $sourcePath = $entry->getPathname();
            $relativePath = substr($sourcePath, $sourcePrefixLength);
            $segments = preg_split('~[\\\\/]~', $relativePath) ?: [];
            if (array_intersect($segments, $excludedDirectories) !== []) {
                continue;
            }
            $targetPath = $copyDirectory . DIRECTORY_SEPARATOR . $relativePath;
            if ($entry->isDir()) {
                if (!is_dir($targetPath) && !mkdir($targetPath)) {
                    throw new RuntimeException(
                        'Unable to create isolated source directory.',
                    );
                }
                continue;
            }
            $targetParent = dirname($targetPath);
            if (
                !is_dir($targetParent)
                && !mkdir($targetParent, 0777, true)
            ) {
                throw new RuntimeException(
                    'Unable to create an isolated source parent directory.',
                );
            }
            if (!copy($sourcePath, $targetPath)) {
                throw new RuntimeException(
                    'Unable to copy a tracked WinApp build input.',
                );
            }
        }

        foreach ([
            'build_installer.py',
            'uploader.spec',
            'frozen_windows_libraries.py',
            'constraints.txt',
            'requirements-build.txt',
            'requirements-core.txt',
            'requirements-qt.txt',
            'requirements.txt',
            'VERSION',
            'installer.iss',
            'QT-LICENSE.txt',
            'gallery_watch_upload.pyw',
            'assets/tray-icon.ico',
            'uploader/dependency_versions.py',
            'uploader/runtime_check.py',
            'uploader/resources',
            'SimConnect.dll',
        ] as $requiredInput) {
            $path = $copyDirectory . '/' . $requiredInput;
            if (!file_exists($path)) {
                throw new RuntimeException(
                    'Required tracked installer input is missing: ' . $requiredInput,
                );
            }
        }
        if (!mkdir($artifactDirectory)) {
            throw new RuntimeException(
                'Unable to create the audit artifact directory.',
            );
        }

        $targetVersion = trim((string) file_get_contents($copyDirectory . '/VERSION'));
        if (getenv('PHP_GALLERY_FROZEN_UPDATE_SUCCESSOR') === '1') {
            if (preg_match('/^\d+\.\d+\.\d+$/D', $targetVersion) !== 1) {
                throw new RuntimeException('The source version for the qualification successor is invalid.');
            }
            $targetVersion = audit_winapp_update_successor_version($targetVersion);
            if (file_put_contents($copyDirectory . '/VERSION', $targetVersion . "\n") === false) {
                throw new RuntimeException('Unable to set the isolated qualification successor version.');
            }
        }
        $buildCommand = array_merge($python, [
            $copyDirectory . '/build_installer.py',
            '--iscc',
            $compiler,
        ]);
        $verifyDesktop = getenv('PHP_GALLERY_FROZEN_BUILD_ONLY') !== '1';
        if ($verifyDesktop) {
            array_push(
                $buildCommand,
                '--verify-installed',
                '--startup-diagnostic-directory',
                $artifactDirectory,
            );
        }
        $process = run_process(
            $buildCommand,
            $copyDirectory,
            AUDIT_WINAPP_FROZEN_INSTALLER_TIMEOUT_SECONDS,
        );
        $duration = (float) $process['duration'];
        $output = audit_process_output($process);
        $log = audit_write_log($id, [
            'Candidate SHA: ' . $candidate,
            'Target version: ' . $targetVersion,
            'Compiler: ' . $compiler,
            'Builder output:',
            $output,
            $verifyDesktop
                ? 'The standard setup requires native Qt startup and repair checks from one executable.'
                : 'The exact candidate setup is retained for separate installed-verification jobs.',
        ]);
        audit_record_slow_check($label, $duration);

        $processPassed =
            ($process['exit_code'] ?? null) === 0
            && empty($process['timed_out'])
            && empty($process['blocked']);
        if (!$processPassed) {
            $status = !empty($process['blocked'])
                ? STATUS_BLOCKED
                : STATUS_FAIL;
            $summary = !empty($process['timed_out'])
                ? 'The frozen installer build exceeded its bounded timeout.'
                : (
                    $status === STATUS_BLOCKED
                        ? 'The frozen installer child process could not be started.'
                        : 'The frozen installer builder returned a failure.'
                );
            $problems[] = $summary;
            if ($output !== '') {
                $problems[] = $output;
            }
        } else {
            // The builder publishes only the setup EXE and its JSON descriptor.
            $installerFiles = [];
            $metadataFiles = [];
            $distDirectory = $copyDirectory . '/dist';
            if (is_dir($distDirectory)) {
                $outputs = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator(
                        $distDirectory,
                        FilesystemIterator::SKIP_DOTS,
                    ),
                    RecursiveIteratorIterator::LEAVES_ONLY,
                );
                foreach ($outputs as $outputFile) {
                    if (
                        !$outputFile instanceof SplFileInfo
                        || !$outputFile->isFile()
                    ) {
                        continue;
                    }
                    if (
                        str_ends_with(
                            strtolower($outputFile->getFilename()),
                            '-setup.exe',
                        )
                    ) {
                        $installerFiles[] = $outputFile->getPathname();
                    } elseif (
                        $outputFile->getFilename() === 'winapp-update.json'
                    ) {
                        $metadataFiles[] = $outputFile->getPathname();
                    }
                }
            }
            if (count($installerFiles) !== 1 || count($metadataFiles) !== 1) {
                $summary = 'Builder succeeded without exactly one installer and metadata pair.';
                $problems[] = $summary;
            } else {
                foreach (array_merge($installerFiles, $metadataFiles) as $outputFile) {
                    if (!copy(
                        $outputFile,
                        $artifactDirectory . '/' . basename($outputFile),
                    )) {
                        throw new RuntimeException(
                            'Unable to retain completed installer evidence.',
                        );
                    }
                }
                $status = STATUS_PASS;
                $artifactRelativePath = relative_path($artifactDirectory, $root);
                $summary = $verifyDesktop
                    ? 'Common setup installed; the same application passed Qt and repair checks.'
                    : 'Exact candidate setup and metadata built for separate installed verification.';
            }
        }
    } catch (Throwable $exception) {
        $status = STATUS_FAIL;
        $summary = 'Unable to complete the isolated frozen installer build.';
        $problems[] = $exception->getMessage();
        if ($log === null) {
            $log = audit_write_log($id, [
                'Candidate SHA: ' . $candidate,
                $exception->getMessage(),
            ]);
        }
    } finally {
        $cleanup = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $temporaryRealPath,
                FilesystemIterator::SKIP_DOTS,
            ),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($cleanup as $entry) {
            if (!$entry instanceof SplFileInfo || $entry->isLink()) {
                continue;
            }
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($temporaryRealPath);
    }

    return task_result(
        $id,
        $label,
        $status,
        max($duration, microtime(true) - $started),
        [],
        $summary,
        $log,
        [
            'problems' => $problems,
            'artifact_directory' => $artifactRelativePath,
        ],
    );
}

/**
 * Run one repository PHP utility as an audit task.
 *
 * @param string $id Stable task identifier.
 * @param string $label Human-readable label.
 * @param string $relativeScript Repository-relative script path.
 * @param list<string> $arguments Script arguments.
 * @param int $timeout Timeout in seconds.
 * @param list<string> $requiredTests Exact ordered result identities when structured child evidence is mandatory.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array<string,mixed>} Normalized task result for the selected PHP utility.
 */
function audit_run_php_command(
    string $id,
    string $label,
    string $relativeScript,
    array $arguments = [],
    int $timeout = AUDIT_PHP_COMMAND_TIMEOUT_SECONDS,
    array $requiredTests = [],
): array {
    global $root;
    $path = $root . '/' . $relativeScript;
    if (!is_file($path)) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            $relativeScript . ' is missing.',
            null,
            ['problems' => [
                $relativeScript . ' is required for this audit task.',
            ]],
        );
    }
    $process = run_process(
        array_merge([PHP_BINARY, $path], $arguments),
        $root,
        $timeout,
    );
    audit_record_slow_check($label, (float) $process['duration']);
    $output = audit_process_output($process);
    $logPath = audit_write_log($id, [$label, $output]);
    if ($process['timed_out']) {
        return task_result(
            $id,
            $label,
            STATUS_FAIL,
            (float) $process['duration'],
            [],
            'Timed out after ' . $timeout . ' seconds.',
            $logPath,
            [
                'problems' => [$relativeScript . ' timed out.'],
                'process' => ['timed_out' => true, 'exit_code' => $process['exit_code']],
            ],
        );
    }
    if ($requiredTests !== []) {
        $report = json_decode(trim($process['stdout']), true);
        $tests = $report['tests'] ?? [];
        $valid = is_array($tests) && array_is_list($tests)
            && array_column($tests, 'id') === $requiredTests
            && count($tests) === count($requiredTests);
        if ($valid) {
            foreach ($tests as $test) {
                if (!in_array($test['status'] ?? null, ['PASS', 'FAIL'], true)) {
                    $valid = false;
                    break;
                }
            }
        }
        $passed = $valid && !in_array('FAIL', array_column($tests, 'status'), true)
            && $process['exit_code'] === 0;
        return task_result(
            $id,
            $label,
            $passed ? STATUS_PASS : STATUS_FAIL,
            (float) $process['duration'],
            [],
            !$valid ? 'Missing or invalid required child results.' : 'Exit code ' . $process['exit_code'] . '.',
            $logPath,
            [
                'process' => ['exit_code' => $process['exit_code']],
                'tests' => $valid ? array_map(
                    static fn(array $test): array => $test + ['exit_code' => $process['exit_code']],
                    $tests,
                ) : [['id' => $relativeScript, 'status' => 'INCOMPLETE', 'phase' => 'child-evidence']],
            ],
        );
    }
    if ((int) $process['exit_code'] !== 0) {
        return task_result(
            $id,
            $label,
            STATUS_FAIL,
            (float) $process['duration'],
            [],
            'Exit code ' . $process['exit_code'] . '.',
            $logPath,
            ['problems' => [$relativeScript . ' reported a failure.']],
        );
    }
    if (output_is_skip($output)) {
        return task_result(
            $id,
            $label,
            STATUS_SKIP,
            (float) $process['duration'],
            [],
            preg_replace('/\s+/', ' ', trim($output)),
            $logPath,
        );
    }
    return task_result(
        $id,
        $label,
        STATUS_PASS,
        (float) $process['duration'],
        [],
        'Passed.',
        $logPath,
    );
}

/**
 * Run opt-in readability reporting through the central process/report owner.
 * @param list<string>|null $python Resolved interpreter prefix, or unavailable.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems?:list<string>}} Advisory publication result; only tool failure can fail this optional suite.
 */
function audit_run_readability(?array $python): array
{
    global $root, $runDirectory;
    $id = 'readability-advisory';
    $label = 'Advisory readability report';
    if ($python === null) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Python is required to produce the report.',
            null,
            ['problems' => ['Missing Python interpreter.']],
        );
    }
    $process = run_process(
        array_merge($python, [
            $root . '/scripts/readability_report.py',
            '--output',
            $runDirectory . '/readability',
        ]),
        $root,
        AUDIT_READABILITY_REPORT_TIMEOUT_SECONDS,
    );
    $log = audit_write_log($id, [audit_process_output($process)]);
    $success = !$process['timed_out'] && $process['exit_code'] === 0;

    return task_result(
        $id,
        $label,
        $success ? STATUS_PASS : STATUS_FAIL,
        (float) $process['duration'],
        [],
        $success
            ? 'Advice published; findings never fail CI.'
            : 'Report unavailable; inspect operational diagnostics.',
        $log,
        $success ? [] : ['problems' => ['Readability reporter failed.']],
    );
}

/**
 * Run strict MVC enforcement plus the machine-readable whole-runtime architecture inventory.
 *
 * The strict checker remains the pass/fail gate. Historical runtime candidates are
 * reported as bounded advisory data so existing debt can be removed deliberately
 * and later promoted into hard architecture rules without hiding it in a baseline.
 *
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array<string,mixed>} Normalized MVC-boundary audit task result.
 */
function audit_run_mvc_boundaries(): array
{
    global $root, $runDirectory;
    $reportPath = $runDirectory . '/mvc-architecture.json';
    $task = audit_run_php_command(
        'mvc-boundaries',
        'MVC layer boundaries',
        'scripts/check_mvc_boundaries.php',
        ['--quiet', '--report-json=' . $reportPath],
        45,
    );

    if (!is_file($reportPath)) {
        if (($task['status'] ?? '') === STATUS_PASS) {
            $task['status'] = STATUS_FAIL;
            $task['summary'] = 'Checker passed but did not produce mvc-architecture.json.';
            $task['details']['problems'][] = 'Machine-readable MVC architecture report is missing.';
        }
        return $task;
    }

    $decoded = json_decode((string) file_get_contents($reportPath), true);
    if (!is_array($decoded)) {
        $task['status'] = STATUS_FAIL;
        $task['summary'] = 'MVC architecture report is invalid JSON.';
        $task['details']['problems'][] =
            'Unable to decode ' . relative_path($reportPath, $root) . '.';
        return $task;
    }

    $strict = is_array($decoded['strict_mvc'] ?? null)
        ? $decoded['strict_mvc']
        : [];
    $runtime = is_array($decoded['runtime_inventory'] ?? null)
        ? $decoded['runtime_inventory']
        : [];
    $strictCount = (int) ($strict['current_violation_count'] ?? 0);
    $candidateCount = (int) ($runtime['review_candidate_count'] ?? 0);
    $runtimeFiles = (int) ($runtime['scanned_files'] ?? 0);
    $task['counts'] = [
        'strict_violations' => $strictCount,
        'review_candidates' => $candidateCount,
        'runtime_files' => $runtimeFiles,
    ];
    if (($task['status'] ?? '') === STATUS_PASS) {
        $task['summary'] =
            $strictCount
            . ' strict violations; '
            . $candidateCount
            . ' review candidates / '
            . $runtimeFiles
            . ' runtime PHP files';
    }
    $task['details']['artifacts']['architecture_json'] = relative_path(
        $reportPath,
        $root,
    );
    return $task;
}

/**
 * Persist complete analyzer reports and enforce zero reliable source-contract findings.
 *
 * Each existing analyzer runs once. Its decoded complete report feeds the pure
 * policy. Every reliable finding fails, including findings in unchanged files.
 * Policy heuristics remain visible for advisory review. Missing or malformed
 * reports and altered policy evidence block verification.
 *
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array{problems:list<string>,artifacts:array<string,string>}} Audit outcome with reliable and advisory counts and report paths.
 */
function audit_run_source_contract_inventory(): array
{
    global $root, $runDirectory;
    $started = microtime(true);
    $counts = [];
    $artifacts = [];
    $problems = [];
    $status = STATUS_PASS;
    $reports = [];
    foreach ([
        'documentation' => 'check_source_documentation.php',
        'policy' => 'check_policy_constants.php',
    ] as $kind => $script) {
        $process = run_process(
            [PHP_BINARY, $root . '/scripts/' . $script, '--json'],
            $root,
            90,
        );
        $report = json_decode((string) $process['stdout'], true);
        if (
            $process['timed_out']
            || (int) $process['exit_code'] !== 0
            || !isset(
                $report['summary']['finding_count'],
                $report['summary']['source_files'],
            )
        ) {
            $problems[] =
                $kind . ' inventory did not produce a complete report.';
            $failure = $process['timed_out']
            || (int) $process['exit_code'] === 2
                ? STATUS_BLOCKED
                : STATUS_FAIL;
            $status = $status === STATUS_FAIL ? $status : $failure;
            continue;
        }
        $path = $runDirectory . '/source-' . $kind . '.json';
        write_text_file($path, (string) $process['stdout']);
        $artifacts[$kind . '_json'] = relative_path($path, $root);
        $counts[$kind . '_findings'] =
            (int) $report['summary']['finding_count'];
        $counts[$kind . '_files'] = (int) $report['summary']['source_files'];
        $reports[$kind] = $report;
    }
    if (count($reports) === 2) {
        try {
            $baselineText = @file_get_contents($root
                . '/scripts/source_contract_debt_baseline.json');
            if (!is_string($baselineText)) {
                throw new RuntimeException(
                    'Reviewed source debt baseline is missing or unreadable.',
                );
            }
            $baseline = json_decode(
                $baselineText,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            if (!is_array($baseline)) {
                throw new RuntimeException(
                    'Reviewed source debt baseline must be an object.',
                );
            }
            $evaluation = PhpGallery\SourceDebt\evaluate($baseline, $reports);
            $ratchetPath = $runDirectory . '/source-debt-ratchet.json';
            write_text_file(
                $ratchetPath,
                json_encode(
                    [
                        'schema_version' => 1,
                        'baseline_schema_version' => $baseline['schema_version'],
                        'classifier_sha256' => $baseline['classifier_sha256'],
                        'historical_evidence_sha256' => $baseline['evidence_sha256'],
                        'provenance' => $baseline['provenance'],
                        'evaluation' => $evaluation,
                    ],
                    JSON_PRETTY_PRINT
                        | JSON_UNESCAPED_SLASHES
                        | JSON_THROW_ON_ERROR,
                )
                    . "\n",
            );
            $artifacts['debt_ratchet_json'] = relative_path(
                $ratchetPath,
                $root,
            );
            $counts['debt_categories'] = count($evaluation['counts']);
            $counts['debt_growth_categories'] = count(
                $evaluation['violations'],
            );
            $counts['advisory_categories'] = count($evaluation['advisory']);
            $counts['reliable_findings'] = array_sum(array_column($evaluation['violations'], 'current'));
            $counts['advisory_findings'] = array_sum(array_column($evaluation['advisory'], 'current'));
            foreach ($evaluation['violations'] as $category => $violation) {
                $problems[] =
                    $category
                    . ': '
                    . $violation['current']
                    . ' reliable findings. The required count is zero.';
            }
            if ($evaluation['status'] !== STATUS_PASS) {
                $status = STATUS_FAIL;
            }
        } catch (Throwable $error) {
            $status = STATUS_BLOCKED;
            $problems[] =
                'Source debt coverage blocked: ' . $error->getMessage();
        }
    }
    $summary = $problems !== []
        ? implode(' ', $problems)
        : $counts['reliable_findings'] . ' reliable findings and '
        . $counts['advisory_findings'] . ' advisory review candidates.';
    $logPath = $status === STATUS_PASS
        ? null
        : audit_write_log('source-contract-inventory', [$summary]);
    return task_result(
        'source-contract-inventory',
        'Source contract inventory',
        $status,
        microtime(true) - $started,
        $counts,
        $summary,
        $logPath,
        ['problems' => $problems, 'artifacts' => $artifacts],
    );
}

/**
 * Enforce native headers for exact changed source paths before heavy owners.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array<string,mixed>} Normalized early header task with retained exact-path evidence.
 */
function audit_run_changed_source_headers(): array
{
    global $root, $runDirectory, $sourceIdentity, $isAuthoringProfile;
    $started = microtime(true);
    $base = $sourceIdentity['comparison_base'] ?? null;
    if (!is_string($base) || preg_match('/^[a-f0-9]{40}$/D', $base) !== 1) {
        $report = [
            'status' => 'BLOCKED',
            'base' => null,
            'summary' => ['changed_paths' => 0, 'checked_sources' => 0, 'finding_count' => 0],
            'findings' => [],
            'blocked' => ['Exact immutable comparison base is unavailable.'],
        ];
    } else {
        $report = changed_header_report($root, $base);
    }
    $duration = microtime(true) - $started;
    $path = $runDirectory . '/source-headers-changed.json';
    write_text_file($path, json_encode(
        $report + ['duration_seconds' => $duration],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ) . "\n");
    $status = match ($report['status']) {
        'PASS' => STATUS_PASS,
        'FAIL' => STATUS_FAIL,
        default => STATUS_BLOCKED,
    };
    return task_result(
        'source-headers-changed',
        'Changed source native headers',
        $status,
        $duration,
        [
            'changed_paths' => $report['summary']['changed_paths'],
            'checked_sources' => $report['summary']['checked_sources'],
            'finding_count' => $report['summary']['finding_count'],
        ],
        $status === STATUS_PASS
            ? 'Passed exact changed-source native header checks.'
            : 'Changed-source native header admission did not pass.',
        relative_path($path, $root),
        [
            'problems' => array_merge(
                $report['blocked'],
                array_map(
                    static fn(array $finding): string => $finding['path'] . ': ' . $finding['rule'],
                    $report['findings'],
                ),
            ),
        ] + ($isAuthoringProfile ? ['artifacts' => ['changed_header_json' => relative_path($path, $root)]] : []),
    );
}

/**
 * Enforce a registered whole-tree or changed-source contract with normalized evidence.
 *
 * Existing debt is reported separately; this task never creates an allowlist.
 * Missing history or failed parsing remains BLOCKED; each checker reports its supported scope and review gaps.
 *
 * @param string $suiteId Internal registered suite identity, also the JSON artifact basename.
 * @param string $label Human-readable suite label.
 * @param string $script Repository-owned checker filename selected by the dispatcher, never request input.
 * @param string $artifactKey Stable report artifact identity for downstream audit readers.
 * @param bool $changedOnly Whether the checker compares declarations against Git; false for mandatory whole-tree import policy.
 * @return array<string,mixed> Normalized audit task; counts describe findings and changed declarations/policy sites, with a complete value-free JSON artifact.
 */
function audit_run_source_contract(
    string $suiteId,
    string $label,
    string $script,
    string $artifactKey,
    bool $changedOnly = true,
): array {
    global
        $root,
        $runDirectory,
        $sourceIdentity,
        $basicChangedLintBase,
        $basicChangedLintRequiresBase
    ;
    $started = microtime(true);
    if (
        $suiteId === 'source-documentation-changed'
        && $basicChangedLintRequiresBase
        && $basicChangedLintBase === null
    ) {
        return task_result(
            $suiteId,
            $label,
            STATUS_BLOCKED,
            microtime(true) - $started,
            [],
            'Changed declaration documentation requires a full immutable PHP_GALLERY_SOURCE_BASE SHA.',
            null,
            ['problems' => [
                'The requested comparison base is missing, malformed, or unavailable.',
            ]],
        );
    }
    $command = [PHP_BINARY, $root . '/scripts/' . $script, '--json'];
    if ($changedOnly) {
        $command[] = '--changed';
        $command[] =
            '--base='
            . (
                $sourceIdentity['comparison_base']
                ?? $sourceIdentity['requested_base']
            );
    }
    $process = run_process($command, $root, 90);
    $report = json_decode((string) $process['stdout'], true);
    $artifacts = [];
    $status = STATUS_BLOCKED;
    $counts = [];
    $summary = 'Source-contract coverage did not produce a complete report.';
    if (
        !$process['timed_out']
        && is_array($report)
        && isset($report['status'], $report['summary']['finding_count'])
        && in_array(
            $report['status'],
            [STATUS_PASS, STATUS_FAIL, STATUS_BLOCKED],
            true,
        )
    ) {
        $path = $runDirectory . '/' . $suiteId . '.json';
        write_text_file($path, (string) $process['stdout']);
        $artifacts[$artifactKey] = relative_path($path, $root);
        $status = $report['status'];
        $counterNames = $changedOnly
            ? [
                'finding_count',
                'added',
                'changed',
                'unchanged',
                'moved',
                'doc_regressions',
                'coverage_review_count',
            ]
            : ['finding_count', 'source_files'];
        foreach ($counterNames as $key) {
            $counts[$key] = (int) ($report['summary'][$key] ?? 0);
        }
        $expectedExit = match ($status) {
            STATUS_PASS => 0,
            STATUS_FAIL => 1,
            default => 2,
        };
        if ((int) $process['exit_code'] !== $expectedExit) {
            $status = STATUS_BLOCKED;
            $summary = 'Source-contract report and process status disagree.';
        } else {
            $summary =
                $counts['finding_count']
                . ' findings; '
                . (
                    $changedOnly
                        ? $counts['added']
                        . ' added / '
                        . $counts['changed']
                        . ' changed sites; '
                        : $counts['source_files'] . ' source files; '
                )
                . count($report['blocked'] ?? [])
                . ' coverage blockers';
        }
    }
    $problems = [];
    if ($status !== STATUS_PASS) {
        $problems[] = $summary;
        foreach (array_slice($report['findings'] ?? [], 0, 30) as $finding) {
            $problems[] =
                ($finding['path'] ?? '')
                . ':'
                . (int) ($finding['line'] ?? 1)
                . ' '
                . ($finding['rule'] ?? 'source-contract');
        }
        foreach ($report['blocked'] ?? [] as $blocker) {
            $problems[] =
                ($blocker['path'] ?? '')
                . ': '
                . ($blocker['reason'] ?? 'Source coverage unknown.');
        }
    }
    $logPath = $status === STATUS_PASS
        ? null
        : audit_write_log($suiteId, [$summary, $process['stderr']]);
    return task_result(
        $suiteId,
        $label,
        $status,
        microtime(true) - $started,
        $counts,
        $summary,
        $logPath,
        ['artifacts' => $artifacts, 'problems' => $problems],
    );
}

/**
 * Return lint targets for full-repository or Git-changed mode.
 *
 * @param list<string> $extensions File extensions without dots.
 * @param bool $changedOnly True to select Git-changed files.
 * @param ?string $baseSha Optional immutable commit SHA for committed delta selection.
 * @param bool $requireGitEvidence True when missing Git/base evidence must block instead of linting the full tree.
 * @return array{files:list<string>,fallback:bool,blocked:bool,reason:string} Selected files and explicit fallback/baseline evidence.
 */
function audit_lint_targets(
    array $extensions,
    bool $changedOnly,
    ?string $baseSha = null,
    bool $requireGitEvidence = false,
): array {
    global $root, $isAuthoringProfile;
    return \PhpGallery\Audit\select_lint_targets(
        $root,
        $extensions,
        $changedOnly,
        $baseSha,
        $requireGitEvidence,
        $isAuthoringProfile ? \PhpGallery\SourceContracts\inventory($root)['files'] : null,
    );
}

/**
 * Report syntax failures without echoing source excerpts from parser output.
 * @param array{exit_code:int,stdout:string,stderr:string,timed_out:bool,blocked?:bool,duration:float} $process Captured native parser result.
 * @param string $file Repository-relative source path.
 * @param string $language Rule prefix identifying the PHP or JavaScript parser.
 * @return string Source location and a syntax, timeout or launch diagnostic.
 */
function audit_lint_problem(array $process, string $file, string $language): string
{
    if ($process['timed_out']) {
        return $file . ': ' . $language . '.syntax parser timed out.';
    }
    if ($process['blocked'] ?? false) {
        return $file . ': ' . $language . '.syntax parser could not start.';
    }
    $output = audit_process_output($process);
    if (preg_match('/\bon line (\d+)\b/', $output, $location) !== 1) {
        preg_match('/^.*?:(\d+)(?::\d+)?\r?$/m', $output, $location);
    }
    preg_match('/(?:^|\R)(?:PHP\s+)?(?:Parse error|Fatal error|SyntaxError):\s*([^\r\n]+)/', $output, $detail);
    $message = preg_replace('/\s+in .+\s+on line \d+$/', '', $detail[1] ?? '');
    return $file . (isset($location[1]) ? ':' . $location[1] : '')
        . ': ' . $language . '.syntax ' . ($message === '' ? 'check failed.' : $message);
}

/**
 * Run PHP syntax validation over selected source files.
 *
 * @param bool $changedOnly True to select Git-changed files.
 * @param ?string $baseSha Optional immutable commit SHA for committed delta selection.
 * @param bool $requireGitEvidence True when missing Git/base evidence must block instead of linting the full tree.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array{total?:int,php?:int,failed?:int},summary:string,log:?string,details:array{selection?:string,problems?:list<string>}} Complete PHP file count, fallback reason and failed source paths; unavailable required evidence blocks.
 */
function audit_run_php_lint(
    bool $changedOnly,
    ?string $baseSha = null,
    bool $requireGitEvidence = false,
): array {
    global $root;
    $id = $changedOnly ? 'php-lint-changed' : 'php-lint';
    $label = $changedOnly ? 'PHP syntax (changed)' : 'PHP syntax';
    $started = microtime(true);
    try {
        $workers = worker_count();
    } catch (InvalidArgumentException $exception) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            $exception->getMessage(),
        );
    }
    $targets = audit_lint_targets(
        ['php'],
        $changedOnly,
        $baseSha,
        $requireGitEvidence,
    );
    if (!empty($targets['blocked'])) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            microtime(true) - $started,
            [],
            'Changed-source lint requires a resolvable immutable PHP_GALLERY_SOURCE_BASE commit.',
            null,
            ['problems' => [
                'Git history or the requested comparison base is unavailable.',
            ]],
        );
    }
    $files = $targets['files'];
    $failed = [];
    $problems = [];
    $log = [$label];

    // Syntax parsing needs no installed extensions or php.ini startup work.
    foreach (run_file_checks(
        $files,
        [PHP_BINARY, '-n', '-l'],
        $root,
        $workers,
        15,
    ) as $index => $process) {
        $file = $files[$index];
        audit_record_slow_check(
            'PHP lint ' . relative_path($file, $root),
            (float) $process['duration'],
        );
        if ((int) $process['exit_code'] !== 0 || $process['timed_out']) {
            $path = relative_path($file, $root);
            $failed[] = $path;
            $problems[] = audit_lint_problem($process, $path, 'php');
            $log[] = '[FAIL] ' . $path;
            $log[] = audit_process_output($process);
        } else {
            $log[] = '[PASS] ' . relative_path($file, $root);
        }
    }

    $status = $failed === [] ? STATUS_PASS : STATUS_FAIL;
    $summary =
        count($files)
        . ' PHP files; '
        . $targets['reason']
        . ($failed !== [] ? ', ' . count($failed) . ' failed' : '');
    $logPath = audit_write_log($id, $log);
    return task_result(
        $id,
        $label,
        $status,
        microtime(true) - $started,
        [
            'total' => count($files),
            'php' => count($files),
            'failed' => count($failed),
        ],
        $summary,
        $logPath,
        [
            'selection' => $targets['reason'],
            'problems' => $problems,
        ],
    );
}

/**
 * Run Node syntax validation over selected JavaScript and MJS source files.
 *
 * @param bool $changedOnly True to select Git-changed files.
 * @param ?string $node Node executable.
 * @param ?string $baseSha Optional immutable commit SHA for committed delta selection.
 * @param bool $requireGitEvidence True when missing Git/base evidence must block instead of linting the full tree.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array{total?:int,js?:int,mjs?:int,failed?:int},summary:string,log:?string,details:array{selection?:string,problems?:list<string>}} Separate complete JS/MJS counts and failed source paths; missing Node or required Git evidence blocks.
 */
function audit_run_js_lint(
    bool $changedOnly,
    ?string $node,
    ?string $baseSha = null,
    bool $requireGitEvidence = false,
): array {
    global $root, $isAuthoringProfile;
    $id = $changedOnly ? 'js-lint-changed' : 'js-lint';
    $label = $changedOnly ? 'JavaScript syntax (changed)' : 'JavaScript syntax';
    if ($node === null) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            'Node executable was not found.',
            null,
            ['problems' => [
                'Node is required for JavaScript syntax validation.',
            ]],
        );
    }

    $started = microtime(true);
    try {
        $workers = worker_count();
    } catch (InvalidArgumentException $exception) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            0.0,
            [],
            $exception->getMessage(),
        );
    }
    $targets = audit_lint_targets(
        $isAuthoringProfile ? ['js', 'mjs', 'cjs'] : ['js', 'mjs'],
        $changedOnly,
        $baseSha,
        $requireGitEvidence,
    );
    if (!empty($targets['blocked'])) {
        return task_result(
            $id,
            $label,
            STATUS_BLOCKED,
            microtime(true) - $started,
            [],
            'Changed-source lint requires a resolvable immutable PHP_GALLERY_SOURCE_BASE commit.',
            null,
            ['problems' => [
                'Git history or the requested comparison base is unavailable.',
            ]],
        );
    }
    $files = $targets['files'];
    $failed = [];
    $problems = [];
    $log = [$label];
    foreach (run_javascript_file_checks(
        $files,
        $node,
        $root,
        $workers,
        15,
    ) as $index => $process) {
        $file = $files[$index];
        audit_record_slow_check(
            'JS lint ' . relative_path($file, $root),
            (float) $process['duration'],
        );
        if ((int) $process['exit_code'] !== 0 || $process['timed_out']) {
            $path = relative_path($file, $root);
            $failed[] = $path;
            $problems[] = audit_lint_problem($process, $path, 'javascript');
            $log[] = '[FAIL] ' . $path;
            $log[] = audit_process_output($process);
        } else {
            $log[] = '[PASS] ' . relative_path($file, $root);
        }
    }

    $status = $failed === [] ? STATUS_PASS : STATUS_FAIL;
    $fileCounts = array_count_values(array_map(
        static fn(string $file): string => strtolower(pathinfo($file, PATHINFO_EXTENSION)),
        $files,
    ));
    $jsCount = $fileCounts['js'] ?? 0;
    $mjsCount = $fileCounts['mjs'] ?? 0;
    $cjsCount = $fileCounts['cjs'] ?? 0;
    $summary =
        $jsCount
        . ' JS / '
        . $mjsCount
        . ' MJS files; '
        . ($cjsCount > 0 ? $cjsCount . ' CJS files; ' : '')
        . $targets['reason']
        . ($failed !== [] ? ', ' . count($failed) . ' failed' : '');
    $logPath = audit_write_log($id, $log);
    return task_result(
        $id,
        $label,
        $status,
        microtime(true) - $started,
        [
            'total' => count($files),
            'js' => $jsCount,
            'mjs' => $mjsCount,
            'failed' => count($failed),
        ] + ($isAuthoringProfile ? ['cjs' => $cjsCount] : []),
        $summary,
        $logPath,
        [
            'selection' => $targets['reason'],
            'problems' => $problems,
        ],
    );
}

/**
 * Run git diff --check when the audit is executing inside a Git checkout.
 *
 * @param ?string $git Git executable.
 * @param ?string $base Exact develop commit for a focused qualification, when selected.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array<string,mixed>} Normalized Git whitespace-check task result.
 */
function audit_run_git_diff_check(?string $git, ?string $base = null): array
{
    global $root;
    if ($git === null || (!is_dir($root . '/.git') && !is_file($root . '/.git'))) {
        return task_result(
            'git-diff-check',
            'Git whitespace check',
            STATUS_SKIP,
            0.0,
            [],
            'Git checkout metadata is unavailable in this source package.',
        );
    }
    $arguments = $base === null ? ['diff', '--check'] : ['diff', '--check', $base, '--'];
    $process = run_process([$git, ...$arguments], $root, 30);
    $output = audit_process_output($process);
    $logPath = audit_write_log('git-diff-check', ['git ' . implode(' ', $arguments), $output]);
    return task_result(
        'git-diff-check',
        'Git whitespace check',
        (int) $process['exit_code'] === 0 ? STATUS_PASS : STATUS_FAIL,
        (float) $process['duration'],
        [],
        (int) $process['exit_code'] === 0
            ? 'Passed.'
            : 'Whitespace errors detected.',
        $logPath,
        (int) $process['exit_code'] === 0
            ? []
            : ['problems' => ['git diff --check reported whitespace errors.']],
    );
}

/**
 * Return the console label used while a suite is running.
 *
 * @param string $suiteId Stable suite identifier.
 * @return string Human-readable suite label.
 */
function audit_suite_console_label(string $suiteId): string
{
    return match ($suiteId) {
        'thumbnail-batch-http' => 'Disposable thumbnail batch HTTP',
        'issue-362-c1-tree-http' => 'Current-SHA gallery tree HTTP diagnostics',
        'winapp-qt-interactions' => 'Native Qt interaction benchmark',
        'winapp-frozen-installer' => 'Real WinApp frozen executable and installer build',
        'php-regression' => 'PHP regression',
        'thumbnail-batch' => 'Thumbnail batch PHP regression',
        'gallery-request' => 'Gallery request-path PHP regression',
        'log-archive-capacity' => 'Admin log archive capacity',
        'log-export-capacity' => 'Admin log TXT export capacity',
        'php-fast' => 'PHP regression (fast)',
        'packaging' => 'Production packaging policy and smoke',
        'production-package' => 'Required production packaging',
        'runtime-performance' => 'Runtime performance probes',
        'mvc-boundaries' => 'MVC layer boundaries',
        'source-contract-inventory' => 'Source contract inventory',
        'python-import-policy' => 'Python import policy (all sources)',
        'source-documentation-changed' => 'Changed declaration documentation',
        'source-headers-changed' => 'Changed source native headers',
        'source-policy-changed' => 'Changed runtime policy documentation',
        'node-fast' => 'Node regression (fast)',
        'node-full' => 'Node regression',
        'browser-map' => 'Chromium browser integration',
        'browser-linking' => 'Repeated claim and revocation browser diagnostics',
        'website' => 'Static project website',
        'winapp' => 'WinApp regression',
        'winapp-partitioned' => 'WinApp complete regression (fourteen bounded child partitions)',
        'winapp-simbrief-preview' => 'WinApp SimBrief Photos preview',
        'winapp-watcher-liveness' => 'WinApp Qt Watcher liveness regressions',
        'winapp-watcher-capacity' => 'WinApp Watcher journal capacity benchmark',
        'winapp-command-help' => 'WinApp native command help regressions',
        'mutation-contracts' => 'Admin mutation contracts',
        'version-audit' => 'Runtime hardening audit',
        'php-lint' => 'PHP syntax',
        'php-lint-changed' => 'PHP syntax (changed)',
        'js-lint' => 'JavaScript syntax',
        'js-lint-changed' => 'JavaScript syntax (changed)',
        'ci-workflow-contract' => 'CI workflow contracts',
        'shared-thumbnail-contracts' => 'Shared thumbnail contracts',
        'readability-contract' => 'Readability report contracts',
        'readability-advisory' => 'Advisory readability report',
        'release-consistency' => 'Release consistency',
        'manifest' => 'Generated candidate artifacts',
        'generated-source-check' => 'Candidate translations and runtime plans',
        'git-diff-check' => 'Git whitespace check',
        default => $suiteId,
    };
}

$releaseSnapshotBefore = null;
$releaseSnapshotAfter = null;
$manualReviewSummary = null;
if ($profileLabel === 'release') {
    try {
        require_once __DIR__ . '/release_qualification_lib.php';
        $releaseSnapshotBefore = \PhpGallery\ReleaseQualification\snapshot(
            $root,
            \PhpGallery\Release\detect_cms_version($root),
        );
    } catch (Throwable) {
        // Continue useful diagnostics; the consistency task is blocked below.
    }
}

$suiteCount = count($suiteIds);
fwrite(
    STDOUT,
    'PHP Gallery audit | Profile: '
        . $profileLabel
        . ' | Suites: '
        . $suiteCount
        . "\n",
);
fwrite(STDOUT, str_repeat('=', 72) . "\n");
fflush(STDOUT);
if ($isAuthoringProfile) {
    $runtimeTask = $tasks[0];
    fwrite(STDOUT, '[prerequisites] ' . $runtimeTask['status'] . ' ' . $runtimeTask['summary'] . "\n");
    fwrite(STDOUT, \PhpGallery\Audit\render_console_problems($runtimeTask));
}
if ($tracksWorktree) {
    if ($sourceIdentity['worktree_sha256'] !== null) {
        fwrite(
            STDOUT,
            'HEAD ' . $sourceIdentity['head_sha']
                . ' | Base ' . $sourceIdentity['comparison_base']
                . ' | Worktree ' . $sourceIdentity['worktree_sha256'] . "\n",
        );
        if ($sourceIdentity['partially_staged_paths'] > 0) {
            fwrite(STDOUT, 'Partially staged paths: ' . $sourceIdentity['partially_staged_paths']
                . '. Review the index and verify the actual commit before protected integration.' . "\n");
        }
    }
}
if ($delegatedToPreflight !== []) {
    fwrite(
        STDOUT,
        'Delegated to required exact-candidate preflight (not a local PASS): '
            . implode(', ', $delegatedToPreflight)
            . "\n",
    );
}
if ($delegatedToPackaging !== []) {
    fwrite(
        STDOUT,
        'Delegated to required exact-candidate Linux/Windows production-package owners (not a local PASS): packaging'
            . "\n",
    );
}
if ($delegatedToParallelOwners !== []) {
    fwrite(
        STDOUT,
        'Expected separate same-candidate owners (each provides its own evidence): '
            . implode(', ', array_column($delegatedToParallelOwners, 'owner'))
            . "\n",
    );
}

foreach ($suiteIds as $suiteIndex => $suiteId) {
    $position = $suiteIndex + 1;
    $consoleLabel = audit_suite_console_label($suiteId);
    $localProgress?->start($suiteId);
    $usingPriorNodeEvidence = $suiteId === 'node-full' && $focusedNodeEvidence !== null;
    fwrite(
        STDOUT,
        '['
            . $position
            . '/'
            . $suiteCount
            . ($usingPriorNodeEvidence ? '] REUSE   ' : '] RUN     ')
            . $consoleLabel
            . "\n",
    );
    fflush(STDOUT);

    $focusedBrowserProblem = null;
    if ($isLocalFocusedProfile && $suiteId === 'browser-map') {
        try {
            PhpGallery\Audit\audit_local_browser($root, $node ?? '', $browser, false);
        } catch (RuntimeException|InvalidArgumentException $exception) {
            $focusedBrowserProblem = $exception->getMessage();
        }
    }
    $task = null;
    if ($focusedBrowserProblem !== null) {
        $task = task_result($suiteId, $consoleLabel, STATUS_BLOCKED, 0.0, [], $focusedBrowserProblem);
    } elseif ($usingPriorNodeEvidence) {
        $task = task_result(
            $suiteId, $consoleLabel, STATUS_PASS, 0.0, [],
            'Reused prior local Node execution at ' . $focusedNodeEvidence['head_sha'] . '.',
            $focusedNodeEvidence['report'], ['reused' => $focusedNodeEvidence],
        );
    }
    $task ??= match ($suiteId) {
        'winapp-qt-interactions' => audit_run_winapp_qt_interactions($python),
        'winapp-frozen-installer' => audit_run_winapp_frozen_installer($python),
        'thumbnail-batch-http' => audit_run_php_command(
            'thumbnail-batch-http',
            'Disposable thumbnail batch HTTP',
            'tools/perf/issue_362_a1_ci.php',
            ['--thumbnail-batch'],
            AUDIT_THUMBNAIL_BATCH_HTTP_TIMEOUT_SECONDS,
        ),
        'issue-362-c1-tree-http' => audit_run_php_command(
            'issue-362-c1-tree-http',
            'Current-SHA gallery tree HTTP diagnostics',
            'tools/perf/issue_362_a1_ci.php',
            ['--tree-catalogue'],
            AUDIT_C1_TREE_HTTP_TIMEOUT_SECONDS,
        ),
    'php-regression' => audit_run_php_regression(
            $registry,
            'php-regression',
            $profileLabel === 'hosted-full' ? $phpShard : null,
        ),
        'php-fast' => audit_run_php_regression($registry, 'php-fast'),
        'thumbnail-batch' => audit_run_php_regression($registry, 'thumbnail-batch'),
        'gallery-request' => audit_run_php_regression($registry, 'gallery-request'),
        'log-archive-capacity', 'log-export-capacity' => audit_run_php_regression($registry, $suiteId),
        'packaging' => audit_run_php_regression($registry, 'packaging'),
        'production-package' => audit_run_production_package($registry),
        'runtime-performance' => audit_run_runtime_performance($registry),
        'mvc-boundaries' => audit_run_mvc_boundaries(),
        'source-contract-inventory' => audit_run_source_contract_inventory(),
        'python-import-policy' => audit_run_source_contract(
            'python-import-policy',
            'Python import policy (all sources)',
            'check_python_import_policy.php',
            'python_import_policy_json',
            false,
        ),
        'source-documentation-changed' => audit_run_source_contract(
            'source-documentation-changed',
            'Changed declaration documentation',
            'check_source_documentation.php',
            'changed_documentation_json',
        ),
        'source-headers-changed' => audit_run_changed_source_headers(),
        'source-policy-changed' => audit_run_source_contract(
            'source-policy-changed',
            'Changed runtime policy documentation',
            'check_policy_constants.php',
            'changed_policy_json',
        ),
        'node-fast' => audit_run_node_suite(
            'node-fast',
            'Node regression (fast)',
            audit_select_node_tests($registry, false),
            $node,
        ),
        'node-full' => audit_run_node_suite(
            'node-full',
            'Node regression',
            audit_select_node_tests($registry, true),
            $node,
        ),
        'browser-map' => audit_run_node_suite(
            'browser-map',
            'Chromium browser integration',
            audit_select_node_tests($registry, true, true),
            $node,
            $browser,
        ),
        'browser-linking' => audit_run_node_suite(
            'browser-linking',
            'Repeated claim and revocation browser diagnostics',
            array_intersect_key(
                audit_select_node_tests($registry, true, true, true),
                ['app_linking_origin_browser_repeat_test.mjs' => true],
            ),
            $node,
            $browser,
        ),
        'website' => audit_run_node_suite(
            'website',
            'Static project website',
            $registry['website_tests'],
            $node,
            $browser,
        ),
        'shared-thumbnail-contracts' => audit_run_php_command(
            'shared-thumbnail-contracts',
            'Shared thumbnail contracts',
            'tests/thumbnail_editor_preload_test.php',
            ['--shared-contracts'],
            requiredTests: $registry['shared_thumbnail_contracts'],
        ),
        'ci-workflow-contract' => audit_run_php_command(
            'ci-workflow-contract',
            'CI workflow contracts',
            'tests/gallery_workflow_ci_trigger_policy_test.php',
        ),
        'readability-contract' => audit_run_php_command(
            'readability-contract',
            'Readability report contracts',
            'tests/readability_report_test.php',
            [],
            AUDIT_READABILITY_CONTRACT_TIMEOUT_SECONDS,
        ),
        'readability-advisory' => audit_run_readability($python),
        'release-consistency' => audit_run_php_command(
            'release-consistency',
            'Release consistency',
            'scripts/check_release.php',
            ['--quiet'],
            30,
        ),
        'winapp' => $profileLabel === 'portable'
            ? array_replace(
                audit_run_winapp_partitioned($python),
                ['id' => 'winapp'],
            )
            : audit_run_winapp($python),
        'winapp-partitioned' => audit_run_winapp_partitioned($python),
        'winapp-simbrief-preview', 'winapp-watcher-liveness',
        'winapp-watcher-capacity', 'winapp-command-help' =>
            audit_run_winapp($python, $suiteId),
        'mutation-contracts' => audit_run_php_command(
            'mutation-contracts',
            'Admin mutation contracts',
            'scripts/check_admin_mutation_contracts.php',
        ),
        'version-audit' => audit_run_php_command(
            'version-audit',
            'Runtime hardening audit',
            'tests/version_094_audit_hardening.php',
        ),
        'php-lint' => audit_run_php_lint(false),
        'php-lint-changed' => audit_run_php_lint(
            true,
            $isAuthoringProfile ? $sourceIdentity['comparison_base'] : $basicChangedLintBase,
            $isAuthoringProfile || $basicChangedLintRequiresBase,
        ),
        'js-lint' => audit_run_js_lint(false, $node),
        'js-lint-changed' => audit_run_js_lint(
            true,
            $node,
            $isAuthoringProfile ? $sourceIdentity['comparison_base'] : $basicChangedLintBase,
            $isAuthoringProfile || $basicChangedLintRequiresBase,
        ),
        'manifest' => audit_run_php_command(
            'manifest',
            'Generated candidate artifacts',
            'scripts/prepare_candidate.php',
            ['--check'],
            180,
        ),
        'generated-source-check' => audit_run_php_command(
            'generated-source-check',
            'Candidate translations and runtime plans',
            'scripts/prepare_candidate.php',
            ['--check-source'],
            180,
        ),
        'git-diff-check' => audit_run_git_diff_check($git, $isLocalFocusedProfile ? $plan['develop'] : null),
    };
    if (($isAuthoringProfile || $isLocalIntegrationProfile || $isLocalFocusedProfile) && $task['status'] === STATUS_SKIP) {
        $task['status'] = STATUS_BLOCKED;
        $task['details']['problems'][] = $isLocalIntegrationProfile
            ? 'Local integration requires this suite to complete.'
            : 'Authoring requires this selected source check to complete.';
    }
    if ($isLocalFocusedProfile && ($task['counts']['skipped'] ?? 0) > 0) {
        $task['status'] = STATUS_BLOCKED;
        $task['details']['problems'][] = 'Focused qualification requires every selected case to execute.';
    }
    $tasks[] = $task;
    $localProgress?->record($suiteId, $task);

    $statusText = str_pad((string) $task['status'], 8);
    fwrite(
        STDOUT,
        '['
            . $position
            . '/'
            . $suiteCount
            . '] '
            . $statusText
            . ' '
            . $task['label']
            . ' '
            . format_duration((float) $task['duration_seconds'])
            . '  '
            . $task['summary']
            . "\n",
    );
    fwrite(STDOUT, \PhpGallery\Audit\render_console_problems($task));
    fflush(STDOUT);
    if ($task['status'] !== STATUS_PASS
        && (($isLocalIntegrationProfile && $diagnosticInventory === null
            && in_array($suiteId, $profiles['candidate-preflight'], true))
            || ($isLocalFocusedProfile && in_array($suiteId, $profiles['local-focused'], true)))) {
        break;
    }
}

if ($tracksWorktree) {
    $identityProblem = $sourceIdentity['blocker'];
    $finalWorktreeIdentity = null;
    if ($suiteIds !== []) {
        $identityCheckStarted = microtime(true);
        $finalWorktreeIdentity = audit_authoring_source_identity($root, $git, $requestedSourceBase);
        $authoringIdentityDuration += microtime(true) - $identityCheckStarted;
        if ($finalWorktreeIdentity !== $sourceIdentity) {
            $identityProblem = $finalWorktreeIdentity['blocker']
                ?? 'HEAD, base, index or source bytes changed during the audit. Rerun after edits finish.';
        }
    }
    if ($isLocalFocusedProfile) {
        $currentDevelop = run_process([$git, 'rev-parse', '--verify', 'refs/remotes/origin/develop^{commit}'], $root);
        $currentBranch = run_process([$git, 'symbolic-ref', '--short', 'HEAD'], $root);
        if ($currentDevelop['exit_code'] !== 0 || trim($currentDevelop['stdout']) !== $plan['develop']
            || $currentBranch['exit_code'] !== 0 || trim($currentBranch['stdout']) !== $plan['branch']) {
            $identityProblem ??= 'The develop comparison ref or working branch changed during focused qualification.';
        }
        if ($focusedNodeEvidence !== null
            && PhpGallery\Audit\audit_focused_node_inputs($root, $node, $git, $sourceIdentity, $diagnosticSelection) !== $focusedNodeInputs) {
            $identityProblem ??= 'The reused Node inputs changed during focused qualification.';
        }
    }
    $sourceTask = task_result(
        $profileLabel . '-source-state',
        $isAuthoringProfile ? 'Authoring source identity' : 'Local integration source identity',
        $identityProblem === null ? STATUS_PASS : STATUS_BLOCKED,
        $authoringIdentityDuration,
        ['source_files' => $sourceIdentity['source_files']],
        $identityProblem ?? 'Captured worktree bytes and separate index provenance.',
        null,
        [
            'source_after' => $finalWorktreeIdentity,
            'problems' => $identityProblem === null ? [] : [$identityProblem],
        ],
    );
    $tasks[] = $sourceTask;
    fwrite(STDOUT, '[source] ' . $sourceTask['status'] . ' ' . $sourceTask['summary'] . "\n");
}

// The delegated preflight ran before disposable DB tests. Guard their final
// checkout bytes and exact Git identity without repeating expensive codegen.
if ($delegatedToPreflight !== []) {
    $integrityStarted = microtime(true);
    $finalSourceIdentity = \PhpGallery\Audit\audit_source_identity(
        $root,
        $git,
        (string) $sourceIdentity['requested_base'],
    );
    $integrity = audit_delegated_checkout_integrity(
        $sourceIdentity,
        $finalSourceIdentity,
    );
    $integrityPassed = $integrity['status'] === STATUS_PASS;
    $integritySummary = $integrityPassed
        ? 'Candidate checkout and comparison base remained clean and unchanged after tests.'
        : 'Delegated manifest post-test integrity is not qualified: '
        . $integrity['reason'];
    $integrityTask = task_result(
        'delegated-manifest-post-test-integrity',
        'Delegated manifest post-test checkout integrity',
        $integrity['status'],
        microtime(true) - $integrityStarted,
        [],
        $integritySummary,
        null,
        [
            'source_after' => $finalSourceIdentity,
            'problems' => $integrityPassed ? [] : [$integritySummary],
        ],
    );
    $tasks[] = $integrityTask;
    fwrite(
        STDOUT,
        '[post-test] '
            . $integrityTask['status']
            . ' '
            . $integritySummary
            . "\n",
    );
}

// Each split hosted owner proves it left the exact candidate and comparison base clean.
if ($phpShard !== null) {
    $integrityStarted = microtime(true);
    $finalSourceIdentity = PhpGallery\Audit\audit_source_identity(
        $root,
        $git,
        (string) $sourceIdentity['requested_base'],
    );
    $integrity = audit_delegated_checkout_integrity(
        $sourceIdentity,
        $finalSourceIdentity,
    );
    $integrityPassed = $integrity['status'] === STATUS_PASS;
    $integritySummary = $integrityPassed
        ? 'Parallel owner preserved the exact clean candidate and comparison base.'
        : 'Parallel owner checkout integrity is not qualified: '
        . $integrity['reason'];
    $integrityTask = task_result(
        'parallel-owner-checkout-integrity',
        'Parallel owner checkout integrity',
        $integrity['status'],
        microtime(true) - $integrityStarted,
        [],
        $integritySummary,
        null,
        [
            'owner' => $phpShard['owner'],
            'candidate' => $phpShard['candidate'],
            'source_after' => $finalSourceIdentity,
            'problems' => $integrityPassed ? [] : [$integritySummary],
        ],
    );
    $tasks[] = $integrityTask;
    fwrite(
        STDOUT,
        '[post-test] '
            . $integrityTask['status']
            . ' '
            . $integritySummary
            . "\n",
    );
}

if (
    $profileLabel === 'candidate-preflight'
    && !audit_required_suite_pass($tasks, 'manifest')
) {
    $tasks[] = task_result(
        'candidate-preflight-manifest-owner',
        'Mandatory generated-artifact freshness owner',
        STATUS_BLOCKED,
        0.0,
        [],
        'The candidate preflight requires exactly one individual manifest PASS.',
        null,
        ['problems' => [
            'Missing, duplicated, skipped, blocked or failed manifest owner.',
        ]],
    );
}

if ($profileLabel === 'release') {
    try {
        $releaseSnapshotAfter = \PhpGallery\ReleaseQualification\snapshot(
            $root,
            \PhpGallery\Release\detect_cms_version($root),
        );
        $record = \PhpGallery\ReleaseQualification\load_record(
            $root,
            $releaseSnapshotAfter,
        );
        $qualification = \PhpGallery\ReleaseQualification\qualification_status(
            $record ?? \PhpGallery\ReleaseQualification\empty_record(
                $releaseSnapshotAfter,
            ),
            'pre-publication',
            $record !== null,
        );
        $manualReviewSummary =
            'Outstanding pre-publication manual checks: '
            . (
                $qualification['unresolved'] === []
                    ? 'none'
                    : implode(', ', $qualification['unresolved'])
            )
            . '. Post-publication checks: '
            . (
                $qualification['later'] === []
                    ? 'none'
                    : implode(', ', $qualification['later'])
            )
            . '.';
    } catch (Throwable) {
        $manualReviewSummary = 'Manual qualification evidence unavailable; no human approval is implied.';
    }
    $tasks = \PhpGallery\Audit\bind_release_source_identity(
        $tasks,
        $releaseSnapshotBefore,
        $releaseSnapshotAfter,
    );
}

if ($isAuthoringProfile && !$persistReports) {
    try {
        $scratchRemoved = audit_cleanup_authoring_reports($runDirectory);
    } catch (Throwable) {
        $scratchRemoved = false;
    }
    if (!$scratchRemoved) {
        $problem = 'Could not remove authoring scratch files at ' . $runDirectory . '.';
        $tasks[] = task_result('authoring-cleanup', 'Authoring scratch cleanup', STATUS_BLOCKED, 0.0, [], $problem);
        fwrite(STDOUT, '[cleanup] BLOCKED ' . $problem . PHP_EOL);
    }
}

usort(
    $slowChecks,
    static fn(array $left, array $right): int => (
        $right['duration_seconds'] <=> $left['duration_seconds']
    ),
);
$slowChecks = array_slice($slowChecks, 0, 10);
$status = overall_status($tasks);
$duration = microtime(true) - $startedClock;

$report = [
    'schema_version' => 1,
    'status' => $status,
    'profile' => $profileLabel,
    'delegated_to_preflight' => $delegatedToPreflight,
    'delegated_to_packaging' => $delegatedToPackaging,
    'delegated_to_parallel_owners' => $delegatedToParallelOwners,
    'parallel_owner' => $phpShard === null
        ? null
        : [
            'profile' => $profileLabel,
            'owner' => $phpShard['owner'],
            'candidate' => $phpShard['candidate'],
            'comparison_base' => $sourceIdentity['comparison_base'],
            'database' => $phpShard['database'],
            'shard_index' => $phpShard['index'],
            'shard_total' => $phpShard['total'],
        ],
    'started_at' => $startedAt->format(DATE_ATOM),
    'duration_seconds' => round($duration, 4),
    'source' => $sourceIdentity,
    'environment' => $environment,
    'platform' => PHP_OS_FAMILY . '/' . php_uname('m'),
    'tasks' => $tasks,
    'slowest' => $slowChecks,
    'report_files' => [
        'markdown' => relative_path($markdownPath, $root),
        'json' => relative_path($jsonPath, $root),
        'run_directory' => relative_path($runDirectory, $root),
    ],
];

if (getenv('GITHUB_ACTIONS') === 'true') {
    $report['diagnostic_run'] = [
        'id' => getenv('GITHUB_RUN_ID') ?: null,
        'attempt' => getenv('GITHUB_RUN_ATTEMPT') ?: null,
        'job' => getenv('GITHUB_JOB') ?: null,
        'workflow_sha' => getenv('GITHUB_WORKFLOW_SHA') ?: null,
    ];
}

if ($profileLabel === 'hosted-full-db') {
    $database = (string) getenv('GALLERY_WORKFLOW_CI_DATABASE');
    $report['database_owner_policy'] = [
        'database' => $database,
        'allowed_skips' => $registry['hosted_full_database_allowed_skips'][$database] ?? null,
    ];
}

if ($profileLabel === 'release') {
    $report['source_fingerprint_before'] =
        $releaseSnapshotBefore['fingerprint'] ?? null;
    $report['source_fingerprint_after'] =
        $releaseSnapshotAfter['fingerprint'] ?? null;
    $report['manual_review_summary'] = $manualReviewSummary;
}

if ($isAuthoringProfile) {
    $report['selected_suites'] = $selectedSuiteIds;
}
if ($isLocalFocusedProfile) {
    $report['local_plan'] = $plan;
    if ($focusedNodeInputs !== null && $focusedNodeEvidence === null
        && PhpGallery\Audit\audit_focused_node_inputs($root, $node, $git, $sourceIdentity, $diagnosticSelection) === $focusedNodeInputs) {
        $report['focused_node_inputs'] = $focusedNodeInputs;
    }
}
if ($localPreflight !== null) {
    $report['local_preflight'] = $localPreflight;
}

if ($persistReports) {
    $sourceFailuresPath = PhpGallery\Audit\write_source_failures(
        $report,
        $root,
        $runDirectory,
    );
    if ($sourceFailuresPath !== null) {
        $report['report_files']['source_failures'] = $sourceFailuresPath;
    }
    $json = json_encode(
        $report,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );
    if ($json === false) {
        fwrite(STDERR, "Unable to encode audit JSON report.\n");
        exit(2);
    }
    write_text_file($runJsonPath, $json . "\n");
    $markdown = render_markdown_report($report);
    write_text_file($runMarkdownPath, $markdown);
    try {
        if ($jsonPath !== $runJsonPath) {
            write_text_file($jsonPath, $json . "\n", $isAuthoringProfile);
        }
        if ($markdownPath !== $runMarkdownPath) {
            write_text_file($markdownPath, $markdown, $isAuthoringProfile);
        }
    } catch (RuntimeException $exception) {
        $localProgress?->finish(STATUS_BLOCKED, exit_code_for_status(STATUS_BLOCKED));
        fwrite(STDERR, 'BLOCKED ' . $exception->getMessage() . PHP_EOL);
        exit(2);
    }
}
$localProgress?->finish($status, exit_code_for_status($status), relative_path($runJsonPath, $root));
if ($status !== STATUS_PASS && getenv('GITHUB_ACTIONS') === 'true') {
    require_once __DIR__ . '/audit_failure_inventory.php';
    PhpGallery\Audit\failure_inventory_publish($report, relative_path($runJsonPath, $root));
}

fwrite(STDOUT, str_repeat('-', 72) . "\n");
fwrite(
    STDOUT,
    'Result: '
        . $status
        . ' | Profile: '
        . $profileLabel
        . ' | Duration: '
        . format_duration($duration)
        . "\n",
);
if ($manualReviewSummary !== null) {
    fwrite(
        STDOUT,
        $manualReviewSummary
            . "\nAutomated results are separate from manual qualification; use scripts/release_qualification.php check.\n",
    );
}
if ($persistReports) {
    fwrite(STDOUT, 'Report: ' . relative_path($markdownPath, $root) . "\n");
    if (isset($report['report_files']['source_failures'])) {
        fwrite(
            STDOUT,
            'Complete source failures: '
                . $report['report_files']['source_failures']
                . "\n",
        );
    }
} elseif (!$isAuthoringProfile) {
    @rmdir($runDirectory);
}

exit(exit_code_for_status($status));
