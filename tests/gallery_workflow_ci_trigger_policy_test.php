<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/gallery_workflow_ci_trigger_policy_test.php
 * Module Type: Regression Test
 * Purpose: Exercise the actual CI bootstrap with inert database and environment adapters.
 * Responsibilities:
 *   - Refuse account changes before explicit disposable-service ownership checks
 *   - Require a schema-local migration grant without trigger or server-global authority
 *   - Keep root credentials and privileged bootstrap access out of the audit child
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace GalleryWorkflowCiPolicyFixture {
    /**
     * Read only the in-memory case environment, never the machine environment.
     *
     * @param ?string $name Optional environment variable name.
     * @return array<string,string>|string|false Complete fixture environment, selected value or confirmed absence.
     */
    function getenv(?string $name = null): array|string|false
    {
        $environment =
            $GLOBALS['gallery_workflow_ci_policy_state']['environment'];
        return $name === null ? $environment : $environment[$name] ?? false;
    }

    /**
     * Set or remove only an in-memory fixture environment entry.
     *
     * @param string $assignment Variable assignment, or name to remove.
     * @return bool Always true for this explicit fixture adapter.
     */
    function putenv(string $assignment): bool
    {
        $parts = explode('=', $assignment, 2);
        if (count($parts) === 1) {
            unset(
                $GLOBALS['gallery_workflow_ci_policy_state']['environment'][$parts[0]],
            );
        } else {
            $GLOBALS['gallery_workflow_ci_policy_state']['environment'][$parts[0]] =
                $parts[1];
        }
        return true;
    }

    /**
     * Suppress the readiness retry delay in the inert connection fixture.
     *
     * @param int $microseconds Original bootstrap retry interval.
     * @return void
     */
    function usleep(int $microseconds): void
    {
        \GalleryWorkflow\check(
            $microseconds === 500000,
            'Unexpected CI retry interval.',
        );
    }
}

namespace {
    require_once __DIR__ . '/support/gallery_workflow_safety.php';
    require_once __DIR__ . '/support/php_source.php';

    use function GalleryWorkflow\check;

    /** In-memory query result; no PDO statement is prepared against a server. */
    final class GalleryWorkflowCiPolicyStatement extends PDOStatement
    {
        /**
         * Retain one configured ownership result.
         *
         * @param string|false $value Service hostname or simulated unavailable observation.
         * @return void
         */
        public function __construct(
            private string|false $value,
        ) {}

        /**
         * Return the configured scalar ownership result.
         *
         * @param int $column Requested scalar column.
         * @return string|false Configured hostname; no server query is issued.
         */
        public function fetchColumn(int $column = 0): string|false
        {
            return $this->value;
        }
    }

    /** Inert root-bootstrap adapter; constructing it never opens a connection. */
    final class GalleryWorkflowCiPolicyConnection extends PDO
    {
        /**
         * Record a validated loopback CI connection attempt without connecting.
         *
         * @param string $dsn Bootstrap-generated loopback DSN.
         * @param ?string $username Expected CI bootstrap principal.
         * @param ?string $password In-memory fixture bootstrap credential.
         * @param array<int,int>|null $options PDO attribute/value map, normally exception error mode.
         * @return void
         */
        public function __construct(
            string $dsn,
            ?string $username = null,
            ?string $password = null,
            ?array $options = null,
        ) {
            $state = &$GLOBALS['gallery_workflow_ci_policy_state'];
            $state['connections']++;
            check(
                $dsn === 'mysql:host=127.0.0.1;port=13316'
                    && $username === 'root'
                    && $password === 'fixture-root-only',
                'Bootstrap connection escaped fixture expectations.',
            );
        }

        /**
         * Observe only the disposable service identity through local fixture data.
         *
         * @param string $query Actual bootstrap identity statement.
         * @param ?int $fetchMode Optional requested PDO mode.
         * @param int|string|array<array-key,mixed> ...$fetchModeArgs Optional PDO fetch configuration; unused by the identity query.
         * @source-contract-opaque-param fetchModeArgs Unused PDO-compatible variadic values are neither inspected nor forwarded by this identity fixture.
         * @return PDOStatement|false In-memory result; never queries a server.
         */
        public function query(
            string $query,
            ?int $fetchMode = null,
            mixed ...$fetchModeArgs,
        ): PDOStatement|false {
            $state = &$GLOBALS['gallery_workflow_ci_policy_state'];
            $state['queries'][] = $query;
            check(
                $query === 'SELECT @@hostname',
                'CI bootstrap inspected server-global policy or unexpected metadata.',
            );
            return new GalleryWorkflowCiPolicyStatement($state['hostname']);
        }

        /**
         * Record only restricted account creation and the exact schema-local grant.
         *
         * @param string $statement Actual bootstrap statement.
         * @return int|false Zero affected rows for successful in-memory operations.
         */
        public function exec(string $statement): int|false
        {
            $state = &$GLOBALS['gallery_workflow_ci_policy_state'];
            if (str_starts_with(
                $statement,
                "CREATE USER 'gallery_workflow_runner'@'%' IDENTIFIED BY ",
            )) {
                $state['account_writes']++;
                return 0;
            }
            $grant =
                'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, CREATE TEMPORARY TABLES, ALTER, DROP, INDEX, REFERENCES ON '
                . chr(96)
                . 'gallery\\_workflow\\_%'
                . chr(96)
                . ".* TO 'gallery_workflow_runner'@'%'";
            check(
                $statement === $grant,
                'Bootstrap changed the schema-local runner grant or added unapproved privileges.',
            );
            $state['account_writes']++;
            return 0;
        }

        /**
         * Quote only the generated hexadecimal fixture password.
         *
         * @param string $string Generated runner password.
         * @param int $type PDO string parameter type.
         * @return string|false Locally quoted hexadecimal value.
         */
        public function quote(
            string $string,
            int $type = PDO::PARAM_STR,
        ): string|false {
            check(
                preg_match('/^[a-f0-9]{48}$/D', $string) === 1,
                'Unexpected CI generated credential format.',
            );
            return "'" . $string . "'";
        }
    }

