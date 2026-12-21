<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_local_integration.php
 * Module Type: Audit prerequisites
 * Purpose: Verify the capabilities used by the local integration owners.
 * Responsibilities: Probe the owned database, temporary storage, Apache and Chromium before regressions.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace PhpGallery\Audit;

use PDO;
use PDOException;
use RuntimeException;
use function GalleryWorkflow\databaseOptions;
use function GalleryWorkflow\freePort;
use function GalleryWorkflow\validateFixture;
use function PhpGallery\TestSupport\apache_fixture_configuration;
use function PhpGallery\TestSupport\cli_http_request;
use function PhpGallery\TestSupport\cli_http_start_process;
use function PhpGallery\TestSupport\cli_http_wait_ready;

require_once __DIR__ . '/../tests/support/gallery_workflow_fixture.php';
require_once __DIR__ . '/../tests/support/cli_http_apache_fixture.php';

/**
 * Leave memory for full-tree tokenization and runtime contract evaluation.
 * Type: int. Units: bytes. Scope: local Linux PHP CLI.
 * Consumers: local integration preflight and its documented runtime setup.
 * Rationale: the qualified local environment allows at least 512 MiB for the audit.
 */
const LOCAL_PHP_MEMORY_BYTES = 512 * 1024 * 1024;

/**
 * Bound a cold pip install of the pinned Qt wheels and their dependencies.
 * Type: int. Units: seconds. Scope: one local dependency setup.
 * Consumers: audit_prepare_local_python().
 * Rationale: five minutes cover the observed 38-second cold install and a slower registry connection.
 */
const LOCAL_PYTHON_SETUP_SECONDS = 300;

/**
 * Install the existing WinApp requirements into the checkout's ignored Linux audit environment.
 * @param string $root Checkout owning the canonical version file and WinApp requirements.
 * @param list<string>|null $python Resolved CPython command used to create the environment.
 * @return string Absolute interpreter path for PHP_GALLERY_PYTHON.
 * @throws RuntimeException When the selected interpreter, venv or installation is unusable.
 */
