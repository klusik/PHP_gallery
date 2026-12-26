<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tools/symbol-catalogue/index.php
 * Module Type: Development Tool
 * Purpose: Build and verify the PHP symbol index.
 * Responsibilities: Inventory source, resolve references, derive roots and publish snapshots.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tools\SymbolCatalogue;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RuntimeException;

require_once __DIR__ . '/../../scripts/generate_runtime_modules.php';
require_once __DIR__ . '/analyzer.php';
require_once __DIR__ . '/graph.php';

/**
 * Identify the snapshot data format.
 * @var int
 * Units: schema revision. Scope: local snapshot storage.
 * Consumers: generator and CLI reader.
 * Rationale: Reject snapshots with incompatible structure.
 */
const SCHEMA_VERSION = 2;

/**
 * Identify the analysis rules used to build the snapshot.
 * @var int
 * Units: analyzer revision. Scope: local snapshot storage.
 * Consumers: generator, fingerprint and CLI reader.
 * Rationale: Distinguish snapshots produced by different analysis rules.
 */
const ANALYZER_VERSION = 4;

/**
 * Locate disposable snapshots and the installed development parser.
 * @var string
 * Units: repository-relative path. Scope: symbol catalogue.
 * Consumers: generator, explorer exporter and CLI reader.
 * Rationale: Use the Git-ignored and production-excluded cache owner.
 */
const CACHE = 'cache/symbol-catalogue';

/**
 * Identify the pinned development parser used for syntax trees.
 * @var string
 * Units: directory basename. Scope: local catalogue generation.
 * Consumers: parser loader and input fingerprint.
 * Rationale: Bind syntax and resolution behavior to a documented release.
 */
const PARSER = 'PHP-Parser-5.6.2';

/** Run Git with an explicit checkout and return exact stdout.
 * @param string $root Checkout directory.
 * @param list<string> $arguments Git arguments.
 * @param bool $allowNoMatches Whether exit 1 denotes an empty Git grep result.
 * @return string Git output.
 */
function git(string $root, array $arguments, bool $allowNoMatches = false): string
{
    $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => STDERR], $pipes, $root);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start Git.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if (($status !== 0 && !($allowNoMatches && $status === 1)) || $output === false) {
        throw new RuntimeException('Cannot read Git state.');
    }
    return $output;
}

/** Identify lexical ownership separately from roots that reach the file.
 * @param string $path Repository-relative PHP file.
 * @return list<string> Source context labels.
 */
function sourceContexts(string $path): array
{
    return match (true) {
        preg_match('~^(tests|tools/perf)/~', $path) === 1 => ['test'],
        preg_match('~^(reset\.php|scripts/recovery(?:\.php|/))~', $path) === 1 => ['recovery'],
        preg_match('~^(install\.php|setup-gallery\.php|config\.example\.php|database/migrations/|scripts/migrate\.php)~', $path) === 1 => ['installation'],
        preg_match('~^scripts/(application_update|site_maintenance|telemetry_maintenance|create_admin|reconcile_admin_operations|reconcile_image_moves|cooperative_renew)\.php$~', $path) === 1 => ['production'],
        preg_match('~^(app|public)/~', $path) === 1, $path === 'index.php' => ['production'],
        default => ['development'],
    };
}

/** Encode canonical UTF-8 data with the same rules in every output.
 * @param array<string|int,mixed> $data JSON-compatible index or result.
 * @param int $flags Additional output flags.
 * @return string JSON payload.
 */
function json(array $data, int $flags = 0): string
{
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | $flags);
}

/** Snapshot Git-controlled paths and on-disk PHP inputs without parsing them.
 * @param string $root Checkout directory.
 * @return array{commit:string,dirty:bool,fingerprint:string,files:array<string,string|null>} Snapshot identity.
 */
