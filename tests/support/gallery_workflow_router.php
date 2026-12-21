<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/gallery_workflow_router.php
 * Module Type: Test Fixture
 * Purpose: Route requests inside the disposable application copy.
 * Responsibilities:
 *   - Keep fixture serving separate from the active installation.
 *   - Expose a bounded digest of disposable public-widget rows for browser read-only checks.
 * Author: Rudolf Klusal
 * Router copied into the disposable application; never served by the active installation.
 */
declare(strict_types=1);

$token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
if (
    PHP_SAPI !== 'cli-server'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || !preg_match('/^[a-f0-9]{24}$/D', $token)
    || !hash_equals(
        $token,
        (string) @file_get_contents(__DIR__ . '/.workflow-owner'),
    )
) {
    http_response_code(403);
    exit();
}
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/__workflow_' . $token . '/health') {
    header('Content-Type: text/plain');
    echo $token;
    return;
}
if (getenv('PHP_GALLERY_LOADER_TRACE') === '1') {
    if ($path === '/__workflow_' . $token . '/loader-reset') {
        header('Content-Type: application/json');
        echo json_encode([
            'reset' => function_exists('opcache_reset') && opcache_reset(),
        ], JSON_THROW_ON_ERROR);
        return;
    }
    require_once __DIR__ . '/app/diagnostics/admin_test_run_early.php';
    $GLOBALS['gallery_admin_test_run_early'] = [
        'enabled' => true,
        'adopted' => false,
        'request_time_unix' => microtime(true),
        'marks' => [],
        'phases' => [],
        'open_phases' => [],
    ];
    $loaderStarted = hrtime(true);
    $loaderOpcacheBefore = function_exists('opcache_get_status')
        ? opcache_get_status(false) : false;
    register_shutdown_function(static function () use (
        $loaderStarted, $loaderOpcacheBefore,
    ): void {
        // Run after the application's shutdown work; never alter its response.
        register_shutdown_function(static function () use (
            $loaderStarted, $loaderOpcacheBefore,
        ): void {
            $phases = [];
            foreach ($GLOBALS['gallery_admin_test_run_early']['phases'] ?? [] as $phase) {
                if (!str_starts_with($phase['name'], 'runtime_loader.')) {
                    continue;
                }
                $entry = $phases[$phase['name']] ?? ['ms' => 0.0, 'calls' => 0];
                $entry['ms'] += $phase['duration_ms'];
                $entry['calls']++;
                $phases[$phase['name']] = $entry;
            }
            $files = array_values(array_filter(
                get_included_files(),
                static fn(string $file): bool => str_starts_with(
                    str_replace('\\', '/', $file),
                    str_replace('\\', '/', __DIR__) . '/app/',
                ) || $file === __DIR__ . '/public/index.php',
            ));
            $opcache = function_exists('opcache_get_status')
                ? opcache_get_status(false) : false;
            $metric = [
                'uri' => $_SERVER['REQUEST_URI'],
                'wall_ms' => (hrtime(true) - $loaderStarted) / 1e6,
                'included_php_files' => count($files),
                'peak_memory_bytes' => memory_get_peak_usage(true),
                'phases' => $phases,
                'php' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'opcache_enabled' => $opcache !== false,
                'opcache_before' => $loaderOpcacheBefore['opcache_statistics'] ?? null,
                'opcache_after' => $opcache['opcache_statistics'] ?? null,
                'opcache_validate_timestamps' => ini_get('opcache.validate_timestamps'),
                'opcache_revalidate_freq' => ini_get('opcache.revalidate_freq'),
            ];
            file_put_contents(
                __DIR__ . '/loader-metrics.jsonl',
                json_encode($metric, JSON_THROW_ON_ERROR) . "\n",
                FILE_APPEND | LOCK_EX,
            );
        });
    });
}
$routeProbeToken = (string) ($_SERVER['HTTP_X_PHP_GALLERY_ROUTE_PROBE'] ?? '');
$routeProbeNonce = (string) ($_SERVER['HTTP_X_PHP_GALLERY_ROUTE_PROBE_NONCE'] ?? '');
if (
    $routeProbeToken !== ''
    && hash_equals($token, $routeProbeToken)
    && preg_match('/^[a-f0-9]{32}$/D', $routeProbeNonce) === 1
) {
    $memoryResetAvailable = function_exists('memory_reset_peak_usage');
    if ($memoryResetAvailable) {
        memory_reset_peak_usage();
    }
    $routeProbeStarted = hrtime(true);
    $routeProbeUsageBefore = function_exists('getrusage') ? getrusage() : false;
    require_once __DIR__ . '/app/diagnostics/admin_test_run_early.php';
    $GLOBALS['gallery_admin_test_run_early'] = [
        'enabled' => true,
        'adopted' => false,
        'request_time_unix' => microtime(true),
        'marks' => [],
        'phases' => [],
        'open_phases' => [],
    ];
    $GLOBALS['gallery_route_probe_query_count'] = 0;
    $GLOBALS['gallery_route_probe_failed_query_count'] = 0;
    $GLOBALS['app_linking_passive_sql_observer'] = static function (
        float $elapsedMs,
        bool $ok,
    ): void {
        $GLOBALS['gallery_route_probe_query_count']++;
        if (!$ok) {
            $GLOBALS['gallery_route_probe_failed_query_count']++;
        }
    };
    register_shutdown_function(static function () use (
        $routeProbeStarted,
        $memoryResetAvailable,
        $routeProbeNonce,
        $routeProbeUsageBefore,
    ): void {
        $root = str_replace('\\', '/', __DIR__);
        $paths = [];
        foreach (get_included_files() as $included) {
            $resolved = realpath($included);
            if (!is_string($resolved)) {
                continue;
            }
            $resolved = str_replace('\\', '/', $resolved);
            if (!str_starts_with($resolved, $root . '/app/')) {
                continue;
            }
            $relative = substr($resolved, strlen($root) + 1);
            if (str_ends_with(strtolower($relative), '.php')) {
                $paths[] = $relative;
            }
        }
        if (in_array($root . '/public/index.php', get_included_files(), true)) {
            $paths[] = 'public/index.php';
        }
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);
        $phases = [];
        $bootstrapMs = null;
        foreach ($GLOBALS['gallery_admin_test_run_early']['phases'] ?? [] as $phase) {
            if ($phase['name'] === 'app_bootstrap_include') {
                $bootstrapMs = (float) $phase['duration_ms'];
            }
            if (!str_starts_with($phase['name'], 'runtime_loader.')) {
                continue;
            }
            $entry = $phases[$phase['name']] ?? ['ms' => 0.0, 'calls' => 0];
            $entry['ms'] += $phase['duration_ms'];
            $entry['calls']++;
            $phases[$phase['name']] = $entry;
        }
        $status = http_response_code();
        $routeProbeUsageAfter = function_exists('getrusage') ? getrusage() : false;
        $blockIo = is_array($routeProbeUsageBefore)
            && is_array($routeProbeUsageAfter)
            && is_int($routeProbeUsageBefore['ru_inblock'] ?? null)
            && is_int($routeProbeUsageBefore['ru_oublock'] ?? null)
            && is_int($routeProbeUsageAfter['ru_inblock'] ?? null)
            && is_int($routeProbeUsageAfter['ru_oublock'] ?? null)
            ? [
                'observable' => true,
                'read_block_operations' => max(
                    0,
                    $routeProbeUsageAfter['ru_inblock']
                        - $routeProbeUsageBefore['ru_inblock'],
                ),
                'write_block_operations' => max(
                    0,
                    $routeProbeUsageAfter['ru_oublock']
                        - $routeProbeUsageBefore['ru_oublock'],
                ),
            ]
            : ['observable' => false];
        $metric = [
            'nonce' => $routeProbeNonce,
            'uri' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'http_status' => is_int($status) && $status >= 100 ? $status : 200,
            'wall_ms' => (hrtime(true) - $routeProbeStarted) / 1e6,
            'bootstrap_ms' => $bootstrapMs,
            'peak_memory_bytes' => memory_get_peak_usage(true),
            'peak_memory_scope' => $memoryResetAvailable
                ? 'request'
                : 'server-worker-high-watermark',
            'included_paths' => $paths,
            'query_count' => (int) $GLOBALS['gallery_route_probe_query_count'],
            'failed_query_count' => (int) $GLOBALS['gallery_route_probe_failed_query_count'],
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'loader_phases' => $phases,
            'opcache' => [
                'extension_loaded' => extension_loaded('Zend OPcache'),
                'enabled' => function_exists('opcache_get_status')
                    && opcache_get_status(false) !== false,
                'enable_cli' => ini_get('opcache.enable_cli'),
                'validate_timestamps' => ini_get('opcache.validate_timestamps'),
            ],
            'filesystem_activity' => $blockIo,
        ];
        file_put_contents(
            __DIR__ . '/route-probe-metrics.jsonl',
            json_encode($metric, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n",
            FILE_APPEND | LOCK_EX,
        );
    });
}
if ($path === '/__workflow_' . $token . '/preview-error') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        return;
    }
    $reference = (string) ($_GET['reference'] ?? '');
    $summary = ['available' => false];
    if (preg_match('/^[A-F0-9]{16}$/D', $reference) === 1) {
        $log = @fopen(__DIR__ . '/http.log', 'rb');
        if (is_resource($log)) {
            // Read at most 1024 bounded chunks from this fixture-owned server log.
            for (
                $lineIndex = 0;
                $lineIndex < 1024 && ($line = fgets($log, 8192)) !== false;
                $lineIndex++
            ) {
                // Emergency logging replaces namespace separators with dots; fatal categories use the fixed php-error-N form.
                if (
                    preg_match(
                        '/\[PHP Gallery\] (?:uncaught|fatal) reference='
                            . preg_quote($reference, '/')
                            . ' type=((?:php-error-[0-9]+)|(?:[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)) location=(.+?):([1-9][0-9]*) message=/',
                        trim($line),
                        $match,
                    ) !== 1
                ) {
                    continue;
                }
                $source = basename(str_replace('\\', '/', $match[2]));
                if (preg_match('/^[A-Za-z0-9_.-]{1,100}$/D', $source) !== 1) {
                    break;
                }
                $summary = [
                    'available' => true,
                    'type' => $match[1],
                    'source' => $source,
                    'line' => (int) $match[3],
                ];
                break;
            }
            fclose($log);
        }
    }
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($summary, JSON_THROW_ON_ERROR);
    return;
}
if ($path === '/__workflow_' . $token . '/preview-state') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        header('Cache-Control: no-store');
        return;
    }
    $snapshotStage = 'bootstrap';
    try {
        require_once __DIR__ . '/app/bootstrap_full.php';
        $pdo = \Gallery\Core\db();
        $snapshotStage = 'public_content_widgets';
        // Bound the row count, per-widget Markdown and total digest size for one disposable persistence snapshot.
        // Type: array{row_limit:int,content_byte_limit:int,digest_byte_limit:int}; Units: rows and bytes as named.
        // Scope: one preview-state response; Consumers: widget query, raw content validation and digest encoder.
        // Rationale: reuse service-owned row/content caps and keep the canonical read-only hash bounded.
        $widgetDigestLimits = [
            'row_limit' => \Gallery\Services\PUBLIC_WIDGET_MAX_ITEMS,
            'content_byte_limit' =>
                \Gallery\Services\PUBLIC_WIDGET_CONTENT_MAX_BYTES,
            'digest_byte_limit' => 1048576,
        ];
        $widgetRowLimit = $widgetDigestLimits['row_limit'];
        $widgetContentByteLimit = $widgetDigestLimits['content_byte_limit'];
        $widgetDigestByteLimit = $widgetDigestLimits['digest_byte_limit'];
        $widgetRows = $pdo->query(
            'SELECT widget_id, title,
                CASE WHEN OCTET_LENGTH(content_md) <= '
                . $widgetContentByteLimit
                . ' THEN content_md ELSE NULL END AS content_md,
                status, page_scope, placement_mode, flow_slot, floating_anchor, x_permille, y_permille,
                width_px, mobile_fallback, appearance, sort_order, source_language, revision,
                created_at, updated_at, OCTET_LENGTH(content_md) AS content_bytes
            FROM public_content_widgets ORDER BY widget_id LIMIT '
                . ($widgetRowLimit + 1),
        );
        if ($widgetRows === false) {
            throw new RuntimeException('Widget state could not be read.');
        }
        // Hash fixed-order length-prefixed raw values so valid control characters do not expand through JSON escaping.
        $widgetDigestFields = [
            'widget_id',
            'title',
            'content_md',
            'status',
            'page_scope',
            'placement_mode',
            'flow_slot',
            'floating_anchor',
            'x_permille',
            'y_permille',
            'width_px',
            'mobile_fallback',
            'appearance',
            'sort_order',
            'source_language',
            'revision',
            'created_at',
            'updated_at',
        ];
        $widgetStateContext = hash_init('sha256');
        $widgetRowCount = 0;
        $widgetSerializedBytes = 0;
        while (($widgetRow = $widgetRows->fetch(PDO::FETCH_ASSOC)) !== false) {
            $widgetRowCount++;
            if ($widgetRowCount > $widgetRowLimit) {
                throw new RuntimeException(
                    'Widget state exceeds the row limit.',
                );
            }
            $widgetContentBytes = (int) ($widgetRow['content_bytes'] ?? -1);
            if (
                $widgetContentBytes < 0
                || $widgetContentBytes > $widgetContentByteLimit
                || !is_string($widgetRow['content_md'] ?? null)
            ) {
                throw new RuntimeException(
                    'Widget state exceeds the content limit.',
                );
            }
            if (($widgetSerializedBytes + 2) > $widgetDigestByteLimit) {
                throw new RuntimeException(
                    'Widget state exceeds the digest byte limit.',
                );
            }
            hash_update($widgetStateContext, 'R;');
            $widgetSerializedBytes += 2;
            foreach ($widgetDigestFields as $field) {
                $value = $widgetRow[$field] ?? null;
                if ($value !== null && !is_string($value) && !is_int($value)) {
                    throw new RuntimeException(
                        'Widget state contains an unsupported digest value.',
                    );
                }
                $encodedValue = $value === null
                    ? 'N;'
                    : strlen((string) $value) . ':' . (string) $value . ';';
                $encodedField = $field . '=' . $encodedValue;
                $encodedBytes = strlen($encodedField);
                if (
                    ($widgetSerializedBytes + $encodedBytes)
                    > $widgetDigestByteLimit
                ) {
                    throw new RuntimeException(
                        'Widget state exceeds the digest byte limit.',
                    );
                }
                hash_update($widgetStateContext, $encodedField);
                $widgetSerializedBytes += $encodedBytes;
            }
        }
        $widgetStateHash = hash_final($widgetStateContext);
        $snapshotStage = 'telemetry_events';
        $telemetryCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM telemetry_events',
        )->fetchColumn();
        $snapshotStage = 'telemetry_sessions';
        $telemetrySessionCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM telemetry_sessions',
        )->fetchColumn();
        $snapshotStage = 'telemetry_hourly_metrics';
        $telemetryHourlyCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM telemetry_hourly_metrics',
        )->fetchColumn();
        $snapshotStage = 'thumbnail_variants';
        $variants = $pdo->query("SELECT v.id, v.image_id, v.size_px, v.format, v.derivative_version, v.width, v.height,
                v.file_size, v.modified_at, v.status, v.status_reason, v.checked_at, v.created_at, v.updated_at
            FROM image_thumbnail_variants v
            INNER JOIN images i ON i.id = v.image_id
            WHERE i.gallery_id = (SELECT id FROM galleries WHERE folder_path = 'seed' LIMIT 1)
            ORDER BY v.id")->fetchAll(
            PDO::FETCH_ASSOC,
        );
        $snapshotStage = 'image_metadata';
        $imageMetadata = $pdo->query(
            "SELECT id, thumbnail_metadata_refreshed_at FROM images
            WHERE gallery_id = (SELECT id FROM galleries WHERE folder_path = 'seed' LIMIT 1) ORDER BY id",
        )->fetchAll(PDO::FETCH_ASSOC);
        $snapshotStage = 'gallery_files';
        $galleryFiles = [];
        $galleryRoot = __DIR__ . '/galleries/seed';
        if (is_dir($galleryRoot)) {
            $files =
                new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                    $galleryRoot,
                    FilesystemIterator::SKIP_DOTS,
                ));
            foreach ($files as $file) {
                if ($file->isFile() && !$file->isLink()) {
                    $relative = str_replace(
                        '\\',
                        '/',
                        substr($file->getPathname(), strlen($galleryRoot) + 1),
                    );
                    $galleryFiles[$relative] = [
                        'size' => $file->getSize(),
                        'modified' => $file->getMTime(),
                        'sha256' => hash_file('sha256', $file->getPathname()),
                    ];
                }
            }
            ksort($galleryFiles);
        }
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'telemetry_events' => $telemetryCount,
            'telemetry_sessions' => $telemetrySessionCount,
            'telemetry_hourly_metrics' => $telemetryHourlyCount,
            'thumbnail_variants' => $variants,
            'image_metadata' => $imageMetadata,
            'gallery_files' => $galleryFiles,
            'public_widgets_sha256' => $widgetStateHash,
        ], JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        // Keep disposable-server diagnostics useful without returning SQL messages, tokens or filesystem paths.
        http_response_code(500);
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'error' => 'snapshot_failed',
            'stage' => $snapshotStage,
            'type' => get_class($exception),
            'source' => basename($exception->getFile()),
            'line' => $exception->getLine(),
        ], JSON_THROW_ON_ERROR);
    }
    return;
}
header(
    "Content-Security-Policy: connect-src 'self'; img-src 'self' data: blob:; frame-src 'self'",
);
if (in_array(
    $path,
    ['/__workflow_' . $token, '/__workflow_' . $token . '/public-widgets'],
    true,
)) {
    // Establish the real anonymous session before the harness starts browser
    // subrequests. Concurrent first requests (including an automatic favicon)
    // must not create competing cookies between login token GET and POST.
    require_once __DIR__ . '/app/bootstrap.php';
    \Gallery\Core\cms_start_session(\Gallery\Core\cms_config());
    if (session_status() !== PHP_SESSION_ACTIVE)
        throw new RuntimeException('Workflow browser session could not start.');
    \Gallery\Core\csrf_token();
    session_write_close();
}
if ($path === '/__workflow_' . $token) {
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    echo
        '<!doctype html><html lang="en" data-workflow-session-established="1"><meta charset="utf-8"><title>Isolated workflow</title><body>';
    echo
        '<script id="credentials" type="application/json">'
            . json_encode(
                json_decode(
                    (string) file_get_contents(__DIR__ . '/seed.json'),
                    true,
                ),
                JSON_HEX_TAG,
            )
            . '</script>';
    $logFixturePath = __DIR__ . '/browser-log-records.json';
    if (is_file($logFixturePath)) {
        echo '<script id="admin-log-records" type="application/json">'
            . json_encode(
                json_decode((string) file_get_contents($logFixturePath), true, 512, JSON_THROW_ON_ERROR),
                JSON_HEX_TAG | JSON_THROW_ON_ERROR,
            )
            . '</script>';
    }
    echo
        '<iframe id="application" title="Disposable gallery" style="width:1280px;height:900px"></iframe>';
    echo '<script src="/__workflow_' . $token . '.js"></script></body></html>';
    return;
}
if ($path === '/__workflow_' . $token . '.js') {
    header('Content-Type: text/javascript');
    readfile(__DIR__ . '/browser.js');
    return;
}
if ($path === '/__workflow_' . $token . '/public-widgets') {
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    echo
        '<!doctype html><html lang="en" data-workflow-session-established="1"><meta charset="utf-8"><title>Public widget persistence workflow</title><body>';
    echo
        '<script id="credentials" type="application/json">'
            . json_encode(
                json_decode(
                    (string) file_get_contents(__DIR__ . '/seed.json'),
                    true,
                ),
                JSON_HEX_TAG,
            )
            . '</script>';
    echo
        '<iframe id="application" title="Disposable gallery" style="width:1280px;height:900px"></iframe>';
    echo
        '<script src="/__workflow_'
            . $token
            . '/public-widgets.js"></script></body></html>';
    return;
}
if ($path === '/__workflow_' . $token . '/public-widgets.js') {
    header('Content-Type: text/javascript');
    readfile(__DIR__ . '/public-widget-persistence-browser.js');
    return;
}
if (
    $path === '/__workflow_' . $token . '/public-widgets/result'
    && $_SERVER['REQUEST_METHOD'] === 'POST'
) {
    $result = json_decode(
        (string) file_get_contents('php://input', false, null, 0, 4096),
        true,
    );
    $detail = is_array($result) ? $result['detail'] ?? null : null;
    $detailIsSafe =
        !is_array($result)
        || !array_key_exists('detail', $result)
        || (
            is_string($detail)
            && preg_match('/^[a-zA-Z0-9 ._-]{0,180}$/D', $detail) === 1
        );
    if (
        is_array($result)
        && is_bool($result['ok'] ?? null)
        && preg_match(
            '/^[a-zA-Z0-9 ._-]{1,100}$/D',
            (string) ($result['stage'] ?? ''),
        ) === 1
        && $detailIsSafe
    ) {
        file_put_contents(__DIR__ . '/browser-widget-result.json', json_encode(
            $result,
            JSON_THROW_ON_ERROR,
        ));
    }
    http_response_code(204);
    return;
}
if (
    $path === '/__workflow_' . $token . '/result'
    && $_SERVER['REQUEST_METHOD'] === 'POST'
) {
    $result = json_decode(
        (string) file_get_contents('php://input', false, null, 0, 4096),
        true,
    );
    if (
        is_array($result)
        && is_bool($result['ok'] ?? null)
        && preg_match(
            '/^[a-zA-Z0-9 ._-]{1,100}$/D',
            (string) ($result['stage'] ?? ''),
        )
    ) {
        file_put_contents(__DIR__ . '/browser-result.json', json_encode(
            $result,
            JSON_THROW_ON_ERROR,
        ));
    }
    http_response_code(204);
    return;
}
// The PHP built-in server would otherwise serve existing files outside the app's media authorization.
// Only public assets are allowed through; originals, runtime files and config are never static routes.
if (str_starts_with($path, '/assets/')) {
    $target = realpath(__DIR__ . '/public' . $path);
    if (
        $target
        && str_starts_with(
            str_replace('\\', '/', $target),
            str_replace('\\', '/', __DIR__) . '/public/assets/',
        )
    )
        return false;
    http_response_code(404);
    return;
}
// The router script is the PHP server's entry point, but application routing expects SCRIPT_NAME to
// identify the included public front controller. Keep clean asset paths out of the inferred mount path.
// Exercise the same front controller under one controlled installation mount.
$_SERVER['SCRIPT_NAME'] = $path === '/discovery-mount/index.php'
    ? '/discovery-mount/index.php'
    : '/index.php';
require __DIR__ . '/public/index.php';
