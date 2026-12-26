<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tools/symbol-catalogue/cli.php
 * Module Type: Development Tool
 * Purpose: Generate and query the local PHP symbol catalogue.
 * Responsibilities: Verify freshness, bound responses and export the offline explorer.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tools\SymbolCatalogue;

use RuntimeException;

require_once __DIR__ . '/../../scripts/cli_guard.php';
\gallery_guard_cli_entrypoint(__FILE__);
require_once __DIR__ . '/index.php';
require_once __DIR__ . '/review.php';
require_once __DIR__ . '/critical_edges.php';

/**
 * Memory ceiling for the in-process snapshot.
 * @var string
 * Units: PHP shorthand bytes. Scope: developer CLI only.
 * Consumers: index construction, serialization and queries.
 * Rationale: Hold the observed full-tree snapshot and its PHP lookup arrays.
 */
const SNAPSHOT_MEMORY = '1024M';
if (ini_get('memory_limit') === '128M') {
    ini_set('memory_limit', SNAPSHOT_MEMORY);
}

/**
 * Default page size when no result bound is given.
 * @var int
 * Units: result rows. Scope: symbol CLI queries.
 * Consumers: search, traversal and review.
 * Rationale: Return focused results in a single terminal view.
 */
const DEFAULT_LIMIT = 20;

/**
 * Cap the rows requested in one CLI query.
 * @var int
 * Units: result rows. Scope: symbol CLI queries.
 * Consumers: result-bound validation.
 * Rationale: Keep explicitly expanded queries finite.
 */
const MAX_LIMIT = 1000;

/**
 * Cap graph traversal distance requested through the CLI.
 * @var int
 * Units: reference edges. Scope: symbol CLI graph queries.
 * Consumers: depth validation.
 * Rationale: Bound the work of long traversals.
 */
const MAX_DEPTH = 100;

/**
 * Default distance for root paths and change impact.
 * @var int
 * Units: reference edges. Scope: symbol CLI graph queries.
 * Consumers: paths and impact.
 * Rationale: Expose short multi-hop chains without expanding the full graph.
 */
const DEFAULT_TRANSITIVE_DEPTH = 8;

/**
 * Number of reference records in one independently decoded explorer block.
 * @var int
 * Units: reference records. Scope: standalone HTML export.
 * Consumers: HTML serializer and on-demand browser reference reader.
 * Rationale: Limit the parse cost for small queries without creating one element per edge.
 */
const HTML_EDGE_BLOCK = 512;

/**
 * Render one offline explorer snapshot from the current authoritative index.
 * @param array<string,mixed> $index Fresh on-disk index.
 * @return string Complete HTML with inert JSON data blocks.
 */
function explorer(array $index): string
{
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $blocks = [];
    foreach (array_chunk($index['references'], HTML_EDGE_BLOCK) as $block => $references) {
        $blocks[] = '<script id="edge-block-' . $block . '" type="application/json">'
            . json($references, $flags) . '</script>';
    }
    unset($index['references']);
    $index['edge_block_size'] = HTML_EDGE_BLOCK;
    $template = (string) file_get_contents(__DIR__ . '/explorer.html');
    return strtr($template, [
        '<!-- SNAPSHOT -->' => json($index, $flags),
        '<!-- REFERENCE BLOCKS -->' => implode("\n", $blocks),
    ]);
}

/** Thin symbol summary for lists and ambiguous results.
 * @param array<string,mixed> $record Symbol record.
 * @return array<string,mixed> Compact occurrence description.
 */
function summary(array $record): array
{
    return array_intersect_key($record, array_fill_keys(
        ['id', 'name', 'kind', 'namespace', 'path', 'line', 'contexts', 'source_contexts', 'runtime_contexts', 'incoming_executable', 'reachability', 'uncertain', 'has_unresolved'],
        true
    ));
}

/** Return exact occurrences, preferring qualified spelling and stable IDs.
 * @param array<string,array<string,mixed>> $symbols Symbol map.
 * @param string $name Exact identity or spelling.
 * @return list<array<string,mixed>> Matching declarations.
 */