function inputs(string $root): array
{
    $commit = trim(git($root, ['rev-parse', 'HEAD']));
    $dirty = git($root, ['status', '--porcelain=v1', '-z', '--untracked-files=all']) !== '';
    $paths = explode("\0", git($root, ['ls-files', '-z', '--cached']));
    $files = [];
    foreach ($paths as $path) {
        if (!preg_match('~^(?:(?:app|public|database/migrations|scripts|tests|tools|\.github)/.+\.php|(?:index|install|reset|setup-gallery|config\.example)\.php)$~D', $path)
            || preg_match('~(?:^|/)(?:vendor|node_modules|cache|_for_codex|config\.php)(?:/|$)~', $path)
            || $path === 'app/runtime/modules.php') {
            continue;
        }
        $absolute = $root . '/' . $path;
        $real = realpath($absolute);
        $files[$path] = $real !== false && str_replace('\\', '/', $real) === str_replace('\\', '/', $absolute)
            && is_file($absolute) && is_readable($absolute) ? hash_file('sha256', $absolute) : null;
    }
    $policy = [];
    foreach (['.gitignore', 'app/production-files.json', 'app/runtime/modules.php', 'tools/symbol-catalogue/explorer.html'] as $path) {
        $policy[$path] = is_file($root . '/' . $path) ? hash_file('sha256', $root . '/' . $path) : null;
    }
    $parser = [];
    $library = $root . '/' . CACHE . '/' . PARSER . '/lib';
    if (is_dir($library)) {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($library, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $path = $entry->getPathname();
                $parser[str_replace('\\', '/', substr($path, strlen($library) + 1))] = hash_file('sha256', $path);
            }
        }
        ksort($parser, SORT_STRING);
    }
    ksort($files, SORT_STRING);
    return [
        'commit' => $commit, 'dirty' => $dirty,
        'fingerprint' => hash('sha256', json([SCHEMA_VERSION, ANALYZER_VERSION, PARSER, $files, $policy, $parser])),
        'files' => $files,
    ];
}

/** Return the PHP symbol space used for resolution.
 * @param string $kind Declaration category.
 * @return string Lookup space.
 */
function symbolSpace(string $kind): string
{
    return match ($kind) {
        'method', 'constructor' => 'method',
        'class', 'enum', 'interface', 'trait' => 'type',
        default => $kind,
    };
}

/** Narrow occurrences to the declaring file and admitted source context.
 * @param list<string> $candidates Possible declaration identities.
 * @param array<string,array<string,mixed>> $symbols Symbol records by occurrence.
 * @param string $path Origin path.
 * @param string $context Origin source context.
 * @return list<string> Candidates consistent with observed source ownership.
 */
function contextualTargets(array $candidates, array $symbols, string $path, string $context): array
{
    $local = $shared = [];
    foreach ($candidates as $id) {
        $target = $symbols[$id];
        $targetContext = $target['source_contexts'][0];
        if ($target['path'] === $path) {
            $local[] = $id;
        }
        if ($targetContext === $context || in_array($targetContext, ['production', 'installation', 'recovery'], true)
            || ($context === 'test' && $targetContext === 'development')) {
            $shared[] = $id;
        }
    }
    return $context === 'test' && $local ? $local : $shared;
}

/** Resolve local method declarations using nearest inheritance and trait evidence.
 * @param string $name Qualified method name.
 * @param array<string,array<string,list<string>>> $lookup Symbol occurrences by space and spelling.
 * @param array<string,array<string,mixed>> $symbols Symbol records by occurrence.
 * @param array<string,true> $seen Types already examined along this route.
 * @return list<string> Candidate occurrences.
 */
function methodTargets(string $name, array $lookup, array $symbols, array $seen = []): array
{
    if (isset($lookup['method'][$name])) {
        return $lookup['method'][$name];
    }
    [$type, $method] = explode('::', $name, 2);
    if (isset($seen[$type])) {
        return [];
    }
    $seen[$type] = true;
    $traits = [];
    $parents = [];
    foreach ($lookup['type'][$type] ?? [] as $id) {
        $relations = $symbols[$id]['relationships'];
        foreach ($relations['traits'] ?? [] as $trait) {
            array_push($traits, ...methodTargets(strtolower($trait) . '::' . $method, $lookup, $symbols, $seen));
        }
        foreach ($relations['extends'] ?? [] as $parent) {
            array_push($parents, ...methodTargets(strtolower($parent) . '::' . $method, $lookup, $symbols, $seen));
        }
    }
    return array_values(array_unique($traits ?: $parents));
}