    $source = (string) file_get_contents(
        dirname(__DIR__) . '/scripts/gallery_workflow_ci.php',
    );
    $startFound = preg_match(
        '/\bcheck\s*\(\s*getenv\s*\(\s*[\'\"]GITHUB_ACTIONS[\'\"]\s*\)\s*===\s*[\'\"]true[\'\"]\s*&&\s*getenv\s*\(\s*[\'\"]GALLERY_WORKFLOW_ENABLE[\'\"]\s*\)\s*===\s*[\'\"]disposable-only[\'\"]\s*,/s',
        $source,
        $startMatch,
        PREG_OFFSET_CAPTURE,
    );
    $start = $startFound === 1 ? $startMatch[0][1] : false;
    $endFound = preg_match(
        '/\$argv\s*=\s*\[\s*__FILE__\s*,\s*[\'\"]--audit[\'\"]\s*\]\s*;/s',
        $source,
        $endMatch,
        PREG_OFFSET_CAPTURE,
    );
    $end = $endFound === 1 ? $endMatch[0][1] : false;
    check(
        $start !== false && $end !== false && $end > $start,
        'CI bootstrap source boundary is missing.',
    );
    check(
        preg_match(
            '/\bputenv\s*\(\s*[\'\"]GALLERY_WORKFLOW_CI_ROOT_PASSWORD[\'\"]\s*\)\s*;/s',
            $source,
        ) === 1
            && str_contains(
                $source,
                'BLOCKED gallery workflow disposable CI provisioning',
            )
            && !str_contains($source, 'getMessage()'),
        'CI bootstrap leaked its root credential or raw diagnostics.',
    );
    check(
        !str_contains($source, '@@GLOBAL')
            && !str_contains($source, 'SET GLOBAL')
            && preg_match(
                '/GRANT[^\r\n]*(?:ALL PRIVILEGES|SUPER|TRIGGER)/i',
                $source,
            ) !== 1,
        'CI bootstrap retained a server-global or trigger privilege assumption.',
    );
    $body = substr($source, $start, $end - $start);
    $startupPolicyCount = preg_match_all(
        '/^const GALLERY_WORKFLOW_CI_DATABASE_(?:STARTUP_ATTEMPTS|RETRY_DELAY_MICROSECONDS) = [1-9][0-9]*;\r?$/m',
        $source,
        $startupPolicy,
    );
    check(
        $startupPolicyCount === 2,
        'The disposable database startup policy declarations are missing.',
    );
    $bootstrap = eval('namespace GalleryWorkflowCiPolicyFixture;'
        . ' use \GalleryWorkflowCiPolicyConnection as PDO; use \Throwable;'
        . ' use function \GalleryWorkflow\check; use function \GalleryWorkflow\databaseOptions;'
        . implode("\n", $startupPolicy[0])
        . ' return static function (): void {'
        . $body
        . '};');
    check(
        $bootstrap instanceof Closure,
        'Actual CI bootstrap did not compile with fixture adapters.',
    );

