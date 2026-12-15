<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_authoring_environment.php
 * Module Type: Audit Environment Support
 * Purpose: Discover the runtimes required by the source-only authoring audit.
 * Responsibilities:
 *   - Reuse the central runtime lookup and bounded process probes.
 *   - Report unavailable prerequisites and optional fixture coverage.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace PhpGallery\Audit;

/**
 * Keep authoring feedback within the project's PHP compatibility floor.
 * Type: string. Units: PHP version. Scope: the authoring CLI runtime.
 * Consumers: audit_authoring_php_problems().
 * Rationale: PHP 8.1 provides the types and runtime functions used by the audit.
 */
const AUDIT_AUTHORING_PHP_FLOOR = '8.1.0';

/**
 * Require Python support for the AST worker's evaluated union annotations.
 * Type: string. Units: Python version. Scope: the authoring Python AST worker.
 * Consumers: audit_authoring_environment().
 * Rationale: Python 3.10 introduced union types used by the existing scanner.
 */
const AUDIT_AUTHORING_PYTHON_FLOOR = '3.10';

/**
 * Identify missing PHP features before the audit uses its process runner.
 * @return list<string> Required PHP version, extension and function gaps.
 */
function audit_authoring_php_problems(): array
{
    $problems = [];
    if (version_compare(PHP_VERSION, AUDIT_AUTHORING_PHP_FLOOR, '<')) {
        $problems[] = 'Use PHP ' . AUDIT_AUTHORING_PHP_FLOOR . ' or later.';
    }
    $extensions = ['ctype', 'json', 'pdo', 'tokenizer'];
    $missingExtensions = array_filter(
        $extensions,
        static fn(string $extension): bool => !extension_loaded($extension),
    );
    if ($missingExtensions !== []) {
        $problems[] = 'Enable PHP extensions ' . implode(', ', $missingExtensions) . '.';
    }
    $processFunctions = ['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'];
    $missingFunctions = array_filter(
        $processFunctions,
        static fn(string $function): bool => !function_exists($function),
    );
    if ($missingFunctions !== []) {
        $problems[] = 'Enable PHP process functions ' . implode(', ', $missingFunctions) . '.';
    }
    return $problems;
}

/**
 * Describe optional test availability without connecting to a service or starting a fixture.
 * @param array<string,array{extensions?:list<string>}> $phpTests Registered regression prerequisites.
 * @param string|null $browser Discovered browser executable, or null when unavailable.
 * @return list<array{component:string,status:'SKIP',value:string}> Optional coverage gaps.
 */
function audit_authoring_optional_coverage(array $phpTests, ?string $browser): array
{
    $extensions = array_unique(array_merge(...array_column($phpTests, 'extensions')));
    $missing = array_filter(
        $extensions,
        static fn(string $extension): bool => !extension_loaded($extension),
    );
    sort($missing, SORT_STRING);
    $database = 'No disposable database configured.';
    if (!extension_loaded('pdo_mysql')) {
        $database = 'PDO MySQL is unavailable.';
    } elseif (getenv('GALLERY_WORKFLOW_ENABLE') === 'disposable-only') {
        $mysql = (string) getenv('GALLERY_WORKFLOW_MYSQL_BIN');
        $configured = ($mysql !== '' && is_executable($mysql))
            || getenv('GALLERY_WORKFLOW_DB_HOST') === '127.0.0.1';
        $database = $configured
            ? 'Disposable database settings detected. The workflow runner verifies readiness.'
            : 'Disposable database opt-in has no detected local executable or loopback service.';
    }

    $browserAvailability = $browser !== null
        ? 'Browser executable detected. The browser suite verifies startup.'
        : 'Chromium executable unavailable or disabled.';
    return [
        [
            'component' => 'PHP functional coverage',
            'status' => STATUS_SKIP,
            'value' => $missing === []
                ? 'Registered PHP test extensions are loaded. Use the relevant functional suite.'
                : 'Some registered PHP tests need extensions ' . implode(', ', $missing) . '.',
        ],
        [
            'component' => 'Disposable database coverage',
            'status' => STATUS_SKIP,
            'value' => $database,
        ],
        [
            'component' => 'Chromium coverage',
            'status' => STATUS_SKIP,
            'value' => $browserAvailability,
        ],
    ];
}