function audit_prepare_local_python(string $root, ?array $python): string
{
    $expected = audit_ci_python_version($root);
    if (PHP_OS_FAMILY !== 'Linux' || $python === null) {
        throw new RuntimeException('Select CPython ' . $expected . ' on Linux with PHP_GALLERY_PYTHON.');
    }
    $identity = 'import platform, sys; print(platform.python_implementation(), platform.python_version()); print(sys.base_prefix)';
    $version = run_process([...$python, '-c', $identity], $root);
    if ($version['exit_code'] !== 0 || !str_starts_with($version['stdout'], 'CPython ' . $expected . "\n")) {
        throw new RuntimeException('Set PHP_GALLERY_PYTHON to CPython ' . $expected . '.');
    }
    $fingerprint = hash_init('sha256');
    hash_update($fingerprint, trim($version['stdout']) . "\n" . php_uname('m'));
    foreach ([
        'winapp/requirements.txt', 'winapp/requirements-core.txt', 'winapp/requirements-qt.txt',
        'winapp/constraints.txt', '.github/ci-linux-python-constraints.txt',
    ] as $name) {
        if (!hash_update_file($fingerprint, $root . '/' . $name)) {
            throw new RuntimeException('Cannot read the qualification input ' . $name . '.');
        }
    }
    $state = $root . '/.agent-local';
    $venv = $state . '/qualification-python-' . $expected . '-' . hash_final($fingerprint);
    if (is_link($state) || is_link($venv)) {
        throw new RuntimeException('The local qualification virtual environment must be inside this checkout.');
    }
    if (!is_dir($state) && !@mkdir($state, 0700) && !is_dir($state)) {
        throw new RuntimeException('Cannot create the ignored local qualification directory.');
    }
    $leasePath = $venv . '.lock';
    $lease = is_link($leasePath) ? false : @fopen($leasePath, 'cbe');
    if ($lease === false || !flock($lease, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('The local qualification environment is unavailable or another setup owns it.');
    }
    try {
        $interpreter = $venv . '/bin/python';
        // venv refreshes an environment at the same path without erasing any caller-owned environment.
        $create = run_process([...$python, '-m', 'venv', $venv], $root);
        if ($create['exit_code'] !== 0) {
            throw new RuntimeException('Cannot initialize the dedicated virtual environment. ' . trim(audit_process_output($create)));
        }
        $install = run_process([
            $interpreter, '-m', 'pip', '--disable-pip-version-check',
            '--cache-dir', $state . '/qualification-pip-cache',
            'install', '-r', 'winapp/requirements.txt', '-c', '.github/ci-linux-python-constraints.txt',
        ], $root, LOCAL_PYTHON_SETUP_SECONDS);
        $check = $install['exit_code'] === 0
            ? run_process([$interpreter, '-m', 'pip', 'check'], $root)
            : $install;
        if ($check['exit_code'] !== 0) {
            throw new RuntimeException('Cannot install or verify the pinned WinApp environment. ' . trim(audit_process_output($check)));
        }
        return $interpreter;
    } finally {
        fclose($lease);
    }
}

/**
 * Check the selected PHP, Node, temporary storage and worker policy.
 * @param string $root Repository root owning the audit and browser harness.
 * @param string|null $node Resolved Node executable.
 * @return list<string> Safe runtime and capacity observations.
 * @throws RuntimeException When a required capability is unavailable.
 */
function audit_local_runtime(string $root, ?string $node): array
{
    // The local Linux database and Chromium owners use the hosted PHP 8.5 and Node 22 lanes.
    if (PHP_OS_FAMILY === 'Linux' && !str_starts_with(PHP_VERSION, '8.5.')) {
        throw new RuntimeException('Use PHP CLI 8.5 for Linux local integration. Found ' . PHP_VERSION . '.');
    }
    foreach (['ctype', 'curl', 'dom', 'gd', 'intl', 'mbstring', 'pdo_mysql', 'pdo_sqlite', 'tokenizer', 'zip'] as $name) {
        if (!extension_loaded($name)) {
            throw new RuntimeException('Required PHP extension is unavailable: ' . $name . '.');
        }
    }
    audit_local_media();
    if (PHP_OS_FAMILY === 'Linux') {
        $configuredMemory = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($configuredMemory !== -1 && $configuredMemory < LOCAL_PHP_MEMORY_BYTES) {
            throw new RuntimeException('Set the PHP CLI memory_limit to at least 512M.');
        }
    }
    if ($node === null) {
        throw new RuntimeException('Select the Node 22 executable with PHP_GALLERY_NODE.');
    }
    $probe = run_process([$node, '-p', 'typeof WebSocket === "function" ? process.version : ""'], $root);
    $nodeVersion = trim($probe['stdout']);
    if ($probe['exit_code'] !== 0 || !str_starts_with($nodeVersion, 'v22.')) {
        throw new RuntimeException('Use Node 22 with native WebSocket support for the Chromium fixtures.');
    }

    $temporary = sys_get_temp_dir();
    $tempBytes = disk_free_space($temporary);
    $checkoutBytes = disk_free_space($root);
    $path = tempnam($temporary, 'gallery-preflight-');
    if ($tempBytes === false || $checkoutBytes === false || $tempBytes <= 0 || $checkoutBytes <= 0 || $path === false) {
        throw new RuntimeException('Provide writable temporary and repository filesystems with free space.');
    }
    try {
        $file = fopen($path, 'r+b');
        if ($file === false) {
            throw new RuntimeException('Cannot open a private file under TMPDIR.');
        }
        try {
            $stat = fstat($file);
            if ($stat === false || (PHP_OS_FAMILY === 'Linux' && $stat['ino'] <= 0)
                || !flock($file, LOCK_EX | LOCK_NB) || fwrite($file, 'ok') !== strlen('ok')) {
                throw new RuntimeException('TMPDIR must support file creation, positive Linux inodes, and file locks.');
            }
        } finally {
            fclose($file);
        }
        if (!rename($path, $path . '.ready')) {
            throw new RuntimeException('TMPDIR must support renaming owned files.');
        }
    } finally {
        @unlink($path);
        @unlink($path . '.ready');
    }
    return [
        'PHP ' . PHP_VERSION . ', Node ' . $nodeVersion,
        'Available bytes: temporary ' . $tempBytes . ', checkout ' . $checkoutBytes,
        'Central PHP/Node worker limit: ' . worker_count(),
    ];
}

/**
 * Verify the media operations used by the local web fixtures.
 * @return void Verifies GD WebP round-trip and parses a known JPEG EXIF orientation.
 * @throws RuntimeException When media support is incomplete.
 */
function audit_local_media(): void
{
    if (!function_exists('imagewebp') || !function_exists('imagecreatefromstring')) {
        throw new RuntimeException('Enable GD with JPEG and WebP support for local qualification.');
    }
    if (!function_exists('exif_read_data') || !function_exists('imagejpeg')) {
        throw new RuntimeException('Enable PHP EXIF and GD JPEG support for local qualification.');
    }
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    $encoded = imagewebp($image);
    $webp = (string) ob_get_clean();
    $decoded = $encoded && $webp !== '' ? @imagecreatefromstring($webp) : false;
    if ($decoded === false || imagesx($decoded) !== 2 || imagesy($decoded) !== 2) {
        throw new RuntimeException('GD could not encode and decode a WebP image.');
    }

    ob_start();
    $encoded = imagejpeg($image);
    $jpeg = (string) ob_get_clean();
    if (!$encoded || !str_starts_with($jpeg, "\xff\xd8")) {
        throw new RuntimeException('GD could not encode the JPEG used for the EXIF probe.');
    }
    // JPEG APP1 with a little-endian TIFF IFD carrying Orientation = 6.
    $payload = "Exif\0\0" . hex2bin('49492a0008000000010012010300010000000600000000000000');
    $fixture = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($payload) + 2)
        . $payload . substr($jpeg, 2);
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Could not allocate the EXIF capability fixture.');
    }
    try {
        fwrite($stream, $fixture);
        rewind($stream);
        $metadata = @exif_read_data($stream);
        if (($metadata['Orientation'] ?? null) !== 6) {
            throw new RuntimeException('PHP EXIF could not read the known JPEG orientation.');
        }
    } finally {
        fclose($stream);
    }
}