function lookup(array $symbols, string $name): array
{
    if (isset($symbols[$name])) {
        return [$symbols[$name]];
    }
    $explicit = str_starts_with($name, '\\') || str_contains($name, '\\') || str_contains($name, '::');
    $name = ltrim($name, '\\');
    $qualified = $short = [];
    foreach ($symbols as $record) {
        $spelling = $record['name'];
        $compare = $record['kind'] === 'constant' ? 'strcmp' : 'strcasecmp';
        if ($compare($spelling, $name) === 0) {
            $qualified[] = $record;
        }
        $parts = explode('\\', str_replace('::', '\\', $spelling));
        if ($compare(end($parts), $name) === 0) {
            $short[] = $record;
        }
    }
    return $explicit ? $qualified : ($short ?: $qualified);
}

/** Match symbol-scope options before limiting or grouping a result.
 * @param array<string,mixed> $record Indexed declaration.
 * @param array<string,mixed> $index Canonical snapshot with reference adjacency.
 * @param array<string,string|list<string>> $options Parsed query options.
 * @param string $subject Case-insensitive declaration search text.
 * @return bool Whether the declaration matches all supplied options.
 */
function matchesScope(array $record, array $index, array $options, string $subject = ''): bool
{
    $runtime = $options['runtime-context'] ?? null;
    $reach = $options['reachability'] ?? null;
    $incoming = $options['incoming'] ?? null;
    if (($subject !== '' && !str_contains(strtolower(implode(' ', [
        $record['name'], $record['kind'], $record['namespace'], $record['path'],
    ])), strtolower($subject)))
        || (isset($options['context']) && !in_array($options['context'], $record['contexts'], true))
        || (isset($options['source-context']) && !in_array($options['source-context'], $record['source_contexts'], true))
        || ($runtime === 'test-only' && $record['runtime_contexts'] !== ['test'])
        || ($runtime !== null && $runtime !== 'test-only' && !in_array($runtime, $record['runtime_contexts'], true))
        || (isset($options['kind']) && $options['kind'] !== $record['kind'])
        || (isset($options['namespace']) && !str_contains(strtolower($record['namespace']), strtolower($options['namespace'])))
        || (isset($options['path']) && !str_contains($record['path'], $options['path']))
        || (isset($options['unresolved']) && !$record['has_unresolved'])
        || ($reach !== null && ($reach === 'uncertain' ? !$record['uncertain'] : $reach !== $record['reachability']))
        || ($incoming !== null && ($incoming === 'none') !== ($record['incoming_executable'] === 0))) {
        return false;
    }
    if (isset($options['reference-context'])) {
        foreach ($index['reverse'][$record['id']] ?? [] as $offset) {
            $edge = $index['references'][$offset];
            if (execution($edge) && in_array($options['reference-context'], $edge['contexts'], true)) {
                return true;
            }
        }
        return false;
    }
    return true;
}

/** Explain snapshot and symbol-local uncertainty with bounded source evidence.
 * @param array<string,mixed> $index Canonical snapshot.
 * @param array<string,mixed> $record Selected declaration.
 * @param int $limit Maximum returned local unresolved references.
 * @return array<string,mixed> Global causes, local counts and reference sample.
 */
function uncertaintyEvidence(array $index, array $record, int $limit): array
{
    $local = [];
    $total = 0;
    foreach ($index['forward'][$record['id']] ?? [] as $offset) {
        $edge = $index['references'][$offset];
        if ($edge['status'] === 'unresolved') {
            $total++;
            if (count($local) < $limit) {
                $local[] = $edge;
            }
        }
    }
    return [
        'applies_to_missing_production_path' => $record['uncertain'],
        ...$index['coverage']['uncertainty'],
        'root_gaps' => $index['coverage']['root_gaps'],
        'local_unresolved_count' => $total,
        'local_unresolved' => $local,
    ];
}

