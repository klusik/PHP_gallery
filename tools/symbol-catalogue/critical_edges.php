<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tools/symbol-catalogue/critical_edges.php
 * Module Type: Development Tool
 * Purpose: Explain production reachability through critical execution edges.
 * Responsibilities: Project the resolved graph and bound counterfactual evidence.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tools\SymbolCatalogue;

/**
 * Identify directly recorded roots and resolved execution reference origins.
 *
 * @var list<string> Existing root and reference origins exposed by critical-edge review.
 * Units: provenance labels.
 * Scope: developer-only production graph queries.
 * Consumers: CLI filter validation and evidence ranking.
 * Rationale: Derived links warrant an earlier look, without treating provenance as validity.
 */
const DIRECT_EXECUTION_ORIGINS = ['root', 'executable_call', 'include', 'callable_registration'];

/**
 * Classify the source of a resolved reference from existing index evidence.
 *
 * @param array<string,mixed> $edge Indexed execution reference.
 * @return string Provenance label, independent of confidence or reachability.
 */
function executionOrigin(array $edge): string
{
    $evidence = $edge['evidence'] ?? '';
    return match (true) {
        isset($edge['receiver_return']) => 'native_return',
        isset($edge['receiver_property']) => 'native_property',
        isset($edge['invocation']) => 'callback_argument',
        str_starts_with($evidence, 'Reviewed owner:') => 'reviewed_owner',
        str_starts_with($evidence, 'Maintenance Center registry ') => 'registry_projection',
        default => $edge['kind'],
    };
}

/**
 * Find the immediate dominators of a graph reachable from one entry.
 *
 * @param array<string,array<string,mixed>> $forward Successor pairs keyed by caller and target.
 * @param array<string,array<string,true>> $reverse Predecessor pairs keyed by target and caller.
 * @param string $entry Unique virtual entry used to connect all roots.
 * @return array<string,string> Immediate dominator for each reachable vertex, with entry mapped to itself.
 */
function immediateDominators(array $forward, array $reverse, string $entry): array
{
    $seen = [];
    $finished = [];
    $visit = static function (string $vertex) use (&$visit, &$seen, &$finished, $forward): void {
        if (isset($seen[$vertex])) {
            return;
        }
        $seen[$vertex] = true;
        foreach ($forward[$vertex] ?? [] as $target => $_) {
            $visit($target);
        }
        $finished[] = $vertex;
    };
    $visit($entry);
    $order = array_reverse($finished);
    $rank = array_flip($order);
    $dominators = [$entry => $entry];
    do {
        $changed = false;
        foreach (array_slice($order, 1) as $vertex) {
            $parent = null;
            foreach ($reverse[$vertex] as $caller => $_) {
                if (!isset($dominators[$caller])) {
                    continue;
                }
                if ($parent === null) {
                    $parent = $caller;
                    continue;
                }
                while ($parent !== $caller) {
                    if ($rank[$parent] > $rank[$caller]) {
                        $parent = $dominators[$parent];
                    } else {
                        $caller = $dominators[$caller];
                    }
                }
            }
            if ($parent !== null && ($dominators[$vertex] ?? null) !== $parent) {
                $dominators[$vertex] = $parent;
                $changed = true;
            }
        }
    } while ($changed);
    return $dominators;
}

/**
 * Rank endpoint pairs whose removal would disconnect part of the production graph.
 *
 * The projection never reclassifies a symbol. A pair with more than one site
 * models removal of every site, and duplicate root declarations act together.
 *
 * @param array<string,mixed> $index Fresh canonical snapshot.
 * @param int $limit Maximum rows displayed.
 * @param string|null $origin Optional provenance to retain in the output.
 * @return array<string,mixed> Selected critical pairs and unbounded counts.
 */