    $environment = [
        'GITHUB_ACTIONS' => 'true',
        'GALLERY_WORKFLOW_ENABLE' => 'disposable-only',
        'GALLERY_WORKFLOW_DB_HOST' => '127.0.0.1',
        'GALLERY_WORKFLOW_DB_PORT' => '13316',
        'GALLERY_WORKFLOW_DB_USER' => 'gallery_workflow_runner',
        'GALLERY_WORKFLOW_CI_ROOT_PASSWORD' => 'fixture-root-only',
        'PHP_GALLERY_BROWSER' => 'disabled',
        'GALLERY_WORKFLOW_BROWSER' => 'disabled',
    ];
    $cases = [
        'restricted-account' => ['pass' => true],
        'wrong-service' => ['hostname' => 'not-the-ci-service'],
        'outside-ci' => [
            'environment' => ['GITHUB_ACTIONS' => 'false'],
            'connections' => 0,
            'queries' => 0,
        ],
        'no-opt-in' => [
            'environment' => ['GALLERY_WORKFLOW_ENABLE' => ''],
            'connections' => 0,
            'queries' => 0,
        ],
        'host-alias' => [
            'environment' => ['GALLERY_WORKFLOW_DB_HOST' => 'localhost'],
            'connections' => 0,
            'queries' => 0,
        ],
        'default-port' => [
            'environment' => ['GALLERY_WORKFLOW_DB_PORT' => '3306'],
            'connections' => 0,
            'queries' => 0,
        ],
        'root-as-runner' => [
            'environment' => ['GALLERY_WORKFLOW_DB_USER' => 'root'],
            'connections' => 0,
            'queries' => 0,
        ],
        'custom-dsn' => [
            'environment' => ['GALLERY_WORKFLOW_DSN' => 'fixture-forbidden'],
            'connections' => 0,
            'queries' => 0,
        ],
        'missing-bootstrap-credential' => [
            'environment' => ['GALLERY_WORKFLOW_CI_ROOT_PASSWORD' => ''],
            'connections' => 0,
            'queries' => 0,
        ],
    ];
    foreach ($cases as $label => $case) {
        $GLOBALS['gallery_workflow_ci_policy_state'] = array_replace(
            [
                'hostname' => 'gallery-workflow-ci',
            ],
            $case,
            [
                'environment' => array_replace(
                    $environment,
                    $case['environment'] ?? [],
                ),
                'connections' => 0,
                'queries' => [],
                'account_writes' => 0,
            ],
        );
        $passed = false;
        try {
            $bootstrap();
            $passed = true;
        } catch (Throwable) {
            // The real entry point emits one fixed BLOCKED message. Fixture
            // errors and generated credentials are never written to test output.
        }
        $state = $GLOBALS['gallery_workflow_ci_policy_state'];
        check(
            $passed === ($case['pass'] ?? false),
            'CI policy outcome mismatch: ' . $label,
        );
        check(
            $state['connections'] === ($case['connections'] ?? 1),
            'CI connection guard failed: ' . $label,
        );
        check(
            count($state['queries']) === ($case['queries'] ?? 1),
            'CI identity query order changed: ' . $label,
        );
        check(
            $state['account_writes'] === ($passed ? 2 : 0),
            'Account changed before disposable-service ownership proof: '
                . $label,
        );
        if ($passed) {
            check(
                !isset(
                    $state['environment']['GALLERY_WORKFLOW_CI_ROOT_PASSWORD'],
                )
                    && $state['environment']['GALLERY_WORKFLOW_REQUIRED']
                        === '1'
                    && $state['environment']['PHP_GALLERY_BROWSER']
                        === 'disabled'
                    && $state['environment']['GALLERY_WORKFLOW_BROWSER']
                        === 'disabled',
                'CI child retained root authority, lost explicit browser disablement or optionalized database/HTTP coverage.',
            );
        }
    }
    $workflow = str_replace(
        "\r\n",
        "\n",
        (string) file_get_contents(
            dirname(__DIR__) . '/.github/workflows/gallery-workflows.yml',
        ),
    );
    $workflowDirectory = dirname(__DIR__) . '/.github/workflows';
    foreach (array_merge(
        glob($workflowDirectory . '/*.yml') ?: [],
        glob($workflowDirectory . '/*.yaml') ?: [],
    ) as $workflowPath) {
        $configuredWorkflow = (string) file_get_contents($workflowPath);
        preg_match_all(
            '/^\s+(?:php-version|php):\s*[\'"]?(8[.][0-9]+)[\'"]?\s*$/m',
            $configuredWorkflow,
            $configuredPhpVersions,
        );
        foreach ($configuredPhpVersions[1] as $configuredVersion) {
            check(
                in_array($configuredVersion, ['8.1', '8.5'], true),
                'CI may provision only the PHP compatibility floor and latest runtime: '
                    . basename($workflowPath)
                    . ' uses '
                    . $configuredVersion,
            );
        }
    }
    $workflowHeader = strstr($workflow, "\njobs:", true);
    check(
        is_string($workflowHeader)
            && !str_contains($workflowHeader, 'PHP_GALLERY_BROWSER: disabled')
            && !str_contains(
                $workflowHeader,
                'GALLERY_WORKFLOW_BROWSER: disabled',
            ),
        'Workflow-global browser disablement would invalidate required Chromium coverage.',
    );
    check(
        str_contains($workflowHeader, 'workflow_call:')
            && str_contains($workflowHeader, 'audit_profile:')
            && str_contains($workflowHeader, 'checkout_ref:')
            && str_contains($workflowHeader, 'source_base:')
            && str_contains($workflowHeader, 'default: full'),
        'The central CI workflow must remain reusable with full as its safe default profile and explicit release SHA/base inputs.',
    );
    $reusableInputs = strstr($workflowHeader, "\n  workflow_call:\n");
    check(
        is_string($reusableInputs)
            && !str_contains($reusableInputs, 'log_capacity:')
            && !str_contains($workflow, 'capacity_request')
            && str_contains($workflow, "github.event_name == 'workflow_dispatch' && github.workflow == 'Isolated gallery workflows' && inputs.log_capacity")
            && str_contains($workflow, '"${GITHUB_ACTOR}" != "${GITHUB_REPOSITORY_OWNER}"')
            && str_contains($workflow, '"${GITHUB_TRIGGERING_ACTOR}" != "${GITHUB_REPOSITORY_OWNER}"')
            && str_contains($workflow, "needs.capacity-input-check.result == 'success' && inputs.log_capacity && !inputs.advisory_macos\n"
                . '          && github.actor == github.repository_owner && github.triggering_actor == github.repository_owner'),
        'Only an explicit isolated workflow dispatch by the owner may admit log capacity.',
    );
    $manualCapacity = strstr($workflow, "\n  log-capacity:\n");
    $manualCapacity = is_string($manualCapacity)
        ? strstr($manualCapacity, "\n  real-database-browser:\n", true)
        : false;
    check(
        is_string($manualCapacity)
            && str_contains($manualCapacity, 'fail-fast: false')
            && str_contains($manualCapacity, 'image: mariadb:10.11')
            && str_contains($manualCapacity, 'image: mariadb:11.4')
            && str_contains($manualCapacity, 'image: mysql:8.4')
            && str_contains($manualCapacity, 'php scripts/gallery_workflow_ci.php "--log-capacity=${CAPACITY_OWNER}"')
            && str_contains($manualCapacity, "'workload': 200000")
            && str_contains($manualCapacity, "'schema_version': 2")
            && str_contains($manualCapacity, 'Show structured capacity failure details')
            && str_contains($manualCapacity, 'Upload PASS-only capacity report and attestation'),
        'The independent manual workflow must preserve the complete database matrix, workload, diagnostics and attestation.',
    );
    foreach (glob($workflowDirectory . '/release*.yml') ?: [] as $releaseWorkflow) {
        check(
            !preg_match('/log_capacity\s*:|capacity_evidence_run|capacity_request|log-capacity-plan|develop-log-capacity/',
                (string) file_get_contents($releaseWorkflow)),
            'Release preparation must leave manual capacity unselected.',
        );
    }
    $runner = (string) file_get_contents(
        dirname(__DIR__) . '/scripts/gallery_workflow_run.php',
    );
    $jobBlocks = [];
    preg_match_all(
        '/^  ([a-z][a-z0-9-]+):\s*\n(.*?)(?=^  [a-z][a-z0-9-]+:\s*\n|\z)/ms',
        $workflow,
        $jobMatches,
        PREG_SET_ORDER,
    );
    foreach ($jobMatches as $jobMatch) {
        $jobBlocks[$jobMatch[1]] = $jobMatch[2];
    }
    foreach ([
        'portable',
        'production-package',
        'real-database-browser',
        'runtime-compatibility',
        'browser-tests',
        'release-audit',
    ] as $admissionJob) {
        check(
            str_contains($jobBlocks[$admissionJob] ?? '', 'needs: preflight')
                && preg_match(
                    '/^ {4}if:.*\b(?:always|failure|cancelled)\s*\(/m',
                    $jobBlocks[$admissionJob] ?? '',
                ) !== 1,
            'Required job ' . $admissionJob . ' must be skipped when exact-candidate preflight blocks admission.',
        );
    }
    // The hosted DB manifest delegation relies on the required native same-SHA
    // preflight. A standalone environment flag is never sufficient qualification.
    $preflightOwner = $jobBlocks['preflight'] ?? '';
    $databaseOwner = $jobBlocks['real-database-browser'] ?? '';
    $sourceOwner = $jobBlocks['runtime-compatibility'] ?? '';
    $sourceContractsOwner = $jobBlocks['source-contracts'] ?? '';
    $portableOwner = $jobBlocks['portable'] ?? '';
    $nativeGate = $jobBlocks['ci-gate'] ?? '';
    $fullProof = (string) file_get_contents(
        dirname(__DIR__) . '/.github/scripts/full-ci-logical-proof.mjs',
    );
    check(
        str_contains($preflightOwner, 'Verify exact candidate checkout')
            && str_contains($preflightOwner, 'git rev-parse HEAD')
            && str_contains(
                $preflightOwner,
                'php scripts/audit.php --profile=candidate-preflight',
            )
            && str_contains($preflightOwner, 'checkout_ref || github.sha')
            && str_contains($preflightOwner, 'source-headers-changed.json')
            && str_contains($databaseOwner, 'needs: preflight')
            && str_contains($databaseOwner, 'checkout_ref || github.sha')
            && str_contains($sourceOwner, 'needs: preflight')
            && str_contains($sourceOwner, 'checkout_ref || github.sha')
            && !str_contains($sourceContractsOwner, 'needs:')
            && str_contains(
                $sourceContractsOwner,
                'name: Shared source contracts',
            )
            && str_contains(
                $sourceContractsOwner,
                'PHP_GALLERY_AUDIT_CANDIDATE: ${{ inputs.checkout_ref || github.sha }}',
            )
            && str_contains(
                $sourceContractsOwner,
                'PHP_GALLERY_SOURCE_OWNER: shared-source-contracts',
            )
            && str_contains(
                $sourceContractsOwner,
                'php scripts/audit.php --profile=source-contracts',
            )
            && str_contains($portableOwner, 'needs: preflight')
            && str_contains($portableOwner, 'name: Portable Node and WinApp')
            && str_contains(
                $portableOwner,
                'PHP_GALLERY_AUDIT_CANDIDATE: ${{ inputs.checkout_ref || github.sha }}',
            )
            && str_contains(
                $portableOwner,
                'PHP_GALLERY_PORTABLE_OWNER: portable-node-winapp',
            )
            && str_contains($portableOwner, "PHP_GALLERY_REQUIRE_PILLOW: '1'")
            && str_contains($portableOwner, 'uses: actions/setup-python@v6')
            && str_contains($portableOwner, 'python-version-file: .github/ci-python-version')
            && str_contains(
                $portableOwner,
                'Install declared WinApp core test dependencies',
            )
            && str_contains(
                $portableOwner,
                'python -m pip install --disable-pip-version-check -r winapp/requirements-core.txt',
            )
            && str_contains($portableOwner, 'python -m pip check')
            && !str_contains($portableOwner, 'winapp/requirements.txt')
            && !str_contains($portableOwner, 'winapp/requirements-qt.txt')
            && !str_contains($portableOwner, 'winapp/requirements-build.txt')
            && str_contains(
                $portableOwner,
                "- name: Central portable Node and WinApp coverage\n        env:\n          PHP_GALLERY_PYTHON: \${{ steps.python.outputs.python-path }}\n        run: php scripts/audit.php --profile=portable",
            )
            && str_contains(
                $portableOwner,
                'php scripts/audit.php --profile=portable',
            )
            && str_contains(
                $nativeGate,
                'needs: [preflight, source-contracts, portable, production-package, real-database-browser, runtime-compatibility, browser-tests, release-audit]',
            )
            && str_contains(
                $nativeGate,
                'node .github/scripts/full-ci-logical-proof.mjs database-owner-artifacts',
            ),
        'Manifest delegation requires same-candidate preflight, shared source and portable owners, and the native aggregate gate.',
    );
    $winappCore = (string) file_get_contents(dirname(__DIR__) . '/winapp/requirements-core.txt');
    $winappConstraints = (string) file_get_contents(dirname(__DIR__) . '/winapp/constraints.txt');
    check(
        preg_match('/^-c constraints\.txt\r?$/m', $winappCore) === 1
            && preg_match('/^[[:blank:]]*(?:-r|PySide6|shiboken6|PyInstaller)/im', $winappCore) === 0,
        'The portable manifest must inherit exact shared constraints without including Qt or the frozen builder.',
    );
    foreach (['Pillow', 'reportlab', 'pypdf', 'polib'] as $portableDependency) {
        $package = preg_quote($portableDependency, '/');
        check(
            preg_match('/^' . $package . '[<>=!~]/im', $winappCore) === 1
                && preg_match('/^' . $package . '==[0-9]+\.[0-9]+\.[0-9]+\r?$/im', $winappConstraints) === 1,
            "The portable manifest must select and constrain {$portableDependency} for its owned fixtures.",
        );
    }
    $packageOwner = $jobBlocks['production-package'] ?? '';
    check(
        str_contains($packageOwner, "os: ubuntu-24.04\n            php: '8.1'")
            && str_contains(
                $packageOwner,
                "os: windows-2025\n            php: '8.5'",
            )
            && !str_contains($packageOwner, 'macos-latest')
            && str_contains($packageOwner, 'php-version: ${{ matrix.php }}')
            && str_contains(
                $packageOwner,
                'php scripts/audit.php --suite=production-package',
            )
            && str_contains($packageOwner, 'checkout_ref || github.sha')
            && str_contains(
                $packageOwner,
                'production-package-${{ runner.os }}',
            )
            && str_contains($packageOwner, 'if-no-files-found: error')
            && !str_contains($packageOwner, 'continue-on-error:')
            && !str_contains($packageOwner, 'deploy.sh')
            && !str_contains($packageOwner, 'deploy.ps1'),
        'Linux and Windows must execute the central package owner with mandatory evidence.',
    );
    $macosOwner = $jobBlocks['macos-advisory'] ?? '';
    check(
        str_contains($macosOwner, "github.event_name == 'workflow_dispatch'")
            && str_contains($macosOwner, 'inputs.advisory_macos')
            && str_contains($macosOwner, 'runs-on: macos-latest')
            && str_contains($macosOwner, 'php scripts/audit.php --suite=production-package')
            && str_contains($macosOwner, 'production-package-macOS-advisory')
            && str_contains($macosOwner, 'EXPECTED_SHA: ${{ inputs.checkout_ref }}')
            && !str_contains($macosOwner, 'needs:')
            && !str_contains($nativeGate, 'macos-advisory')
            && str_contains($nativeGate, '!inputs.advisory_macos')
            && str_contains($nativeGate, 'Advisory macOS matrix gate (unused)'),
        'Advisory macOS must run independently on the exact candidate without a required aggregate dependency or duplicate required check name.',
    );
    foreach ([
        'real-database-browser',
        'runtime-compatibility',
        'release-audit',
    ] as $delegatingJob) {
        check(
            str_contains(
                $jobBlocks[$delegatingJob] ?? '',
                'PHP_GALLERY_PACKAGING_OWNER: production-package',
            )
                && str_contains(
                    $jobBlocks[$delegatingJob] ?? '',
                    'PHP_GALLERY_PACKAGING_CANDIDATE: ${{ inputs.checkout_ref || github.sha }}',
                ),
            'Packaging delegation must identify its native owner and exact candidate: '
                . $delegatingJob,
        );
    }
    check(
        str_contains($fullProof, "const requiredGroups=['preflight','source-contracts','portable','production-package'")
            && str_contains($fullProof, "requiredGroups.every(group=>results[group]?.result==='success')")
            && str_contains($nativeGate, 'WORKFLOW_SHA: ${{ github.workflow_sha }}')
            && str_contains($nativeGate, 'RUN_HEAD_SHA: ${{ github.sha }}'),
        'The gate must bind W to its workflow source and run head, and the proof helper must block missing or failed native owners.',
    );
    foreach (['real-database-browser', 'runtime-compatibility'] as $jobName) {
        $job = $jobBlocks[$jobName] ?? '';
        check(
            preg_match(
                '/^    env:\s*\n(?:(?:      #[^\n]*|      [^\n]+)\n)*?      PHP_GALLERY_BROWSER: disabled\s*\n      GALLERY_WORKFLOW_BROWSER: disabled/m',
                $job,
            ) === 1,
            'Database/runtime jobs must explicitly disable redundant Chromium: '
                . $jobName,
        );
        check(
            !str_contains($job, '--suite=browser-map'),
            'Browser fixtures must not repeat across a runtime matrix.',
        );
    }
    $realDatabaseJob = $jobBlocks['real-database-browser'] ?? '';
    check(
        substr_count($realDatabaseJob, 'real_browser: true') === 1
            && substr_count($realDatabaseJob, 'real_browser: false') === 2
            && str_contains(
                $realDatabaseJob,
                "database: ['mysql:8.4', 'mariadb:10.11', 'mariadb:11.4']",
            )
            && !str_contains($realDatabaseJob, 'shard: [1, 2, 3, 4]')
            && str_contains(
                $realDatabaseJob,
                "php: '8.5'\n            database: 'mysql:8.4'\n            real_browser: true",
            )
            && str_contains(
                $realDatabaseJob,
                "php: '8.5'\n            database: 'mariadb:10.11'\n            real_browser: false",
            )
            && str_contains(
                $realDatabaseJob,
                "php: '8.5'\n            database: 'mariadb:11.4'\n            real_browser: false",
            )
            && str_contains(
                $realDatabaseJob,
                'PHP_GALLERY_AUDIT_OWNER: hosted-full-db',
            )
            && str_contains(
                $realDatabaseJob,
                'PHP_GALLERY_AUDIT_CANDIDATE: ${{ inputs.checkout_ref || github.sha }}',
            )
            && str_contains(
                $realDatabaseJob,
                'GALLERY_WORKFLOW_CI_DATABASE: ${{ matrix.database }}',
            )
            && !str_contains($realDatabaseJob, 'PHP_GALLERY_AUDIT_SHARD_INDEX')
            && !str_contains($realDatabaseJob, 'PHP_GALLERY_AUDIT_SHARD_TOTAL')
            && str_contains(
                $realDatabaseJob,
                'PHP_GALLERY_SOURCE_OWNER: shared-source-contracts',
            )
            && str_contains(
                $realDatabaseJob,
                'PHP_GALLERY_PORTABLE_OWNER: portable-node-winapp',
            )
            && str_contains(
                $realDatabaseJob,
                'run: php scripts/gallery_workflow_ci.php --shared-full',
            )
            && str_contains(
                $realDatabaseJob,
                'name: PHP ${{ matrix.php }} workflows (${{ matrix.database }}, Unicode, shared fixture)',
            )
            && str_contains(
                $realDatabaseJob,
                'image: ${{ matrix.database }}',
            )
            && str_contains(
                $realDatabaseJob,
                'options: --hostname gallery-workflow-ci',
            ),
        'Each database engine must execute one complete exact-candidate fixture owner with engine-matched service and required browser scope.',
    );
    check(
        str_contains($realDatabaseJob, 'if: matrix.real_browser')
            && str_contains(
                $realDatabaseJob,
                'Discover Chromium for the real application workflow',
            )
            && str_contains($realDatabaseJob, 'browser_path=%s')
            && str_contains(
                $realDatabaseJob,
                'GALLERY_WORKFLOW_BROWSER: ${{ steps.workflow-browser.outputs.browser_path || \'disabled\' }}',
            )
            && str_contains(
                $realDatabaseJob,
                'GALLERY_WORKFLOW_BROWSER_REQUIRED: ${{ matrix.real_browser && \'1\' || \'0\' }}',
            ),
        'The single real-app journey must receive a verified Chromium path and the other matrix entries must remain explicitly disabled.',
    );
    $browserJob = $jobBlocks['browser-tests'] ?? '';
    check(
        str_contains($browserJob, "PHP_GALLERY_BROWSER_REQUIRED: '1'")
            && !str_contains($browserJob, 'PHP_GALLERY_BROWSER: disabled')
            && !str_contains($browserJob, 'matrix:')
            && str_contains($browserJob, "php-version: '8.5'")
            && str_contains($browserJob, "node-version: '22'"),
        'Exactly one stable browser job must require Chromium independently of the runtime matrix.',
    );
    check(
        str_contains($browserJob, 'python-version-file: .github/ci-python-version')
            && str_contains(
                $browserJob,
                'pip install --disable-pip-version-check -c winapp/constraints.txt Pillow',
            )
            && str_contains(
                $browserJob,
                'PHP_GALLERY_PYTHON: ${{ steps.python.outputs.python-path }}',
            ),
        'The WinApp browser fixture must receive its selected Python and pinned raster dependency.',
    );
    check(
        str_contains($browserJob, 'command -v "$candidate"')
            && str_contains($browserJob, '"$browser_path" --version')
            && str_contains($browserJob, 'PHP_GALLERY_BROWSER=%s')
            && str_contains($browserJob, 'exit 1')
            && !str_contains($browserJob, 'continue-on-error:')
            && !str_contains($browserJob, '--no-report')
            && substr_count(
                $workflow,
                'php scripts/audit.php --suite=browser-map',
            ) === 1,
        'Required Chromium discovery must fail on absence and execute the central browser registry once.',
    );
    check(
        str_contains($sourceOwner, "php: ['8.1', '8.5']")
            && str_contains($sourceOwner, 'shard: [1, 2, 3, 4]')
            && str_contains(
                $sourceOwner,
                'PHP_GALLERY_AUDIT_OWNER: hosted-full',
            )
            && str_contains(
                $sourceOwner,
                'PHP_GALLERY_AUDIT_CANDIDATE: ${{ inputs.checkout_ref || github.sha }}',
            )
            && str_contains(
                $sourceOwner,
                'PHP_GALLERY_AUDIT_SHARD_INDEX: ${{ matrix.shard }}',
            )
            && str_contains($sourceOwner, "PHP_GALLERY_AUDIT_SHARD_TOTAL: '4'")
            && str_contains(
                $sourceOwner,
                'PHP_GALLERY_SOURCE_OWNER: shared-source-contracts',
            )
            && str_contains(
                $sourceOwner,
                'PHP_GALLERY_PORTABLE_OWNER: portable-node-winapp',
            )
            && str_contains(
                $sourceOwner,
                'run: php scripts/audit.php --profile=hosted-full',
            )
            && str_contains(
                $sourceOwner,
                'name: PHP ${{ matrix.php }} source (${{ matrix.normalization }}, shard ${{ matrix.shard }}/4)',
            ),
        'Both PHP source environments must execute four strictly bound hosted-full shards.',
    );
    $boundedHistoryScope =
        "github.workflow == 'Integrate into develop' "
        . "&& github.event_name == 'workflow_dispatch' "
        . "&& inputs.audit_profile == 'full' "
        . "&& inputs.checkout_ref != '' "
        . "&& inputs.source_base != '' "
        . "&& !inputs.log_capacity "
        . '&& !inputs.advisory_macos';
    check(
        str_contains(
            $sourceOwner,
            'fetch-depth: ${{ ' . $boundedHistoryScope . " && '2' || '0' }}",
        )
            && str_contains($sourceOwner, 'fetch-tags: false')
            && str_contains(
                $sourceOwner,
                '- name: Verify selected integration source history',
            )
            && str_contains($sourceOwner, 'EXPECTED_SHA: ${{ inputs.checkout_ref }}')
            && str_contains($sourceOwner, 'EXPECTED_BASE: ${{ inputs.source_base }}')
            && str_contains($sourceOwner, 'git rev-parse --verify HEAD^{commit}')
            && str_contains($sourceOwner, 'git cat-file -e "${base}^{commit}"')
            && str_contains(
                $sourceOwner,
                'git merge-base --is-ancestor "${base}" HEAD',
            )
            && str_contains(
                $sourceOwner,
                'git rev-list --parents -n1 HEAD',
            )
            && str_contains(
                $sourceOwner,
                'git fetch --unshallow --no-tags origin "${candidate}"',
            )
            && str_contains(
                $sourceOwner,
                'if [[ "${shallow}" == true ]]; then',
            )
            && str_contains($sourceOwner, '"${#ancestry[@]}" -ne 2')
            && str_contains($sourceOwner, '"${ancestry[1]}" != "${base}"'),
        'Bounded source history must be limited to explicit ordinary integration and prove exact one-parent A/P before audit, with a shallow-only full-history fallback.',
    );
    foreach ([
        'preflight',
        'source-contracts',
        'portable',
        'real-database-browser',
        'browser-tests',
        'release-audit',
        'ci-gate',
    ] as $otherOwner) {
        check(
            !str_contains(
                $jobBlocks[$otherOwner] ?? '',
                "&& '2' || '0'",
            ),
            'Source-specific bounded checkout must remain separate from ' . $otherOwner . '.',
        );
    }
    check(
        substr_count(
            $workflow,
            'php scripts/audit.php --profile=source-contracts',
        ) === 1
            && substr_count(
                $workflow,
                'php scripts/audit.php --profile=portable',
            ) === 1
            && substr_count(
                $workflow,
                'php scripts/audit.php --profile=hosted-full',
            ) === 1
            && str_contains(
                $workflow,
                'needs: [preflight, source-contracts, portable, production-package, real-database-browser, runtime-compatibility, browser-tests, release-audit]',
            ),
        'The central workflow must retain distinct new owners and require all four sharded matrix families.',
    );
    check(
        str_contains($workflow, 'php scripts/gallery_workflow_ci.php')
            && str_contains(
                $workflow,
                'php scripts/audit.php --profile=hosted-full',
            )
            && str_contains($runner, "'hosted-full' => 'hosted-full'")
            && str_contains($runner, "'hosted-full-db' => 'hosted-full-db'")
            && !str_contains($browserJob, '--no-sandbox')
            && !str_contains($browserJob, 'npm install'),
        'Browser CI must preserve full database/source coverage, sandboxing and the existing dependency-free fixtures.',
    );