/** Resolve a direct function result to a public method on a proven final receiver.
 * @param array{names:list<string>,method:string,nullsafe:bool,scope:?string} $receiver Factory call syntax and requested method.
 * @param array<string,array{class:string,nullable:bool}> $returns Native return evidence by function occurrence.
 * @param array<string,array<string,list<string>>> $lookup Symbol occurrences by space and spelling.
 * @param array<string,array<string,mixed>> $symbols Symbol records by occurrence.
 * @param string $context Origin source context.
 * @return array{method:string,factory:string,nullable:bool}|null Concrete method and return evidence, or null when unproved.
 */
function factoryMethod(array $receiver, array $returns, array $lookup, array $symbols, string $context): ?array
{
    $factories = [];
    foreach ($receiver['names'] as $name) {
        $factories = contextualTargets($lookup['function'][strtolower($name)] ?? [], $symbols, '', $context);
        if ($factories) {
            break;
        }
    }
    if (count($factories) !== 1 || $symbols[$factories[0]]['conditional'] || !isset($returns[$factories[0]])) {
        return null;
    }

    $return = $returns[$factories[0]];
    $method = concreteReceiverMethod($return['class'], $receiver['method'], $receiver['scope'], $lookup, $symbols, $context);
    return $method === null ? null : [
        'method' => $method, 'factory' => $factories[0], 'nullable' => $return['nullable'],
    ];
}

/** Resolve a public concrete method on a uniquely indexed final receiver.
 * @param string $type Native receiver class.
 * @param string $method Requested method.
 * @param string|null $scope Lexical calling scope.
 * @param array<string,array<string,list<string>>> $lookup Symbol occurrences by space and spelling.
 * @param array<string,array<string,mixed>> $symbols Symbol records by occurrence.
 * @param string $context Origin source context.
 * @return string|null Method occurrence or unproved dispatch.
 */
function concreteReceiverMethod(string $type, string $method, ?string $scope, array $lookup, array $symbols, string $context): ?string
{
    $type = strtolower($type);
    $method = strtolower($method);
    if ($scope !== null) {
        $scope = strtolower($scope);
        // PHP can select a private method from the calling scope ahead of a public override.
        foreach ($lookup['method'][$scope . '::' . $method] ?? [] as $id) {
            if (in_array('private', $symbols[$id]['modifiers'], true)) {
                return null;
            }
        }
        foreach ($lookup['type'][$scope] ?? [] as $id) {
            if ($symbols[$id]['kind'] === 'trait' || !empty($symbols[$id]['relationships']['traits'])) {
                return null;
            }
        }
    }
    $seen = [];
    while (!isset($seen[$type])) {
        $types = contextualTargets($lookup['type'][$type] ?? [], $symbols, '', $context);
        if (count($types) !== 1) {
            return null;
        }
        $class = $symbols[$types[0]];
        if ($class['kind'] !== 'class' || $class['conditional']
            || (!$seen && !in_array('final', $class['modifiers'], true))) {
            return null;
        }
        $name = $type . '::' . $method;
        if (isset($lookup['method'][$name])) {
            $targets = contextualTargets(methodTargets($name, $lookup, $symbols), $symbols, '', $context);
            if (count($targets) !== 1
                || array_intersect(['private', 'protected', 'abstract'], $symbols[$targets[0]]['modifiers'])) {
                return null;
            }
            return $targets[0];
        }
        // Trait aliases and unknown ancestors can change the inherited implementation.
        $relations = $class['relationships'];
        if (!empty($relations['traits']) || empty($relations['extends'])) {
            return null;
        }
        $seen[$type] = true;
        $type = strtolower($relations['extends'][0]);
    }
    return null;
}

/** Find the native declaration read by a direct lexical property receiver.
 * @param string $scope Lexical class name.
 * @param string $property Case-sensitive property name.
 * @param array<string,array<string,list<array{type:?array{class:string,nullable:bool},private:bool,line:int}>>> $properties Properties by class occurrence and name.
 * @param array<string,array<string,list<string>>> $lookup Symbol occurrences by space and spelling.
 * @param array<string,array<string,mixed>> $symbols Symbol records by occurrence.
 * @param string $context Origin source context.
 * @return array{class:string,nullable:bool,declaration:string,line:int}|null Native type and declaration location, or unproved lookup.
 */