/** Execute a query with explicit staleness and ambiguity responses.
 * @param string $root Checkout directory.
 * @param string $command Query verb.
 * @param string $subject Symbol spelling, search text or path.
 * @param array<string,string|list<string>> $options Parsed options.
 * @return array{int,array<string,mixed>} Exit status and response data.
 */
function query(string $root, string $command, string $subject, array $options): array
{
    $cache = $root . '/' . CACHE;
    $path = $cache . '/index.json';
    $snapshot = inputs($root);
    $depth = boundedOption($options, 'depth', in_array($command, ['callers', 'callees', 'references'], true) ? 1 : DEFAULT_TRANSITIVE_DEPTH, MAX_DEPTH);
    $limit = boundedOption($options, 'limit', DEFAULT_LIMIT, MAX_LIMIT);
    $context = $options['context'] ?? null;
    $refresh = 'php -d memory_limit=2G tools/symbol-catalogue/cli.php generate';
    $referenceContext = $options['reference-context'] ?? $context;
    if (isset($options['incoming']) && !in_array($options['incoming'], ['none', 'known'], true)) {
        throw new \InvalidArgumentException('Use --incoming=none or --incoming=known.');
    }
    $groupMode = $options['group-by'] ?? null;
    $componentMode = $command === 'review' && $groupMode === 'component';
    if ($groupMode !== null && !in_array($groupMode, ['directory', 'file'], true) && !$componentMode) {
        throw new \InvalidArgumentException('Use --group-by=directory or --group-by=file, or --group-by=component with review.');
    }
    if (isset($options['contracts']) && !$componentMode) {
        throw new \InvalidArgumentException('Use --contracts with review --group-by=component.');
    }
    if (isset($options['contract-lines']) && !isset($options['contracts'])) {
        throw new \InvalidArgumentException('Use --contract-lines with --contracts.');
    }
    if (isset($options['component-id']) && !$componentMode) {
        throw new \InvalidArgumentException('Use --component-id with review --group-by=component.');
    }
    if (isset($options['unresolved-details']) && !$componentMode) {
        throw new \InvalidArgumentException('Use --unresolved-details with review --group-by=component.');
    }
    if (isset($options['provenance']) && $command !== 'critical-edges') {
        throw new \InvalidArgumentException('Use --provenance with critical-edges.');
    }
    if ($command === 'critical-edges' && ($subject !== '' || array_diff_key($options, ['limit' => true, 'provenance' => true]))) {
        throw new \InvalidArgumentException('Use critical-edges with --limit and --provenance.');
    }
    if (isset($options['provenance']) && !in_array($options['provenance'], [
        ...DIRECT_EXECUTION_ORIGINS, 'native_property', 'native_return', 'callback_argument',
        'reviewed_owner', 'registry_projection',
    ], true)) {
        throw new \InvalidArgumentException('Unknown execution evidence provenance.');
    }
    if ($command === 'generate') {
        $index = build($root, $snapshot);
        if (!$index['coverage']['complete']) {
            return [5, ['status' => 'incomplete', 'revision' => $index['revision'], 'coverage' => $index['coverage']]];
        }
        if ($snapshot !== inputs($root)) {
            return [5, ['status' => 'inputs_changed', 'rebuild' => $refresh]];
        }
        publish($path, json($index) . "\n");
        return [0, ['status' => 'generated', 'revision' => $index['revision'], 'coverage' => $index['coverage'], 'bytes' => filesize($path)]];
    }
    if (!is_file($path)) {
        return [4, ['status' => 'missing', 'rebuild' => $refresh]];
    }
    try {
        $index = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return [4, ['status' => 'invalid_snapshot', 'rebuild' => $refresh]];
    }
    unset($snapshot['files']);
    if (!is_array($index) || !isset($index['symbols'], $index['references'], $index['roots'], $index['by_file'],
        $index['components'], $index['forward'], $index['reverse']) || ($index['revision'] ?? null) !== $snapshot || ($index['schema_version'] ?? null) !== SCHEMA_VERSION
        || ($index['analyzer_version'] ?? null) !== ANALYZER_VERSION || !($index['coverage']['complete'] ?? false)) {
        return [4, ['status' => 'stale_or_incomplete', 'rebuild' => $refresh]];
    }
    $rows = [];
    $truncated = false;
    $ids = [];
    if ($command === 'status') {
        return [0, ['status' => 'fresh', 'revision' => $index['revision'], 'coverage' => $index['coverage'], 'limitations' => $index['limitations']]];
    }
    if ($command === 'html') {
        publish($cache . '/explorer.html', explorer($index));
        return [0, ['status' => 'generated', 'path' => CACHE . '/explorer.html']];
    }
    if (in_array($command, ['symbol', 'callers', 'callees', 'references', 'paths', 'impact'], true)) {
        if ($subject === '') {
            return [2, ['status' => 'missing_symbol']];
        }
        $matches = lookup($index['symbols'], $subject);
        if (count($matches) !== 1) {
            return [$matches ? 3 : 1, [
                'status' => $matches ? 'ambiguous' : 'not_found',
                'rows' => array_map(__NAMESPACE__ . '\\summary', array_slice($matches, 0, $limit)),
                'truncated' => count($matches) > $limit,
            ]];
        }
        if ($command === 'symbol') {
            return [0, ['status' => 'ok', 'rows' => $matches, 'truncated' => false, 'uncertainty' => uncertaintyEvidence($index, $matches[0], $limit)]];
        }
        $ids = [$matches[0]['id']];
    } elseif ($command === 'impact-file') {
        $ids = $index['by_file'][normalizePath(str_replace('\\', '/', $subject))] ?? [];
        if (!$ids) {
            return [1, ['status' => 'not_found']];
        }
    }
    if ($ids) {
        $direction = in_array($command, ['callees', 'references'], true) ? 'forward' : 'reverse';
        if ($command === 'paths') {
            return [0, ['status' => 'ok', ...rootPaths($index, $ids[0], $depth, $limit, $context, $options['reference-context'] ?? null),
                'reachability' => $index['symbols'][$ids[0]]['reachability'],
                'uncertainty' => uncertaintyEvidence($index, $index['symbols'][$ids[0]], $limit)]];
        }
        $result = traverse($index, $ids, $direction, $depth, $limit, in_array($command, ['callers', 'callees'], true), $referenceContext);
        foreach ($result['rows'] as &$row) {
            $row['path'] = array_map(static fn (int $offset): array => $index['references'][$offset], $row['path']);
        }
        unset($row);
        return [0, ['status' => 'ok', ...$result]];
    }
    switch ($command) {
        case 'critical-edges':
            return [0, [
                'status' => 'ok',
                ...criticalExecutionEdges($index, $limit, $options['provenance'] ?? null),
                'uncertainty' => $index['coverage']['uncertainty'],
                'root_gaps' => $index['coverage']['root_gaps'],
            ]];
        case 'search':
        case 'review':
            if ($command === 'search' && $subject === '' && !array_intersect_key($options, array_fill_keys([
                'kind', 'namespace', 'path', 'context', 'reachability', 'unresolved', 'source-context',
                'runtime-context', 'reference-context', 'incoming',
            ], true))) {
                return [2, ['status' => 'supply_search_text_or_filter']];
            }
            $groups = $eligible = [];
            $total = 0;
            foreach ($index['symbols'] as $record) {
                if (($command === 'review' && $record['reachability'] === 'production')
                    || !matchesScope($record, $index, $options, $subject)) {
                    continue;
                }
                $total++;
                if ($componentMode) {
                    $eligible[$record['id']] = true;
                } elseif ($groupMode !== null) {
                    $key = $options['group-by'] === 'file' ? $record['path'] : dirname($record['path']);
                    $groups[$key] = ($groups[$key] ?? 0) + 1;
                } elseif (count($rows) < $limit) {
                    $rows[] = summary($record);
                }
            }
            if ($componentMode) {
                $memberLimit = boundedOption($options, 'member-limit', $limit, MAX_LIMIT);
                return [0, [
                    'status' => 'ok', 'total' => $total,
                    ...componentReview(
                        $index,
                        $eligible,
                        $limit,
                        $memberLimit,
                        isset($options['contracts']) ? $root : null,
                        $options['component-id'] ?? [],
                        isset($options['contract-lines']),
                        isset($options['unresolved-details']),
                    ),
                    'uncertainty' => $index['coverage']['uncertainty'], 'root_gaps' => $index['coverage']['root_gaps'],
                ]];
            }
            if ($groupMode !== null) {
                ksort($groups, SORT_STRING);
                arsort($groups, SORT_NUMERIC);
                foreach (array_slice($groups, 0, $limit, true) as $key => $count) {
                    $rows[] = ['group' => $key, 'count' => $count];
                }
            }
            return [0, [
                'status' => 'ok', 'rows' => $rows, 'total' => $total,
                'truncated' => (isset($options['group-by']) ? count($groups) : $total) > $limit,
                'uncertainty' => $index['coverage']['uncertainty'],
                'root_gaps' => $index['coverage']['root_gaps'],
            ]];
        case 'unresolved':
            foreach ($index['references'] as $edge) {
                if ($edge['status'] === 'unresolved' && ($referenceContext === null || in_array($referenceContext, $edge['contexts'], true))
                    && ($subject === '' || str_contains($edge['path'], $subject))) {
                    $rows[] = $edge;
                    if (count($rows) > $limit) {
                        break;
                    }
                }
            }
            break;
        case 'roots':
            $rows = array_values(array_filter($index['roots'], static fn (array $root): bool =>
                ($context === null || $root['context'] === $context) && str_contains($root['evidence'], $subject)));
            break;
        case 'components':
            $group = $subject === '' ? 'disconnected' : $subject;
            if (!isset($index['components'][$group])) {
                return [2, ['status' => 'unknown_component_group']];
            }
            $memberLimit = boundedOption($options, 'member-limit', $limit, MAX_LIMIT);
            $total = 0;
            foreach ($index['components'][$group] as $members) {
                if (($group === 'disconnected' && count($members) === 1)
                    || (isset($options['orphans-only']) && $index['symbols'][$members[0]]['reachability'] === 'production')) {
                    continue;
                }
                $matching = array_values(array_filter($members, static fn (string $id): bool =>
                    matchesScope($index['symbols'][$id], $index, $options)));
                if (!$matching) {
                    continue;
                }
                $total++;
                if (count($rows) < $limit) {
                    $rows[] = [
                        'size' => count($members), 'matching_size' => count($matching),
                        'members' => array_slice($matching, 0, $memberLimit),
                        'truncated' => count($matching) > $memberLimit,
                    ];
                }
            }
            return [0, ['status' => 'ok', 'rows' => $rows, 'total' => $total, 'truncated' => $total > $limit]];
        default:
            return [2, ['status' => 'unknown_command']];
    }
    $truncated = count($rows) > $limit;
    return [0, ['status' => 'ok', 'rows' => array_slice($rows, 0, $limit), 'truncated' => $truncated]];
}