    $releaseAuditJob = $jobBlocks['release-audit'] ?? '';
    check(
        str_contains($releaseAuditJob, "inputs.audit_profile == 'release'")
            && str_contains(
                $releaseAuditJob,
                'php scripts/audit.php --profile=release',
            )
            && str_contains($releaseAuditJob, 'PHP_GALLERY_BROWSER: disabled')
            && str_contains(
                $releaseAuditJob,
                'GALLERY_WORKFLOW_BROWSER: disabled',
            )
            && str_contains($releaseAuditJob, 'authoritative-release-audit')
            && str_contains($releaseAuditJob, 'retention-days: 30'),
        'Reusable release qualification must own exactly one explicit release-profile audit and retain its evidence.',
    );

    $releaseWorkflow = str_replace(
        "\r\n",
        "\n",
        (string) file_get_contents(
            dirname(__DIR__) . '/.github/workflows/release-qualification.yml',
        ),
    );
    // The selector reads immutable main identity; release execution still owns no main mutation.
    $releaseExecutionWorkflow = strstr($releaseWorkflow, "\n  prepare:") ?: '';
    check(
        str_contains($releaseWorkflow, "      - 'release/v_*'")
            && str_contains($releaseWorkflow, 'workflow_dispatch:')
            && str_contains($releaseWorkflow, 'external_notes:')
            && str_contains($releaseWorkflow, 'notes_mode:')
            && str_contains(
                $releaseWorkflow,
                'Initialize or reuse immutable origin after release push',
            )
            && str_contains($releaseWorkflow, 'name: Prepare release candidate')
            && str_contains($releaseWorkflow, 'contents: write')
            && str_contains($releaseWorkflow, 'prepare_release_candidate.php')
            && str_contains($releaseWorkflow, 'patch_notes_ai.php prompt')
            && str_contains($releaseWorkflow, 'patch_notes_ai.php apply')
            && str_contains($releaseWorkflow, 'COPILOT_GITHUB_TOKEN')
            && str_contains($releaseWorkflow, 'gpt-6-luna')
            && str_contains(
                $releaseWorkflow,
                'GITHUB_COPILOT_PROMPT_MODE_EXTENSIONS',
            )
            && str_contains($releaseWorkflow, '--no-ask-user')
            && str_contains($releaseWorkflow, 'actions/cache/restore@v6.1.0')
            && str_contains($releaseWorkflow, 'actions/cache/save@v6.1.0')
            && str_contains($releaseWorkflow, '.github/texlive-lock.json')
            && str_contains($releaseWorkflow, '.github/texlive-packages.txt')
            && str_contains($releaseWorkflow, 'provision_tinytex.sh install')
            && str_contains($releaseWorkflow, 'timeout --kill-after=15s 300')
            && !str_contains($releaseWorkflow, 'sudo apt-get install')
            && !str_contains($releaseWorkflow, 'texlive-latex-base')
            && !str_contains($releaseWorkflow, '--allow-all')
            && !str_contains($releaseWorkflow, '--allow-tool')
            && str_contains(
                $releaseWorkflow,
                'Release branch changed during preparation; refusing stale write-back.',
            )
            && !str_contains(
                $releaseWorkflow,
                'uses: ./.github/workflows/release-bootstrap.yml',
            )
            && !str_contains(
                $releaseWorkflow,
                'name: Basic release delta checks',
            )
            && !str_contains($releaseWorkflow, 'php scripts/audit.php')
            && str_contains($releaseWorkflow, 'loadDevelopSource')
            && str_contains(
                $releaseWorkflow,
                'RELEASE_TRUST_MODEL: protected-develop',
            )
            && !str_contains($releaseWorkflow, 'audit_profile: release')
            && str_contains(
                $releaseWorkflow,
                'name: Release qualification gate',
            )
            && $releaseExecutionWorkflow !== ''
            && !str_contains($releaseExecutionWorkflow, 'refs/heads/main')
            && !str_contains($releaseWorkflow, 'gh release create')
            && !str_contains($releaseWorkflow, 'git tag '),
        'Release must assemble already qualified develop, retaining editorial/manual preparation and protected completion without repeating source audits.',
    );