/**
 * Resolve and verify the components used by authoring without installing dependencies.
 * @param array{php_test_requirements?:array<string,array{extensions?:list<string>}>} $registry Central registry containing optional per-test extension requirements.
 * @return array{environment:list<array{component:string,status:'PASS'|'BLOCKED'|'SKIP',value:string}>,problems:list<string>,php_usable:bool,node:?string,git:?string} Compact component observations and verified command handles.
 */
function audit_authoring_environment(array $registry): array
{
    $phpProblems = audit_authoring_php_problems();
    $phpUsable = $phpProblems === [];
    $phpVersion = PHP_VERSION . ' (' . PHP_BINARY . ')';
    $environment = [[
        'component' => 'PHP CLI',
        'status' => $phpUsable ? STATUS_PASS : STATUS_BLOCKED,
        'value' => $phpUsable ? $phpVersion : $phpVersion . '. ' . implode(' ', $phpProblems),
    ]];
    $problems = $phpProblems;
    $node = null;
    $git = null;
    $browser = resolve_browser_executable();

    if ($phpUsable) {
        $node = resolve_executable('PHP_GALLERY_NODE', ['node']);
        $nodeVersion = $node === null
            ? 'unavailable'
            : audit_tool_version([$node], ['--version']);
        $knownNodeVersion = preg_match('/^v\d+\.\d+\.\d+(?:[-+][\w.-]+)?$/D', $nodeVersion) === 1;
        if ($node !== null && $knownNodeVersion) {
            foreach ([JAVASCRIPT_MODULE_LINT_OPTIONS, JAVASCRIPT_SCRIPT_LINT_OPTIONS] as $flags) {
                if (audit_tool_version([$node], [...$flags, '--version']) !== $nodeVersion) {
                    $node = null;
                    break;
                }
            }
        } else {
            $node = null;
            $nodeVersion = 'unavailable';
        }
        $python = resolve_python_command();
        $pythonVersion = $python === null
            ? 'unavailable'
            : audit_tool_version($python, ['--version']);
        if (preg_match('/^Python (3\.\d+(?:\.\d+)?)$/D', $pythonVersion, $match) !== 1) {
            $pythonVersion = 'unavailable';
            $python = null;
        } elseif (version_compare($match[1], AUDIT_AUTHORING_PYTHON_FLOOR, '<')) {
            $pythonVersion = $match[1];
            $python = null;
        }
        $git = resolve_executable('PHP_GALLERY_GIT', ['git']);
        $gitVersion = $git === null ? 'unavailable' : audit_tool_version([$git], ['--version']);
        if (preg_match('/^git version \d+\.\d+\b/', $gitVersion) !== 1) {
            $git = null;
        }

        $tools = [
            [
                'component' => 'Node.js',
                'status' => $node !== null ? STATUS_PASS : STATUS_BLOCKED,
                'value' => $node !== null ? $nodeVersion :
                    'Node.js version ' . $nodeVersion . '. Use Node 22 or set PHP_GALLERY_NODE '
                    . 'to an executable supporting both lint modes.',
            ],
            [
                'component' => 'Python',
                'status' => $python !== null ? STATUS_PASS : STATUS_BLOCKED,
                'value' => $python !== null ? $pythonVersion : 'Python version ' . $pythonVersion
                    . '. Use Python ' . AUDIT_AUTHORING_PYTHON_FLOOR . '+ or set PHP_GALLERY_PYTHON.',
            ],
            [
                'component' => 'Git',
                'status' => $git !== null ? STATUS_PASS : STATUS_BLOCKED,
                'value' => $git !== null ? $gitVersion : 'Install Git or set PHP_GALLERY_GIT.',
            ],
        ];
        foreach ($tools as $tool) {
            if ($tool['status'] === STATUS_BLOCKED) {
                $problems[] = $tool['value'];
            }
        }
        $environment = array_merge($environment, $tools);
    }
    return [
        'environment' => array_merge($environment, audit_authoring_optional_coverage(
            $registry['php_test_requirements'] ?? [],
            $browser,
        )),
        'problems' => $problems,
        'php_usable' => $phpUsable,
        'node' => $node,
        'git' => $git,
    ];
}