function criticalExecutionEdges(array $index, int $limit, ?string $origin): array
{
    $entry = '';
    $production = array_filter($index['symbols'], static fn (array $symbol): bool =>
        $symbol['reachability'] === 'production');
    $roots = $forward = $reverse = [];
    foreach ($index['roots'] as $root) {
        if ($root['context'] === 'production') {
            $id = $root['id'];
            $roots[$id][] = $root['evidence'];
            $forward[$entry][$id] = [];
            $reverse[$id][$entry] = true;
        }
    }
    foreach ($index['references'] as $offset => $edge) {
        $caller = $edge['caller'];
        $target = $edge['target'];
        if ($target !== null && isset($production[$caller], $production[$target]) && execution($edge)) {
            $forward[$caller][$target][] = $offset;
            $reverse[$target][$caller] = true;
        }
    }

    $dominators = immediateDominators($forward, $reverse, $entry);
    if (count($dominators) !== count($production) + 1) {
        throw new \RuntimeException('The production graph does not match the stored reachability.');
    }
    $children = $intervals = $named = [];
    foreach ($dominators as $vertex => $parent) {
        if ($vertex !== $entry) {
            $children[$parent][] = $vertex;
        }
    }
    $cursor = 0;
    $measure = static function (string $vertex) use (&$measure, &$cursor, &$intervals, &$named, $children, $production): void {
        $begin = $cursor++;
        $declarations = isset($production[$vertex])
            && in_array('production', $production[$vertex]['source_contexts'], true)
            && !in_array($production[$vertex]['kind'], ['file', 'closure'], true) ? 1 : 0;
        foreach ($children[$vertex] ?? [] as $child) {
            $measure($child);
            $declarations += $named[$child];
        }
        $intervals[$vertex] = [$begin, $cursor];
        $named[$vertex] = $declarations;
    };
    $measure($entry);

    $rows = [];
    $criticalCount = 0;
    foreach ($dominators as $target => $caller) {
        if ($target === $entry || !isset($forward[$caller][$target])) {
            continue;
        }
        [$begin, $end] = $intervals[$target];
        // An incoming edge within the target's subtree cannot independently reach it.
        foreach ($reverse[$target] as $incoming => $_) {
            $position = $intervals[$incoming][0];
            if ($incoming !== $caller && ($position < $begin || $position >= $end)) {
                continue 2;
            }
        }
        $criticalCount++;
        $offsets = $forward[$caller][$target];
        $origins = $caller === $entry ? ['root'] : array_values(array_unique(array_map(
            static fn (int $offset): string => executionOrigin($index['references'][$offset]),
            $offsets,
        )));
        if ($origin !== null && !in_array($origin, $origins, true)) {
            continue;
        }
        sort($origins, SORT_STRING);
        $rows[] = [
            'caller' => $caller === $entry ? null : $caller,
            'target' => $target,
            'affected_records' => $end - $begin,
            'affected_named_declarations' => $named[$target],
            'site_count' => $caller === $entry ? count($roots[$target]) : count($offsets),
            'provenance' => $origins,
        ];
    }
    usort($rows, static fn (array $a, array $b): int => [
        array_intersect($a['provenance'], DIRECT_EXECUTION_ORIGINS) !== [],
        -$a['affected_records'], $a['target'], $a['caller'],
    ] <=> [
        array_intersect($b['provenance'], DIRECT_EXECUTION_ORIGINS) !== [],
        -$b['affected_records'], $b['target'], $b['caller'],
    ]);
    $total = count($rows);
    $page = array_slice($rows, 0, $limit);
    foreach ($page as &$row) {
        $target = $row['target'];
        $caller = $row['caller'];
        $row['examples'] = $caller === null ? array_slice($roots[$target], 0, UNCERTAINTY_SITE_LIMIT) : array_map(
            static fn (int $offset): array => array_intersect_key(
                $index['references'][$offset], array_flip(['path', 'line', 'byte_offset', 'kind', 'evidence']),
            ),
            array_slice($forward[$caller][$target], 0, UNCERTAINTY_SITE_LIMIT),
        );
    }
    unset($row);
    return [
        'production_reached' => count($production), 'root_targets' => count($roots),
        'critical_pairs' => $criticalCount, 'total' => $total, 'rows' => $page, 'truncated' => $total > $limit,
    ];
}
