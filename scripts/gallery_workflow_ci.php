<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/gallery_workflow_ci.php
 * Module Type: CLI Tool
 * Purpose: Prepare the explicitly named disposable CI workflow database.
 * Responsibilities:
 *   - Apply isolation guards before invoking the central audit workflow.
 *   - Keep the separate PHP-only diagnostic owner browser-free.
 *   - Offer the production shared-fixture database owner through one central profile.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once __DIR__ . '/cli_guard.php';
gallery_require_cli_sapi();
if (!is_file(__DIR__ . '/../tests/support/gallery_workflow_safety.php')) {
    fwrite(
        STDERR,
        "BLOCKED gallery workflow source checkout with test support required\n",
    );
    exit(1);
}
require_once __DIR__ . '/../tests/support/gallery_workflow_safety.php';
use function GalleryWorkflow\check;
use function GalleryWorkflow\databaseOptions;

/**
 * Limit connection attempts while the disposable MariaDB service starts.
 * @var int
 * Units: attempts. Scope: one hosted database provisioning run.
 * Consumers: the PDO startup retry loop below.
 * Rationale: give the service time to initialize and bound failed retries
 * before reporting an unavailable service.
 */
const GALLERY_WORKFLOW_CI_DATABASE_STARTUP_ATTEMPTS = 60;

/**
 * Pause after a failed attempt to connect to the disposable service.
 * @var int
 * Units: microseconds. Scope: one failed startup connection attempt.
 * Consumers: usleep() in the PDO startup retry loop.
 * Rationale: avoid repeated immediate connection attempts during startup.
 */
const GALLERY_WORKFLOW_CI_DATABASE_RETRY_DELAY_MICROSECONDS = 500000;

try {
    $arguments = array_slice($argv, 1);
    $logCapacity = in_array($arguments, [['--log-capacity=archive'], ['--log-capacity=export']], true);
    check($arguments === [] || $arguments === ['--php-regression']
        || $arguments === ['--gallery-request']
        || $arguments === ['--shared-full'] || $logCapacity,
        'Select full, shared full, isolated PHP regression, gallery request coverage, or explicit log capacity.');
    $galleryRequest = $arguments === ['--gallery-request'];
    $sharedFull = $arguments === ['--shared-full'];
    $phpOnly = $arguments === ['--php-regression'] || $galleryRequest;
    check(!$sharedFull || getenv('GALLERY_WORKFLOW_CI_CAPACITY_POLICY') === 'log-capacity-v1',
        'Shared FULL requires a workflow revision with the registered database regression profiles.');
    if ($sharedFull || $logCapacity) {
        $database = getenv('GALLERY_WORKFLOW_CI_DATABASE');
        $browserRequired = getenv('GALLERY_WORKFLOW_BROWSER_REQUIRED');
        $browser = getenv('GALLERY_WORKFLOW_BROWSER');
        check(in_array($database, ['mysql:8.4', 'mariadb:10.11', 'mariadb:11.4'], true)
            && (!$sharedFull || getenv('PHP_GALLERY_AUDIT_OWNER') === 'hosted-full-db'),
            'Database coverage requires one registered database owner identity.');
        check($sharedFull && $database === 'mysql:8.4'
                ? $browserRequired === '1' && is_string($browser)
                    && $browser !== 'disabled' && is_executable($browser)
                : $browserRequired === '0' && $browser === 'disabled',
            'Real-app browser capability does not match the database owner.');
    } else {
        check(getenv('PHP_GALLERY_AUDIT_OWNER') !== 'hosted-full-db'
            && getenv('GALLERY_WORKFLOW_CI_DATABASE') === false,
            'Shared full database owner must use its dedicated invocation.');
    }
    if ($phpOnly || $logCapacity) {
        check(getenv('PHP_GALLERY_BROWSER') === 'disabled'
            && getenv('GALLERY_WORKFLOW_BROWSER') === 'disabled'
            && getenv('GALLERY_WORKFLOW_BROWSER_REQUIRED') !== '1',
            'The PHP diagnostic owner requires browser fixtures to be disabled.');
    }
    check(
        getenv('GITHUB_ACTIONS') === 'true'
            && getenv('GALLERY_WORKFLOW_ENABLE') === 'disposable-only',
        'This provisioner requires the disposable GitHub Actions service.',
    );
    $password = bin2hex(random_bytes(24));
    putenv('GALLERY_WORKFLOW_DB_PASSWORD=' . $password);
    $options = databaseOptions(getenv());
    check(
        (string) getenv('GALLERY_WORKFLOW_CI_ROOT_PASSWORD') !== '',
        'CI service bootstrap credential missing.',
    );
    $pdo = null;
    for ($attempt = 0; $attempt < GALLERY_WORKFLOW_CI_DATABASE_STARTUP_ATTEMPTS; $attempt++) {
        try {
            $pdo = new PDO(
                'mysql:host=127.0.0.1;port=' . $options['port'],
                'root',
                (string) getenv('GALLERY_WORKFLOW_CI_ROOT_PASSWORD'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            break;
        } catch (Throwable) {
            usleep(GALLERY_WORKFLOW_CI_DATABASE_RETRY_DELAY_MICROSECONDS);
        }
    }
    check(
        $pdo instanceof PDO
            && $pdo->query('SELECT @@hostname')->fetchColumn()
                === 'gallery-workflow-ci',
        'Disposable CI database identity mismatch.',
    );
    $pdo->exec(
        "CREATE USER 'gallery_workflow_runner'@'%' IDENTIFIED BY "
            . $pdo->quote($password),
    );
    $quotedSchemaPattern = chr(96) . 'gallery\\_workflow\\_%' . chr(96);
    // Match ordinary application ownership: schema-local data and portable DDL
    // only. The engine qualification fixture also owns connection-local temporary
    // tables; this test privilege is not a production installation requirement.
    // Migrations must not depend on TRIGGER, SUPER or server-global state.
    $pdo->exec(
        'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, CREATE TEMPORARY TABLES, ALTER, DROP, INDEX, REFERENCES ON '
            . $quotedSchemaPattern
            . ".* TO 'gallery_workflow_runner'@'%'",
    );
    $pdo = null;
    putenv('GALLERY_WORKFLOW_REQUIRED=1');
    // Keep the service root credential out of application/audit child environments.
    putenv('GALLERY_WORKFLOW_CI_ROOT_PASSWORD');
    $argv = [__FILE__, '--audit'];
    if ($phpOnly) {
        $argv[1] = $galleryRequest ? '--audit-gallery-request' : '--audit-php-regression';
    } elseif ($logCapacity) {
        $argv[1] = $arguments[0];
    }
    require __DIR__ . '/gallery_workflow_run.php';
} catch (Throwable) {
    fwrite(STDERR, "BLOCKED gallery workflow disposable CI provisioning\n");
    exit(1);
}