    $integrationPosition = strpos(
        $releaseWorkflow,
        'name: Capture the qualified protected develop source',
    );
    $preparationPosition = strpos(
        $releaseWorkflow,
        'name: Apply deterministic release preparation',
    );
    $buildPosition = strpos(
        $releaseWorkflow,
        'name: Build all maintained manuals',
    );
    $savePosition = strpos($releaseWorkflow, 'name: Save TinyTeX cache');
    check(
        $integrationPosition !== false
            && $preparationPosition !== false
            && $integrationPosition < $preparationPosition
            && str_contains(
                $releaseWorkflow,
                'SELECTED_DEVELOP_SHA: ${{ steps.origin.outputs.selected_develop_sha }}',
            )
            && str_contains(
                $releaseWorkflow,
                'name: Verify immutable release develop origin and prior main tag',
            )
            && !str_contains($releaseWorkflow, 'git describe --tags'),
        'Release freezes its protected develop source before generation and retains actual Git origin checks.',
    );
    $bootstrapWorkflow = str_replace(
        "\r\n",
        "\n",
        (string) file_get_contents(
            dirname(__DIR__) . '/.github/workflows/release-bootstrap.yml',
        ),
    );
    $releaseHeader = strstr($releaseWorkflow, "\njobs:", true) ?: '';
    check(
        preg_match('/^[ \t]*concurrency:/m', $bootstrapWorkflow) === 0
            && str_contains(
                $releaseHeader,
                'group: release-qualification-${{ github.ref }}',
            )
            && str_contains($releaseHeader, 'cancel-in-progress: true'),
        'The calling release workflow must retain branch serialization; the reusable bootstrap must not reacquire a concurrency group and cancel or block its caller.',
    );
    check(
        str_contains($bootstrapWorkflow, 'workflow_call:')
            && !str_contains(
                strstr($bootstrapWorkflow, "\njobs:", true) ?: '',
                'push:',
            )
            && str_contains(
                $bootstrapWorkflow,
                'php scripts/audit.php --profile=release-preflight',
            )
            && str_contains(
                $bootstrapWorkflow,
                'uses: ./.github/workflows/gallery-workflows.yml',
            )
            && str_contains($bootstrapWorkflow, 'audit_profile: release')
            && !str_contains(
                $releaseWorkflow,
                "needs.coverage-owner.outputs.bootstrap == 'true'",
            )
            && str_contains(
                $releaseWorkflow,
                "needs.coverage-owner.outputs.bootstrap == 'false'",
            ),
        'Historical bootstrap remains readable but the current release cannot rerun or bootstrap functional qualification.',
    );
    check(
        $buildPosition !== false
            && $savePosition !== false
            && $buildPosition < $savePosition
            && str_contains(
                $releaseWorkflow,
                "steps.manuals.outcome == 'success'",
            )
            && str_contains(
                $releaseWorkflow,
                "steps.tinytex-cache.outputs.cache-hit != 'true'",
            )
            && str_contains(
                $releaseWorkflow,
                'steps.tinytex-cache.outputs.cache-primary-key',
            )
            && str_contains(
                $releaseWorkflow,
                "hashFiles('.github/texlive-lock.json', '.github/texlive-packages.txt', '.github/scripts/provision_tinytex.sh')",
            )
            && !str_contains($releaseWorkflow, 'restore-keys:')
            && str_contains($releaseWorkflow, 'SOURCE_DATE_EPOCH')
            && str_contains($releaseWorkflow, 'FORCE_SOURCE_DATE=1')
            && str_contains(
                $releaseWorkflow,
                'echo "SOURCE_DATE_EPOCH=${SOURCE_DATE_EPOCH}" >> "${GITHUB_ENV}"',
            )
            && substr_count(
                $releaseWorkflow,
                'if ! php scripts/generate_manifest.php --check; then',
            ) === 2
            && str_contains(
                $releaseWorkflow,
                'PHP_Gallery_Manual PHP_Gallery_Manual_CZ PHP_Gallery_Manual_DE PHP_Gallery_Manual_SV',
            ),
        'TinyTeX must use an exact input-bound cache, save only after all manuals succeed and retain reproducible PDF builds.',
    );
    $warmWorkflow = (string) file_get_contents(
        dirname(__DIR__) . '/.github/workflows/manual-toolchain-cache.yml',
    );
    preg_match(
        '/key: (tinytex-v2[^\r\n]+)/',
        $releaseWorkflow,
        $releaseCacheKey,
    );
    preg_match('/key: (tinytex-v2[^\r\n]+)/', $warmWorkflow, $warmCacheKey);
    check(
        ($releaseCacheKey[1] ?? '') !== ''
            && ($releaseCacheKey[1] ?? '') === ($warmCacheKey[1] ?? null)
            && str_contains($warmWorkflow, "github.ref == 'refs/heads/main'")
            && str_contains(
                $warmWorkflow,
                "github.repository == 'klusik/PHP_gallery'",
            )
            && str_contains($warmWorkflow, 'branches: [main]')
            && str_contains($warmWorkflow, 'contents: read')
            && !str_contains($warmWorkflow, 'contents: write')
            && !str_contains($warmWorkflow, 'restore-keys:')
            && str_contains($warmWorkflow, 'provision_tinytex.sh install')
            && str_contains($warmWorkflow, 'provision_tinytex.sh provision')
            && str_contains($warmWorkflow, 'provision_tinytex.sh verify')
            && str_contains(
                $warmWorkflow,
                "success() && steps.tinytex-cache.outputs.cache-hit != 'true'",
            )
            && !str_contains($warmWorkflow, 'prepare_release_candidate.php')
            && !str_contains($warmWorkflow, 'pdflatex ')
            && !str_contains($warmWorkflow, 'gh release'),
        'Default-branch toolchain warming must populate the identical locked key only from main-owned inputs without release generation or publication.',
    );
    check(
        str_contains($releaseWorkflow, "git rev-parse 'HEAD^{tree}'")
            && str_contains(
                $releaseWorkflow,
                'Prepared tree already exists at current release head',
            )
            && str_contains(
                $releaseWorkflow,
                'Release branch changed after preparation; this qualification is stale.',
            ),
        'Reruns may reuse only identical prepared trees and the final gate must refuse a changed branch head.',
    );