/** Find one bounded shortest resolved execution path per matching known root.
 * @param array<string,mixed> $index Loaded current index.
 * @param string $id Destination occurrence.
 * @param int $depth Maximum edge distance.
 * @param int $limit Maximum returned roots.
 * @param string|null $context Root context filter.
 * @param string|null $referenceContext Context required on each traversed edge.
 * @return array{rows:list<array<string,mixed>>,truncated:bool} Matched roots and source-backed paths.
 */
function rootPaths(array $index, string $id, int $depth, int $limit, ?string $context, ?string $referenceContext = null): array
{
    $queue = new \SplQueue();
    $queue->enqueue([$id, 0]);
    $next = [$id => null];
    $truncated = false;
    while (!$queue->isEmpty()) {
        [$current, $level] = $queue->dequeue();
        foreach ($index['reverse'][$current] ?? [] as $offset) {
            $edge = $index['references'][$offset];
            $caller = $edge['caller'];
            if (!execution($edge) || array_key_exists($caller, $next)
                || ($referenceContext !== null && !in_array($referenceContext, $edge['contexts'], true))) {
                continue;
            }
            if ($level >= $depth) {
                $truncated = true;
                continue;
            }
            $next[$caller] = $offset;
            $queue->enqueue([$caller, $level + 1]);
        }
    }
    $rows = [];
    foreach ($index['roots'] as $root) {
        $current = $root['id'];
        if (!array_key_exists($current, $next) || ($context !== null && $root['context'] !== $context)) {
            continue;
        }
        if (count($rows) >= $limit) {
            return ['rows' => $rows, 'truncated' => true];
        }
        $path = [];
        while ($next[$current] !== null) {
            $edge = $index['references'][$next[$current]];
            $path[] = $edge;
            $current = $edge['target'];
        }
        $rows[] = ['root' => $root, 'path' => $path];
    }
    return compact('rows', 'truncated');
}

