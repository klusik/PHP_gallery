<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tools/symbol-catalogue/graph.php
 * Module Type: Development Tool
 * Purpose: Analyze bounded symbol dependencies and root reachability.
 * Responsibilities: Build adjacency, classify contexts and identify disconnected groups and cycles.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tools\SymbolCatalogue;

use SplQueue;

/**
 * Bound the representative production unresolved references in snapshot coverage.
 * @var int
 * Units: references. Scope: graph coverage metadata.
 * Consumers: CLI and offline Explorer.
 * Rationale: Display concrete global uncertainty evidence without dumping all unresolved sites.
 */
const UNCERTAINTY_SITE_LIMIT = 4;

/** Decide whether an edge contributes possible execution.
 * @param array<string,mixed> $edge Reference record.
 * @return bool Whether a resolved edge can lead to executable code.
 */
function execution(array $edge): bool
{
    return in_array($edge['kind'], ['executable_call', 'include', 'callable_registration'], true);
}

/** Visit an adjacency graph without revisiting vertices.
 * @param list<string> $starts Seed occurrences.
 * @param array<string,array<string,true>> $adjacency Execution adjacency.
 * @return array<string,true> Reached occurrences.
 */
function reachable(array $starts, array $adjacency): array
{
    $seen = [];
    $queue = new SplQueue();
    foreach ($starts as $start) {
        $queue->enqueue($start);
    }
    while (!$queue->isEmpty()) {
        $id = $queue->dequeue();
        if (isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        foreach ($adjacency[$id] ?? [] as $target => $_) {
            if (!isset($seen[$target])) {
                $queue->enqueue($target);
            }
        }
    }
    return $seen;
}

/** Find strongly connected execution components with two depth-first passes.
 * @param list<string> $ids Symbol occurrence identities.
 * @param array<string,array<string,true>> $forward Execution edges.
 * @param array<string,array<string,true>> $reverse Reversed execution edges.
 * @return list<list<string>> Cyclic components, including recursive singletons.
 */
function cycles(array $ids, array $forward, array $reverse): array
{
    $seen = [];
    $finished = [];
    $visit = static function (string $id) use (&$visit, &$seen, &$finished, $forward): void {
        if (isset($seen[$id])) {
            return;
        }
        $seen[$id] = true;
        foreach ($forward[$id] ?? [] as $target => $_) {
            $visit($target);
        }
        $finished[] = $id;
    };
    foreach ($ids as $id) {
        $visit($id);
    }
    $seen = [];
    $members = [];
    $collect = static function (string $id) use (&$collect, &$seen, &$members, $reverse): void {
        if (isset($seen[$id])) {
            return;
        }
        $seen[$id] = true;
        $members[] = $id;
        foreach ($reverse[$id] ?? [] as $target => $_) {
            $collect($target);
        }
    };
    $result = [];
    foreach (array_reverse($finished) as $id) {
        $members = [];
        $collect($id);
        if (count($members) > 1 || ($members && isset($forward[$id][$id]))) {
            sort($members, SORT_STRING);
            $result[] = $members;
        }
    }
    return $result;
}

/** Classify execution evidence and create query adjacency.
 * @param array<string,array<string,mixed>> $symbols Symbol occurrences.
 * @param list<array<string,mixed>> $edges Reference records.
 * @param list<array<string,string>> $roots Known entry points.
 * @param bool $incomplete Whether parse or root gaps are known.
 * @return array<string,mixed> Classification, components and reference adjacency.
 */
function classify(array $symbols, array $edges, array $roots, bool $incomplete): array
{
    $forward = $reverse = $calls = $calledBy = $runtimeUnresolved = $incoming = [];
    foreach ($edges as $offset => $edge) {
        $caller = $edge['caller'];
        $target = $edge['target'];
        $forward[$caller][] = $offset;
        if ($target !== null) {
            $reverse[$target][] = $offset;
            if (execution($edge)) {
                $incoming[$target] = ($incoming[$target] ?? 0) + 1;
                $calls[$caller][$target] = true;
                $calledBy[$target][$caller] = true;
            }
        } elseif ($edge['status'] === 'unresolved' && execution($edge)) {
            $runtimeUnresolved[$caller][] = $offset;
        }
    }
    $starts = [];
    foreach ($roots as $root) {
        $starts[$root['context']][] = $root['id'];
    }
    ksort($starts, SORT_STRING);
    $fromContext = [];
    foreach ($starts as $context => $ids) {
        $fromContext[$context] = reachable($ids, $calls);
    }
    $production = $fromContext['production'] ?? [];
    $uncertain = $incomplete || $production === [] || (bool) array_intersect_key($runtimeUnresolved, $production);
    $productionUnresolved = array_intersect_key($runtimeUnresolved, $production);
    $sites = [];
    foreach ($productionUnresolved as $offsets) {
        $site = $edges[$offsets[0]];
        $sites[] = array_intersect_key($site, array_flip(['path', 'line', 'reason', 'evidence']));
        if (count($sites) >= UNCERTAINTY_SITE_LIMIT) {
            break;
        }
    }
    $uncertainty = [
        'root_coverage_incomplete' => $incomplete || $production === [],
        'production_unresolved_executable' => array_sum(array_map('count', $productionUnresolved)),
        'external_consumers_unknown' => true,
        'production_unresolved_examples' => $sites,
    ];
    $classification = [];
    foreach ($symbols as $id => $symbol) {
        $runtime = [];
        foreach ($fromContext as $context => $reached) {
            if (isset($reached[$id])) {
                $runtime[] = $context;
            }
        }
        $classification[$id] = [
            'incoming_executable' => $incoming[$id] ?? 0,
            'runtime_contexts' => $runtime,
            'contexts' => array_values(array_unique([...$symbol['source_contexts'], ...$runtime])),
            'reachability' => isset($production[$id]) ? 'production' : ($runtime ? 'non_production_only' : 'no_production_path'),
            'uncertain' => !isset($production[$id]) && $uncertain,
            'has_unresolved' => (bool) array_filter($forward[$id] ?? [], static fn (int $offset): bool => $edges[$offset]['status'] === 'unresolved'),
        ];
    }
    $components = ['cycles' => cycles(array_keys($symbols), $calls, $calledBy), 'disconnected' => []];
    $undirected = [];
    foreach ($calls as $caller => $targets) {
        if (isset($production[$caller])) {
            continue;
        }
        foreach ($targets as $target => $_) {
            if (!isset($production[$target])) {
                $undirected[$caller][$target] = true;
                $undirected[$target][$caller] = true;
            }
        }
    }
    $visited = [];
    foreach ($symbols as $id => $symbol) {
        if (!isset($visited[$id]) && !isset($production[$id])) {
            $group = reachable([$id], $undirected);
            $visited += $group;
            $members = array_keys($group);
            sort($members, SORT_STRING);
            $components['disconnected'][] = $members;
        }
    }
    return compact('classification', 'components', 'forward', 'reverse', 'uncertainty');
}

/** Traverse with one shortest path per occurrence and explicit expansion limits.
 * @param array<string,mixed> $index Loaded current index.
 * @param list<string> $seeds Origin occurrences.
 * @param string $direction Forward or reverse.
 * @param int $depth Maximum edge distance.
 * @param int $limit Maximum returned rows.
 * @param bool $callsOnly Require possible execution.
 * @param string|null $context Restrict references to this source or runtime context.
 * @return array{rows:list<array<string,mixed>>,truncated:bool} Bounded traversal.
 */
function traverse(array $index, array $seeds, string $direction, int $depth, int $limit, bool $callsOnly, ?string $context): array
{
    $seen = array_fill_keys($seeds, true);
    $queue = new SplQueue();
    foreach ($seeds as $seed) {
        $queue->enqueue([$seed, [], 0]);
    }
    $rows = [];
    $truncated = false;
    while (!$queue->isEmpty()) {
        [$id, $path, $level] = $queue->dequeue();
        foreach ($index[$direction][$id] ?? [] as $offset) {
            $edge = $index['references'][$offset];
            if (($callsOnly && !execution($edge)) || ($context !== null && !in_array($context, $edge['contexts'], true))) {
                continue;
            }
            $target = $direction === 'forward' ? $edge['target'] : $edge['caller'];
            if ($level >= $depth) {
                $truncated = $truncated || ($target !== null && !isset($seen[$target]));
                continue;
            }
            if (count($rows) >= $limit) {
                return ['rows' => $rows, 'truncated' => true];
            }
            $nextPath = [...$path, $offset];
            $rows[] = ['edge' => $edge, 'id' => $target, 'depth' => $level + 1, 'path' => $nextPath, 'already_seen' => $target !== null && isset($seen[$target])];
            if ($target !== null && !isset($seen[$target])) {
                $seen[$target] = true;
                $queue->enqueue([$target, $nextPath, $level + 1]);
            }
        }
    }
    return compact('rows', 'truncated');
}