    $texLock = json_decode(
        (string) file_get_contents(
            dirname(__DIR__) . '/.github/texlive-lock.json',
        ),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $texHelper = (string) file_get_contents(
        dirname(__DIR__) . '/.github/scripts/provision_tinytex.sh',
    );
    check(
        ($texLock['schema_version'] ?? null) === 1
            && ($texLock['texlive_year'] ?? null) === 2025
            && ($texLock['infra_revision'] ?? null) === 76780
            && ($texLock['bundle_version'] ?? null) === '2026.02'
            && str_ends_with(
                (string) ($texLock['repository'] ?? ''),
                '/2025/tlnet-final',
            )
            && preg_match(
                '/^[a-f0-9]{64}$/D',
                (string) ($texLock['bundle_sha256'] ?? ''),
            ) === 1
            && preg_match(
                '/^[a-f0-9]{64}$/D',
                (string) ($texLock['repository_metadata_sha256'] ?? ''),
            ) === 1,
        'Manual toolchain lock must identify compatible bundle/infra and immutable final repository checksums.',
    );
    check(
        str_contains($texHelper, 'sha256sum --check --strict')
            && str_contains($texHelper, '--connect-timeout 20 --max-time 180')
            && str_contains($texHelper, '--retry-max-time 240')
            && str_contains(
                $texHelper,
                '--repository "${repository}" update --all',
            )
            && str_contains($texHelper, '--repository "${repository}" install')
            && str_contains($texHelper, '.php-gallery-provenance')
            && str_contains($texHelper, 'Locked tlmgr revision mismatch.')
            && !str_contains($texHelper, 'update --self')
            && !str_contains($texHelper, 'tlnet.yihui.org')
            && !str_contains($texHelper, 'install-bin-unix.sh'),
        'TinyTeX must verify locked downloads, bound network work and refuse live/self-update fallbacks.',
    );
    $texPackages = str_replace(
        "\r\n",
        "\n",
        (string) file_get_contents(
            dirname(__DIR__) . '/.github/texlive-packages.txt',
        ),
    );
    foreach (['english', 'czech', 'german', 'swedish'] as $language) {
        check(
            str_contains($texPackages, 'babel-' . $language . "\n")
                && str_contains($texPackages, 'hyphen-' . $language . "\n"),
            'Every manual language must explicitly own its Babel and hyphenation packages.',
        );
    }
    check(
        str_contains(
            $texHelper,
            'english.ldf czech.ldf ngerman.ldf swedish.ldf',
        ),
        'Cache activation must verify resources for all four manual languages.',
    );
    $verifyStart = strpos($texHelper, '    verify)');
    $verifyEnd = strpos(
        $texHelper,
        '    *)',
        $verifyStart === false ? 0 : $verifyStart,
    );
    check(
        $verifyStart !== false
            && $verifyEnd !== false
            && !str_contains(
                substr($texHelper, $verifyStart, $verifyEnd - $verifyStart),
                'curl ',
            )
            && !str_contains(
                substr($texHelper, $verifyStart, $verifyEnd - $verifyStart),
                'tlmgr" install',
            ),
        'A TinyTeX cache hit must verify local provenance and resources without provisioning.',
    );

    $patchNotesAi = (string) file_get_contents(
        dirname(__DIR__) . '/.github/scripts/patch_notes_ai.php',
    );
    check(
        str_contains(
            $releaseWorkflow,
            'name: Upload rejected AI release-note response',
        )
            && str_contains(
                $releaseWorkflow,
                "steps.validate-copilot.outcome == 'failure'",
            )
            && str_contains(
                $releaseWorkflow,
                'name: release-notes-rejected-response',
            )
            && str_contains(
                $releaseWorkflow,
                'path: ${{ runner.temp }}/release-notes-response.md',
            ),
        'Rejected AI prose must remain available after an optional provider failure without uploading authentication diagnostics.',
    );
    check(
        str_contains($releaseWorkflow, 'name: release-notes-handoff')
            && str_contains(
                $releaseWorkflow,
                'path: ${{ runner.temp }}/release-notes-handoff/',
            )
            && str_contains(
                $releaseWorkflow,
                "steps.notes.outputs.pending == 'true'",
            )
            && str_contains(
                $releaseWorkflow,
                "needs.prepare.result == 'success' && needs.prepare.outputs.notes_pending == 'true'",
            )
            && strpos($releaseWorkflow, 'id: notes-route') < strpos(
                $releaseWorkflow,
                'id: copilot-install',
            )
            && str_contains(
                $releaseWorkflow,
                'EXTERNAL_NOTES: ${{ inputs.external_notes }}',
            ),
        'External handoff must precede provider work, pass pasted data only through environment and skip release qualification while pending.',
    );
    preg_match(
        '/      - id: apply-copilot\n(.*?)(?=      - name: Upload)/s',
        $releaseWorkflow,
        $applyCopilotStep,
    );
    check(
        ($applyCopilotStep[1] ?? '') !== ''
            && !str_contains($applyCopilotStep[1], 'continue-on-error:')
            && str_contains(
                $applyCopilotStep[1],
                "steps.validate-copilot.outcome == 'success'",
            ),
        'Validated note application remains mandatory: filesystem failures cannot become optional provider failures.',
    );
    check(
        preg_match(
            '/name: Build complete release-note evidence prompt\n(?:(?!      - name:).)*timeout-minutes: 2/s',
            $releaseWorkflow,
        ) === 1,
        'Local release evidence collection must have its own two-minute workflow deadline.',
    );
    check(
        str_contains($patchNotesAi, 'EVIDENCE - TEXT DIFF:')
            && str_contains($patchNotesAi, 'untrusted quoted repository data')
            && str_contains($patchNotesAi, "':(exclude)docs/*.pdf'")
            && str_contains($patchNotesAi, "':(exclude)winapp/dist/**'")
            && str_contains(
                $patchNotesAi,
                'Generated release notes contain more than one version section.',
            )
            && str_contains(
                $patchNotesAi,
                'Completed release notes already exist; preserving maintainer-authored content.',
            )
            && !str_contains($patchNotesAi, 'COPILOT_GITHUB_TOKEN'),
        'AI patch-note boundary must provide bounded evidence, reject unsafe output and remain independent of authentication secrets.',
    );

    $workflowBrowserTest = (string) file_get_contents(
        dirname(__DIR__) . '/tests/gallery_workflow_browser_test.php',
    );
    $widgetBrowserTest = (string) file_get_contents(
        dirname(__DIR__) . '/tests/public_widget_persistence_browser_test.php',
    );
    check(
        php_source_contains($runner, 'GALLERY_WORKFLOW_BROWSER_REQUIRED')
            && php_source_contains(
                $runner,
                'required real-app Chromium workflow has no verified browser executable',
            )
            && php_source_contains(
                $workflowBrowserTest,
                "getenv('GALLERY_WORKFLOW_BROWSER_REQUIRED') !== '1'",
            )
            && php_source_contains(
                $widgetBrowserTest,
                "getenv('GALLERY_WORKFLOW_BROWSER_REQUIRED') === '1'",
            ),
        'A required real-app browser journey must fail closed when its verified executable or fixture is missing.',
    );
    foreach ([
        'gallery_workflow_run.php',
        'gallery_workflow_mysql.php',
    ] as $launcherName) {
        $launcher = (string) file_get_contents(
            dirname(__DIR__) . '/scripts/' . $launcherName,
        );
        $quickBranch = strpos(
            $launcher,
            "if ((\$argv[1] ?? '') === '--quick')",
        );
        $supportLoad = strpos(
            $launcher,
            "require_once __DIR__ . '/../tests/support/gallery_workflow_fixture.php'",
        );
        check(
            $quickBranch !== false
                && $supportLoad !== false
                && $quickBranch < $supportLoad
                && str_contains(
                    substr(
                        $launcher,
                        $quickBranch,
                        $supportLoad - $quickBranch,
                    ),
                    "'--profile=quick'",
                )
                && str_contains(
                    substr(
                        $launcher,
                        $quickBranch,
                        $supportLoad - $quickBranch,
                    ),
                    "require __DIR__ . '/audit.php'",
                ),
            'Quick workflow convenience must delegate before disposable provisioning.',
        );
    }
    $selectionStart = strpos($runner, '$requiredTests =');
    $selectionEnd = strpos(
        $runner,
        '$missingRequired = missing_required_php_test_passes(',
        $selectionStart,
    );
    check(
        $selectionStart !== false && $selectionEnd !== false,
        'Mandatory central workflow evidence selector missing.',
    );
    $selectionBody = substr(
        $runner,
        $selectionStart,
        $selectionEnd - $selectionStart,
    );
    check(
        php_source_contains(
            $runner,
            'missing_required_php_test_passes($regression, $requiredTests)',
        )
            && php_source_contains($runner, 'check($missingRequired === []')
            && !php_source_contains($runner, "preg_match('/^\\[PASS\\] "),
        'Disposable runner must enforce structured per-test PASS results rather than trusting text logs.',
    );
    $selection =
        eval('namespace GalleryWorkflowCiPolicyFixture; return static function (string $profile): array {'
            . $selectionBody
            . 'return $requiredTests;};');
    check(
        $selection instanceof Closure,
        'Actual central evidence selector did not compile.',
    );
    $GLOBALS['gallery_workflow_ci_policy_state']['environment']['GALLERY_WORKFLOW_BROWSER'] = 'disabled';
    $requiredDatabaseTests = [
        'gallery_attachment_storage_database_test.php',
        'telemetry_storage_compaction_database_test.php',
        'installer_first_install_test.php',
        'gallery_workflow_integration_test.php',
        'configuration_audit_database_test.php',
        'public_visual_preview_workflow_test.php',
        'theme_visual_background_workflow_test.php',
        'gallery_image_move_crash_test.php',
        'viewer_phase07_mysql_concurrency_test.php',
        'gallery_edit_concurrency_mysql_test.php',
        'admin_operation_keys_http_test.php',
        'public_content_widget_db_workflow_test.php',
        'public_content_widget_admin_http_workflow_test.php',
        'breadcrumb_workflow_integration_test.php',
        'content_language_workflow_integration_test.php',
        'session_route_contention_test.php',
    ];
    check(
        $selection('full') === [
            'database_engine_contract_test.php',
            ...$requiredDatabaseTests,
        ],
        'Explicit browser disablement changed database/HTTP or race PASS requirements.',
    );
    check(
        $selection('quick') === ['database_engine_contract_test.php'],
        'Quick workflow qualification must retain its database-engine contract without requiring full-only races.',
    );
    $GLOBALS['gallery_workflow_ci_policy_state']['environment']['GALLERY_WORKFLOW_BROWSER'] = '';
    check(
        $selection('full') === [
            'database_engine_contract_test.php',
            ...$requiredDatabaseTests,
            'gallery_workflow_browser_test.php',
            'public_widget_persistence_browser_test.php',
        ],
        'Local defaults no longer require browser PASS in the workflow runner.',
    );
    echo
        'PASS CI schema-local migration account and browser-only opt-out: '
            . count($cases)
            . " inert ownership and authority cases; no database or CI execution\n";
}