function nativeReceiverProperty(string $scope, string $property, array $properties, array $lookup, array $symbols, string $context): ?array
{
    $type = strtolower($scope);
    $seen = [];
    $closed = false;
    while (!isset($seen[$type])) {
        $types = contextualTargets($lookup['type'][$type] ?? [], $symbols, '', $context);
        if (count($types) !== 1) {
            return null;
        }
        $id = $types[0];
        $class = $symbols[$id];
        $relations = $class['relationships'];
        if ($class['kind'] !== 'class' || $class['conditional'] || !empty($relations['traits'])) {
            return null;
        }
        if (!$seen) {
            $closed = in_array('final', $class['modifiers'], true);
        }
        $declarations = $properties[$id][$property] ?? [];
        if ($declarations) {
            if (count($declarations) !== 1) {
                return null;
            }
            $declaration = $declarations[0];
            // Only a lexical private slot is fixed in an extensible calling class.
            if ($declaration['type'] === null || ($declaration['private'] ? (bool) $seen : !$closed)) {
                return null;
            }
            return $declaration['type'] + ['declaration' => $id, 'line' => $declaration['line']];
        }
        if (!$closed || empty($relations['extends'])) {
            return null;
        }
        $seen[$type] = true;
        $type = strtolower($relations['extends'][0]);
    }
    return null;
}

/** Seed lifecycle roots and the authoritative HTTP dispatch table.
 * @param string $root Checkout directory.
 * @param array<string,array<string,list<string>>> $lookup Symbol occurrence lookup.
 * @param array<string,array<string,mixed>> $symbols Symbol records by occurrence.
 * @return array{roots:list<array<string,string>>,gaps:list<string>} Roots and missing evidence.
 */
function roots(string $root, array $lookup, array $symbols): array
{
    $roots = [];
    $gaps = [];
    $entries = [
        'index.php' => 'compatibility HTTP entry', 'public/index.php' => 'HTTP front controller',
        'install.php' => 'installer', 'setup-gallery.php' => 'standalone installer',
        'reset.php' => 'HTTP recovery', 'scripts/recovery.php' => 'recovery CLI',
        'scripts/application_update.php' => 'updater CLI',
        'scripts/site_maintenance.php' => 'maintenance CLI',
        'scripts/cooperative_renew.php' => 'operator CLI documented in docs/HTTP_ENTRYPOINTS.md',
        'scripts/telemetry_maintenance.php' => 'telemetry maintenance CLI',
        'scripts/migrate.php' => 'migration CLI', 'scripts/create_admin.php' => 'admin CLI',
        'scripts/reconcile_admin_operations.php' => 'reconciliation CLI',
        'scripts/reconcile_image_moves.php' => 'image move reconciliation CLI',
    ];
    foreach ($lookup['file'] ?? [] as $path => [$id]) {
        $context = $symbols[$id]['source_contexts'][0];
        $evidence = $entries[$path] ?? null;
        if ($evidence === null && preg_match('~^tests/(?:run|[^/]+_test)\.php$~D', $path)) {
            $evidence = 'top-level test harness';
        }
        if ($evidence === null && $context === 'development' && preg_match('~^(?:scripts|tools/symbol-catalogue)/[^/]+\.php$~D', $path)
            && preg_match('/SCRIPT_FILENAME|\$argv|\bgetopt\s*\(/', (string) file_get_contents($root . '/' . $path))) {
            $evidence = 'CLI argument or entry guard';
        }
        if ($evidence !== null) {
            $roots[] = ['id' => $id, 'context' => $context, 'evidence' => $evidence . ' (' . $path . ')'];
        }
    }
    try {
        $dispatch = 'app/bootstrap/dispatch.php';
        $handlers = \Gallery\Tools\RuntimeModules\runtime_route_handlers_from_source((string) file_get_contents($root . '/' . $dispatch));
        foreach ($handlers as $route => $name) {
            $targets = contextualTargets($lookup['function'][strtolower($name)] ?? [], $symbols, $dispatch, 'production');
            if (count($targets) === 1) {
                $roots[] = ['id' => $targets[0], 'context' => 'production', 'evidence' => $dispatch . ' route ' . $route];
            } else {
                $gaps[] = 'Missing or ambiguous route handler: ' . $route;
            }
        }
    } catch (RuntimeException $exception) {
        $gaps[] = $exception->getMessage();
    }
    return ['roots' => $roots, 'gaps' => $gaps];
}