/** Validate a positive integer option.
 * @param array<string,string> $options Parsed options.
 * @param string $name Option key.
 * @param int $default Value when omitted.
 * @param int $maximum Inclusive upper bound.
 * @return int Valid bound.
 */
function boundedOption(array $options, string $name, int $default, int $maximum): int
{
    $value = filter_var($options[$name] ?? $default, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
    if ($value === false) {
        throw new \InvalidArgumentException('Invalid --' . $name . ' (expected 1–' . $maximum . ').');
    }
    return $value;
}

/** Print the machine response or a concise readable overview.
 * @param array<string,mixed> $result Structured response.
 * @param bool $machine Output JSON envelope.
 * @return void
 */
function output(array $result, bool $machine): void
{
    if ($machine) {
        echo json($result), "\n";
        return;
    }
    $rows = $result['rows'] ?? [];
    unset($result['rows']);
    foreach ($result as $key => $value) {
        if (is_array($value)) {
            echo $key, ' ', json($value), "\n";
        } elseif ($key !== 'truncated' || $value) {
            echo $key, ' ', is_bool($value) ? ($value ? 'yes' : 'no') : $value, "\n";
        }
    }
    foreach ($rows as $row) {
        if (isset($row['name'])) {
            echo $row['kind'], ' ', $row['name'], '  ', $row['path'], ':', $row['line'], '  ', $row['reachability'],
                $row['uncertain'] ? ' (uncertain)' : '', ' · incoming ', $row['incoming_executable'], "\n", $row['id'], "\n";
            if (array_key_exists('signature', $row)) {
                echo $row['signature'] ?? '', "\n", $row['phpdoc'] ?? '', "\n";
            }
        } elseif (isset($row['affected_records'])) {
            echo $row['affected_records'], ' reached records · ', $row['site_count'], ' sites · ',
                implode(', ', $row['provenance']), ' · ', $row['target'], "\n";
            foreach ($row['examples'] as $example) {
                echo '  ', is_array($example) ? json($example) : $example, "\n";
            }
        } elseif (isset($row['edge'])) {
            $edge = $row['edge'];
            echo $edge['path'], ':', $edge['line'], '  ', $edge['kind'], '/', $edge['status'], '  ',
                $row['id'] ?? ($edge['evidence'] ?? implode(', ', $edge['names'])), "\n";
        } elseif (isset($row['root'])) {
            echo $row['root']['context'], ' ', $row['root']['evidence'], "\n";
            foreach ($row['path'] as $edge) {
                echo '  ', $edge['path'], ':', $edge['line'], '  → ', $edge['target'],
                    isset($edge['evidence']) ? ' · ' . $edge['evidence'] : '', "\n";
            }
        } elseif (isset($row['incoming_other'])) {
            echo $row['size'], ' symbols · ', $row['incoming_executable'], ' executable incoming · ',
                $row['incoming_other'], ' other incoming · ', $row['ambiguous_incoming'], ' ambiguous incoming · ',
                $row['owned_unresolved'], ' owned unresolved', $row['truncated'] ? ' (members truncated)' : '', "\n";
            foreach ($row['members'] as $id) {
                echo '  ', $id, "\n";
            }
            if (isset($row['owned_unresolved_details'])) {
                $details = $row['owned_unresolved_details'];
                echo '  owned unresolved executable: ', $details['executable'], "\n";
                foreach ($details['examples'] as $site) {
                    echo '  unresolved site: ', $site['path'], ':', $site['line'], ' ',
                        $site['kind'], '/', $site['reason'], "\n";
                }
            }
            foreach ($row['contract_matches'] ?? [] as $match) {
                echo '  contract hint (', $match['kind'], '): ', $match['path'];
                if (!empty($match['lines'])) {
                    echo ':', implode(',', $match['lines']);
                }
                echo "\n";
            }
        } elseif (isset($row['members'])) {
            echo $row['size'], ' symbols · ', $row['matching_size'], ' matching', $row['truncated'] ? ' (truncated)' : '', "\n";
            foreach ($row['members'] as $id) {
                echo '  ', $id, "\n";
            }
        } elseif (isset($row['kind'], $row['status'])) {
            echo $row['path'], ':', $row['line'], '  ', $row['kind'], '/', $row['status'], '  ',
                $row['reason'], '  ', $row['evidence'] ?? implode(', ', $row['names']), "\n";
        } else {
            echo json($row), "\n";
        }
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

$args = array_slice($argv, 1);
$command = array_shift($args) ?? 'help';
if (in_array($command, ['--help', '-h', 'help'], true)) {
    echo <<<'HELP'
Usage: php -d memory_limit=2G tools/symbol-catalogue/cli.php COMMAND [SUBJECT] [OPTIONS]

  generate | status | html
  symbol NAME | search TEXT
  callers NAME | callees NAME | references NAME | paths NAME | impact NAME | impact-file FILE
  roots [TEXT] | unresolved [PATH] | review [TEXT] | components [cycles|disconnected]
  critical-edges [--provenance=ORIGIN]

Options: --json --depth=N --limit=N --context=CONTEXT --kind=KIND
         --namespace=TEXT --path=TEXT --reachability=STATE --unresolved
         --source-context=CONTEXT --runtime-context=CONTEXT|test-only
         --reference-context=CONTEXT --incoming=none|known
         --group-by=directory|file|component --member-limit=N --orphans-only
         --contracts [--contract-lines] --component-id=ID (grouped component review, ID repeatable)
         --unresolved-details (grouped component review)
Exit: 0 success, 1 no exact match, 2 usage, 3 ambiguity, 4 missing/stale, 5 analysis or I/O error.

HELP;
    exit(0);
}
$options = [];
$subject = '';
$machine = in_array('--json', $args, true);
try {
    foreach ($args as $argument) {
        if ($argument === '--json') {
            continue;
        }
        if (in_array($argument, ['--unresolved', '--orphans-only', '--contracts', '--contract-lines', '--unresolved-details'], true)) {
            $options[substr($argument, 2)] = 'yes';
            continue;
        }
        if (str_starts_with($argument, '--component-id=')) {
            $options['component-id'][] = substr($argument, strlen('--component-id='));
            continue;
        }
        if (preg_match('/^--(depth|limit|context|kind|namespace|path|reachability|source-context|runtime-context|reference-context|incoming|group-by|member-limit|provenance)=(.+)$/D', $argument, $parts)) {
            $options[$parts[1]] = $parts[2];
        } elseif ($subject === '' && !str_starts_with($argument, '--')) {
            $subject = $argument;
        } else {
            throw new \InvalidArgumentException('Unexpected argument: ' . $argument);
        }
    }
    [$status, $response] = query(dirname(__DIR__, 2), $command, $subject, $options);
} catch (\InvalidArgumentException $exception) {
    $status = 2;
    $response = ['status' => 'invalid_argument', 'message' => $exception->getMessage()];
} catch (\Throwable $exception) {
    $status = 5;
    $response = ['status' => 'error', 'message' => $exception->getMessage()];
}
output($response, $machine);
exit($status);