/**
 * Prove connection, schema scope, JSON operations and temporary-table privileges.
 * @return string The owned fixture database server version.
 * @throws RuntimeException When the disposable connection or capability is unavailable.
 */
function audit_local_database(): string
{
    $environment = getenv();
    $options = databaseOptions($environment);
    $token = (string) ($environment['GALLERY_WORKFLOW_TOKEN'] ?? '');
    validateFixture((string) ($environment['GALLERY_WORKFLOW_FIXTURE'] ?? ''), $token);
    $dsn = 'mysql:host=127.0.0.1;port=' . $options['port']
        . ';dbname=gallery_workflow_' . $token . ';charset=utf8mb4';
    try {
        $connection = new PDO($dsn, $options['user'], $options['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $connection->exec('CREATE TEMPORARY TABLE local_audit_probe (sample JSON NOT NULL)');
        $connection->exec("INSERT INTO local_audit_probe VALUES ('{\"ready\":true}')");
        if ($connection->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(sample, '$.ready')) FROM local_audit_probe")->fetchColumn() !== 'true') {
            throw new RuntimeException('Expected JSON support on the disposable database server.');
        }
        return (string) $connection->getAttribute(PDO::ATTR_SERVER_VERSION);
    } catch (PDOException $error) {
        // Use the driver's SQLSTATE only. Connection errors can mention credentials or account identities.
        throw new RuntimeException('The owned disposable database could not run the temporary-table and JSON probe (SQLSTATE '
            . $error->getCode() . ').');
    }
}

/**
 * Execute a PHP marker through the same Apache configuration as the HTTP boundary fixture.
 * @param string $directory Private audit directory for the temporary Apache configuration.
 * @return void
 * @throws RuntimeException When Apache cannot parse and load the complete fixture.
 */
function audit_local_apache(string $directory): void
{
    $apache = trim((string) getenv('PHP_GALLERY_APACHE'));
    $phpModule = trim((string) getenv('PHP_GALLERY_APACHE_PHP_MODULE'));
    if (!is_file($apache) || !is_file($phpModule)) {
        throw new RuntimeException('Set PHP_GALLERY_APACHE and PHP_GALLERY_APACHE_PHP_MODULE to the fixture binaries.');
    }
    $apacheRoot = dirname($apache, 2);
    $modules = trim((string) getenv('PHP_GALLERY_APACHE_MODULE_DIR')) ?: $apacheRoot . '/modules';
    $port = freePort();
    // Keep Apache's document root outside any checkout ancestor .htaccess policy.
    $fixture = tempnam(sys_get_temp_dir(), 'gallery-apache-preflight-');
    if ($fixture === false || !unlink($fixture) || !mkdir($fixture, 0700)) {
        throw new RuntimeException('Cannot create the temporary Apache prerequisite fixture.');
    }
    $config = $fixture . '/httpd.conf';
    $probe = $fixture . '/local-preflight.php';
    $log = $directory . '/local-preflight-apache.log';
    $marker = 'PHP Gallery local preflight';
    $environment = getenv();
    $environment['PATH'] = dirname($phpModule) . PATH_SEPARATOR . ($environment['PATH'] ?? '');
    $process = null;
    try {
        $lines = apache_fixture_configuration($apacheRoot, $modules, $phpModule, $fixture, $port, $directory);
        write_text_file($config, implode("\n", $lines) . "\n");
        write_text_file($probe, '<?php echo ' . var_export($marker, true) . ';');
        [$process] = cli_http_start_process(
            [$apache, '-d', $apacheRoot, '-f', $config, '-X'], $fixture, $environment, $log,
        );
        cli_http_wait_ready($port, $process);
        $reply = cli_http_request('http://127.0.0.1:' . $port . '/local-preflight.php');
        if ($reply['status'] !== 200 || $reply['body'] !== $marker) {
            throw new RuntimeException('Apache did not execute the PHP fixture marker (HTTP ' . $reply['status'] . ').');
        }
    } catch (RuntimeException $error) {
        throw new RuntimeException($error->getMessage() . ' See local-preflight-apache.log and httpd-error.log in the audit directory.');
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        @unlink($probe);
        @unlink($config);
        @unlink($fixture . '/fixture-mime.types');
        @unlink($fixture . '/httpd.pid');
        @rmdir($fixture);
    }
}

/**
 * Start the existing sandboxed browser harness and read a real loopback marker.
 * @param string $root Repository root owning the browser harness.
 * @param string $node Verified Node 22 path.
 * @param string|null $browser Chromium executable resolved by the central audit.
 * @param bool $requireWorkflowBrowser Whether to enforce disposable workflow browser identity.
 * @return void
 * @throws RuntimeException When the Chromium engine cannot load the owned test page.
 */
function audit_local_browser(string $root, string $node, ?string $browser, bool $requireWorkflowBrowser = true): void
{
    $workflowBrowser = trim((string) getenv('GALLERY_WORKFLOW_BROWSER'));
    if ($node === '' || $browser === null || ($requireWorkflowBrowser && realpath($browser) !== realpath($workflowBrowser))) {
        throw new RuntimeException('Select the same installed Chromium with PHP_GALLERY_BROWSER and GALLERY_WORKFLOW_BROWSER.');
    }
    if (PHP_OS_FAMILY === 'Linux') {
        foreach (['Liberation Sans', 'DejaVu Sans'] as $family) {
            $font = run_process(['fc-match', '--format=%{family}', $family], $root);
            if ($font['exit_code'] !== 0 || !in_array($family, explode(',', trim($font['stdout'])), true)) {
                throw new RuntimeException('Install fontconfig and the system font ' . $family
                    . '; fc-match must resolve the requested family.');
            }
        }
    }
    $program = <<<'JS'
import { once } from 'node:events';
import { createServer } from 'node:http';
import { runHeadlessBrowserFixture } from './tests/support/headless_browser_fixture.mjs';
const marker = 'BROWSER PASS local qualification preflight';
const server = createServer((_request, response) => {
    response.setHeader('content-type', 'text/html');
    response.end('<pre id="results">' + marker + '</pre>');
});
server.listen(0, '127.0.0.1');
try {
    await once(server, 'listening');
    const url = 'http://127.0.0.1:' + server.address().port;
    const viewport = {width: 1280, height: 900};
    const {result} = await runHeadlessBrowserFixture(process.argv[1], url, 'qual-preflight-', {
        viewport,
        async interact({evaluate}) {
            const size = await evaluate('[innerWidth, innerHeight]');
            if (size[0] !== viewport.width || size[1] !== viewport.height) {
                throw new Error('Chromium did not apply the fixture viewport');
            }
            if (process.argv[2] === 'linux') {
                const fonts = await evaluate(`Promise.all(['Liberation Sans', 'DejaVu Sans'].map(async name => {
                    const family = name.replaceAll(' ', '') + 'Qualification';
                    const font = await new FontFace(family, 'local("' + name + '")').load();
                    document.fonts.add(font);
                    const canvas = document.createElement('canvas').getContext('2d');
                    canvas.font = '32px ' + family;
                    return canvas.measureText('Gallery 0123456789').width;
                }))`);
                if (!fonts.every(width => width > 0) || fonts[0] === fonts[1]) {
                    throw new Error('Chromium did not render the requested local font families');
                }
            }
        },
    });
    if (result !== marker) throw new Error('Chromium did not return the loopback marker');
} finally {
    server.close();
}
JS;
    $probe = run_process([$node, '--input-type=module', '-e', $program, $browser, strtolower(PHP_OS_FAMILY)], $root);
    if ($probe['exit_code'] !== 0 || $probe['timed_out']) {
        throw new RuntimeException('Chromium could not run the sandboxed loopback fixture. ' . trim(audit_process_output($probe)));
    }
}