/** Generate the index from the current content, without running authored PHP.
 * @param string $root Checkout directory.
 * @param array{commit:string,dirty:bool,fingerprint:string,files:array<string,string|null>} $snapshot Captured source inputs.
 * @return array<string,mixed> Versioned catalogue.
 */
function build(string $root, array $snapshot): array
{
    $parserDirectory = $root . '/' . CACHE . '/' . PARSER . '/lib/';
    if (!is_file($parserDirectory . 'PhpParser/ParserFactory.php')) {
        throw new RuntimeException('Missing developer PHP-Parser. See tools/symbol-catalogue/README.md.');
    }
    spl_autoload_register(static function (string $class) use ($parserDirectory): void {
        if (str_starts_with($class, 'PhpParser\\')) {
            $path = $parserDirectory . str_replace('\\', '/', $class) . '.php';
            if (is_file($path)) {
                require $path;
            }
        }
    });
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $traverser = new NodeTraverser(new NameResolver());
    $symbols = [];
    $references = [];
    $invoked = $arguments = $registry = $dispatch = $returns = $receivers = $properties = $propertyReceivers = [];
    $errors = [];
    foreach ($snapshot['files'] as $path => $hash) {
        if ($hash === null && !file_exists($root . '/' . $path)) {
            continue; // Tracked deletions are represented in the input fingerprint.
        }
        try {
            if ($hash === null) {
                throw new RuntimeException('Source is unsafe or unreadable.');
            }
            $source = file_get_contents($root . '/' . $path);
            if ($source === false || $hash !== hash('sha256', $source)) {
                throw new RuntimeException('Source is unreadable or changed during generation.');
            }
            $analyzer = new Analyzer($path, $source);
            $analyzer->analyze($traverser->traverse($parser->parse($source) ?? []));
            $symbols += $analyzer->symbols;
            $base = count($references);
            $invoked += $analyzer->invokedParameters;
            $returns += $analyzer->functionReturns;
            foreach ($analyzer->factoryReceivers as $offset => $receiver) {
                $receivers[$base + $offset] = $receiver;
            }
            $properties += $analyzer->properties;
            foreach ($analyzer->propertyReceivers as $offset => $receiver) {
                $propertyReceivers[$base + $offset] = $receiver;
            }
            $registry += $analyzer->registryValues;
            foreach ($analyzer->callableArguments as $offset => $values) {
                $arguments[$base + $offset] = $values;
            }
            foreach ($analyzer->registryDispatch as $offset => $projection) {
                $dispatch[$base + $offset] = $projection;
            }
            array_push($references, ...$analyzer->references);
        } catch (\PhpParser\Error | RuntimeException $exception) {
            $errors[$path] = $exception->getMessage();
        }
    }
    ksort($symbols, SORT_STRING);
    $lookup = [];
    $byFile = [];
    foreach ($symbols as $id => $symbol) {
        $space = symbolSpace($symbol['kind']);
        $key = match ($space) {
            'file', 'constant' => $symbol['name'],
            'closure' => $symbol['path'] . ':' . substr(strrchr($symbol['name'], ':'), 1),
            default => strtolower($symbol['name']),
        };
        $lookup[$space][$key][] = $id;
        $byFile[$symbol['path']][] = $id;
    }
    foreach (\Gallery\Tools\RuntimeDynamicDependencies\runtime_dynamic_dependency_callback_targets() as $caller => $targets) {
        $callers = contextualTargets($lookup['function'][strtolower($caller)] ?? [], $symbols, '', 'production');
        if (count($callers) !== 1) {
            continue;
        }
        $declaration = $symbols[$callers[0]];
        foreach ($targets as $target) {
            $references[] = [
                'caller' => $callers[0], 'path' => $declaration['path'], 'line' => $declaration['line'],
                'kind' => 'callable_registration', 'names' => [$target], 'space' => 'function', 'reason' => null,
                'evidence' => 'Reviewed owner: scripts/runtime_dynamic_dependencies.php',
            ];
        }
    }
    $counts = ['resolved' => 0, 'unresolved' => 0, 'external' => 0];
    for ($offset = 0; $offset < count($references); $offset++) {
        $edge = &$references[$offset];
        $targets = [];
        foreach ($edge['names'] as $name) {
            $key = match ($edge['space']) {
                'file' => normalizePath($name),
                'constant' => $name,
                'closure' => $edge['path'] . ':' . $name,
                default => strtolower($name),
            };
            $targets = $edge['space'] === 'method'
                ? methodTargets($key, $lookup, $symbols)
                : ($lookup[$edge['space']][$key] ?? []);
            $source = $symbols[$edge['caller']];
            $targets = contextualTargets($targets, $symbols, $edge['path'], $source['source_contexts'][0]);
            if (!$targets && $edge['space'] === 'method' && str_ends_with($key, '::__construct')) {
                $class = substr($key, 0, -strlen('::__construct'));
                $types = contextualTargets($lookup['type'][$class] ?? [], $symbols, $edge['path'], $source['source_contexts'][0]);
                if (count($types) === 1 && $symbols[$types[0]]['kind'] === 'class'
                    && !$symbols[$types[0]]['relationships']) {
                    $targets = $types;
                }
            }
            if ($targets) {
                break;
            }
        }
        if (isset($receivers[$offset])) {
            $receiver = $receivers[$offset];
            $context = $symbols[$edge['caller']]['source_contexts'][0];
            $inferred = factoryMethod($receiver, $returns, $lookup, $symbols, $context);
            if ($inferred !== null) {
                $factory = $symbols[$inferred['factory']];
                $targets = [$inferred['method']];
                $edge['names'] = [$symbols[$inferred['method']]['name']];
                $edge['reason'] = null;
                $edge['evidence'] = 'Native return of ' . $factory['name'] . ' at ' . $factory['path'] . ':' . $factory['line'];
                $edge['receiver_return'] = [
                    'factory' => $inferred['factory'], 'nullable' => $inferred['nullable'], 'nullsafe' => $receiver['nullsafe'],
                ];
            }
        }
        if (isset($propertyReceivers[$offset])) {
            $receiver = $propertyReceivers[$offset];
            $context = $symbols[$edge['caller']]['source_contexts'][0];
            $property = nativeReceiverProperty($receiver['scope'], $receiver['property'], $properties, $lookup, $symbols, $context);
            $method = $property === null ? null
                : concreteReceiverMethod($property['class'], $receiver['method'], $receiver['scope'], $lookup, $symbols, $context);
            if ($method !== null) {
                $declaration = $symbols[$property['declaration']];
                $targets = [$method];
                $edge['names'] = [$symbols[$method]['name']];
                $edge['reason'] = null;
                $edge['evidence'] = 'Native property ' . $declaration['name'] . '::$' . $receiver['property']
                    . ' at ' . $declaration['path'] . ':' . $property['line'];
                $edge['receiver_property'] = [
                    'declaration' => $property['declaration'], 'name' => $receiver['property'], 'line' => $property['line'],
                    'nullable' => $property['nullable'], 'nullsafe' => $receiver['nullsafe'],
                ];
            }
        }
        $target = count($targets) === 1 && $edge['reason'] === null ? $targets[0] : null;
        $edge['target'] = $target;
        $edge['status'] = $target !== null ? 'resolved' : ($edge['reason'] !== null || count($targets) > 1 ? 'unresolved' : 'external');
        $edge['reason'] ??= match ($edge['status']) {
            'unresolved' => 'ambiguous_declaration', 'external' => 'outside_catalogue', default => null,
        };
        $edge['candidates'] = count($targets) > 1 ? $targets : [];
        unset($edge['space']);
        $counts[$edge['status']]++;
        // Callback propagation requires a unique declaration whose parameter use is known.
        $boundArguments = $target === null ? [] : ($arguments[$offset] ?? []);
        foreach ($boundArguments as $position => $argument) {
            foreach ($invoked[$target][$position] ?? [] as $site) {
                // Keep the edge at the supplying call site so unrelated callers
                // of the same invoker cannot reach this specific argument.
                $references[] = $argument + [
                    'caller' => $edge['caller'], 'path' => $edge['path'], 'line' => $edge['line'],
                    'byte_offset' => $edge['byte_offset'], 'kind' => 'callable_registration', 'reason' => null,
                    'invocation' => $site,
                    'evidence' => 'Argument invoked by ' . $symbols[$target]['name']
                        . ' at ' . $site['path'] . ':' . $site['line'],
                ];
            }
        }
        $projection = $dispatch[$offset] ?? null;
        if ($projection !== null) {
            foreach ($registry[$projection['producer']][$projection['field']] ?? [] as $entry) {
                $references[] = [
                    'caller' => $edge['caller'], 'path' => $edge['path'], 'line' => $edge['line'],
                    'byte_offset' => $edge['byte_offset'], 'kind' => 'callable_registration', 'reason' => null,
                    'names' => $entry['names'], 'space' => $entry['space'],
                    'evidence' => 'Maintenance Center registry ' . $projection['field']
                        . ' at app/services/maintenance_center/registry.php:' . $entry['line'],
                ];
            }
        }
    }
    unset($edge);
    $rootInfo = roots($root, $lookup, $symbols);
    $graph = classify($symbols, $references, $rootInfo['roots'], $rootInfo['gaps'] !== [] || $errors !== []);
    foreach ($symbols as $id => &$symbol) {
        $symbol += $graph['classification'][$id];
    }
    unset($symbol);
    foreach ($references as &$edge) {
        $edge['contexts'] = $symbols[$edge['caller']]['contexts'];
    }
    unset($edge);
    unset($snapshot['files']);
    return [
        'schema_version' => SCHEMA_VERSION, 'analyzer_version' => ANALYZER_VERSION, 'language' => 'php',
        'configuration' => ['parser' => PARSER, 'source' => 'Git checkout', 'roots' => 'dispatch and lifecycle entry points'],
        'revision' => $snapshot,
        'coverage' => [
            'complete' => $errors === [], 'errors' => $errors, 'root_gaps' => $rootInfo['gaps'],
            'files' => count($byFile), 'entry_points' => array_count_values(array_column($rootInfo['roots'], 'context')),
            'reachability' => array_count_values(array_column($symbols, 'reachability')),
            'uncertain' => count(array_filter($symbols, static fn (array $symbol): bool => $symbol['uncertain'])),
            'uncertainty' => $graph['uncertainty'],
            'symbols' => array_count_values(array_column($symbols, 'kind')), 'references' => $counts,
        ],
        'limitations' => [
            'Root coverage is a lower bound. External consumers and dynamic dispatch may reach additional code.',
            'Calls are lexical evidence. Conditional code, receiver hints, callback registration and includes may not execute.',
            'Type and documentation references do not establish executable reachability.',
            'Receiver types use native parameters, lexical syntax and proven native function returns. No whole-program value or type inference is performed.',
        ],
        'symbols' => $symbols, 'references' => $references, 'roots' => $rootInfo['roots'],
        'components' => $graph['components'], 'by_file' => $byFile,
        'forward' => $graph['forward'], 'reverse' => $graph['reverse'],
    ];
}

/** Collapse source-relative dot segments.
 * @param string $path Include path spelling.
 * @return string Normalized path.
 */
function normalizePath(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '..' && $parts && end($parts) !== '..') {
            array_pop($parts);
        } elseif ($part !== '.') {
            $parts[] = $part;
        }
    }
    return implode('/', $parts);
}

/** Publish a complete snapshot by same-directory replacement.
 * @param string $path Destination file.
 * @param string $contents Complete payload.
 * @return void
 */
function publish(string $path, string $contents): void
{
    $temporary = tempnam(dirname($path), '.catalogue-');
    if ($temporary === false) {
        throw new RuntimeException('Cannot create snapshot staging file.');
    }
    try {
        if (file_put_contents($temporary, $contents) !== strlen($contents) || !rename($temporary, $path)) {
            throw new RuntimeException('Cannot publish complete snapshot.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}
