<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/cli_http_apache_fixture.php
 * Module Type: Test fixture configuration
 * Purpose: Share the Apache configuration used for CLI/HTTP qualification.
 * Responsibilities: Resolve fixture modules and construct the private loopback server configuration.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace PhpGallery\TestSupport;

use RuntimeException;

/**
 * Build the exact Apache fixture configuration and private MIME map used by the boundary regression.
 * @param string $apacheRoot Apache runtime root directory.
 * @param string $modules Directory containing the Apache support modules.
 * @param string $phpModule Optional PHP Apache module file.
 * @param string $fixture Owned disposable document root and diagnostic directory.
 * @param int $port Reserved loopback port of the fixture.
 * @param string|null $diagnostics Optional owned directory for process diagnostics.
 * @return list<string> Apache configuration lines for the private fixture.
 * @throws RuntimeException When a required support module or the fixture MIME map is unavailable.
 */
function apache_fixture_configuration(
    string $apacheRoot,
    string $modules,
    string $phpModule,
    string $fixture,
    int $port,
    ?string $diagnostics = null,
): array {
    $hasPhp = $phpModule !== '' && is_file($phpModule);
    $loadModules = [
        'authz_core_module' => 'mod_authz_core.so',
        'authz_host_module' => 'mod_authz_host.so',
        'access_compat_module' => 'mod_access_compat.so',
        'alias_module' => 'mod_alias.so',
        'dir_module' => 'mod_dir.so',
        'mime_module' => 'mod_mime.so',
    ];
    $mpmModules = [
        'mpm_event_module' => 'mod_mpm_event.so',
        'mpm_prefork_module' => 'mod_mpm_prefork.so',
    ];
    if (PHP_OS_FAMILY === 'Windows') {
        $mpmModules = ['mpm_winnt_module' => 'mod_mpm_winnt.so'];
    } elseif ($hasPhp) {
        // The standard Linux PHP Apache module is non-thread-safe.
        $mpmModules = array_reverse($mpmModules, true);
    }
    foreach ($mpmModules as $module => $file) {
        if (is_file($modules . '/' . $file)) {
            $loadModules = [$module => $file] + $loadModules;
            break;
        }
    }
    $config = [
        'ServerRoot "' . str_replace('\\', '/', $apacheRoot) . '"',
        'Listen 127.0.0.1:' . $port,
        'ServerName 127.0.0.1',
        'PidFile "' . str_replace('\\', '/', $fixture . '/httpd.pid') . '"',
        'ErrorLog "' . str_replace('\\', '/', ($diagnostics ?? $fixture) . '/httpd-error.log') . '"',
        'LogLevel warn',
    ];
    foreach ($loadModules as $module => $file) {
        $path = $modules . '/' . $file;
        if (!is_file($path)) {
            throw new RuntimeException('Required Apache module is missing: ' . $file);
        }
        $config[] = 'LoadModule ' . $module . ' "' . str_replace('\\', '/', $path) . '"';
    }
    if ($hasPhp) {
        $config[] = 'LoadModule php_module "' . str_replace('\\', '/', $phpModule) . '"';
        $config[] = 'AddHandler application/x-httpd-php .php';
        $config[] = 'PHPIniDir "' . str_replace('\\', '/', dirname($phpModule)) . '"';
    }
    // Load the owned map instead of the distribution's ServerRoot-relative default.
    $mime = "text/html html\ntext/css css\napplication/javascript js\n";
    if (file_put_contents($fixture . '/fixture-mime.types', $mime) !== strlen($mime)) {
        throw new RuntimeException('Cannot write the isolated Apache MIME map.');
    }
    $fixture = str_replace('\\', '/', $fixture);
    return [
        ...$config,
        'TypesConfig "' . $fixture . '/fixture-mime.types"',
        'DocumentRoot "' . $fixture . '"',
        '<Directory "' . $fixture . '">',
        '    Options FollowSymLinks',
        '    AllowOverride All',
        '    Require all granted',
        '</Directory>',
    ];
}

/**
 * Pace polling for the isolated HTTP server during startup.
 * Type: int.
 * Units: microseconds.
 * Scope: CLI HTTP boundary fixture server-readiness loop.
 * Consumers: cli_http_wait_ready() socket readiness check.
 * Rationale: give the server 50 ms between loopback connection attempts.
 */
const CLI_HTTP_SERVER_READY_POLL_MICROSECONDS = 50000;

/** Start a child process and return its owned process resource and stdin pipe.
 * @param array<int,string> $command Process command and arguments.
 * @param string $workingDirectory Child working directory.
 * @param array<string,string> $environment Child environment values.
 * @param string $logPath Combined stdout and stderr destination.
 * @return array{0:resource,1:array<int,resource>} Process and its remaining pipes.
 */
function cli_http_start_process(
    array $command,
    string $workingDirectory,
    array $environment,
    string $logPath,
): array {
    $process = proc_open(
        $command,
        [
            0 => ['pipe', 'r'],
            1 => ['file', $logPath, 'ab'],
            2 => ['file', $logPath, 'ab'],
        ],
        $pipes,
        $workingDirectory,
        $environment,
        ['bypass_shell' => true],
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start an isolated HTTP server.');
    }
    fclose($pipes[0]);
    return [$process, $pipes];
}

/** Wait until the isolated server accepts loopback connections.
 * @param int $port Listening port.
 * @param resource $process Owned process resource.
 * @param int $attempts Maximum readiness checks.
 * @return void Returns after the first successful loopback connection.
 * @throws RuntimeException When the server exits or the readiness attempts run out.
 */
function cli_http_wait_ready(
    int $port,
    mixed $process,
    int $attempts = 80,
): void {
    for ($attempt = 0; $attempt < $attempts; $attempt++) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            throw new RuntimeException('The isolated HTTP server exited before becoming ready.');
        }
        $socket = @fsockopen(
            '127.0.0.1',
            $port,
            $errorCode,
            $errorMessage,
            0.1,
        );
        if (is_resource($socket)) {
            fclose($socket);
            return;
        }
        usleep(CLI_HTTP_SERVER_READY_POLL_MICROSECONDS);
    }
    throw new RuntimeException(
        'The isolated HTTP server did not become ready.',
    );
}

/** Return the HTTP status and body from a bounded loopback request.
 * @param string $url Loopback URL.
 * @param string $method HTTP method.
 * @return array{status:int,body:string,headers:array<int,string>} Response evidence.
 */
function cli_http_request(string $url, string $method = 'GET'): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'timeout' => 8,
        'ignore_errors' => true,
        'follow_location' => 0,
    ]]);
    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $status = 0;
    foreach ($headers as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $header, $matches) === 1) {
            $status = (int) $matches[1];
        }
    }
    return [
        'status' => $status,
        'body' => is_string($body) ? $body : '',
        'headers' => $headers,
    ];
}
