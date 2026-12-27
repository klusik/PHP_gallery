<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tools/symbol-catalogue/review.php
 * Module Type: Development Tool
 * Purpose: Prioritize groups of symbols already eligible for catalogue review.
 * Responsibilities: Project resolved calls, summarize incoming evidence and locate contract text.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tools\SymbolCatalogue;

/**
 * Group eligible declarations along resolved execution edges in either direction.
 *
 * @param array<string,mixed> $index Fresh snapshot with reference adjacency and coverage.
 * @param array<string,true> $eligible Occurrences admitted by the unchanged review filters.
 * @param int $limit Maximum group rows emitted.
 * @param int $memberLimit Maximum member IDs and contract files shown per group.
 * @param string|null $contractRoot Checkout to search for hints, or null to leave text search off.
 * @param list<string> $componentIds Exact component IDs to display, or an empty list for all groups.
 * @param bool $contractLines Include matching line numbers for displayed contract hints.
 * @param bool $unresolvedDetails Include kinds, reasons and examples for sites owned by a group.
 * @return array{rows:list<array{
 *     id:string,size:int,members:list<string>,paths:list<string>,
 *     declaration_lines:int,runtime_contexts:list<string>,incoming_executable:int,
 *     incoming_other:int,owned_unresolved:int,ambiguous_incoming:int,cycles:int,
 *     owned_unresolved_details?:array{executable:int,reasons:list<array{reason:string,count:int}>,examples:list<array<string,string|int>>},
 *     contract_files?:list<string>,contract_file_count?:int,contract_members_truncated?:bool,
 *     contract_symbol_file_count?:int,contract_matches?:list<array{path:string,kind:'symbol'|'source_path',lines?:list<int>}>,
 *     truncated:bool
 * }>,group_count:int,truncated:bool} Ranked group page and unbounded group count.
 */
function componentReview(
    array $index,
    array $eligible,
    int $limit,
    int $memberLimit,
    ?string $contractRoot,
    array $componentIds = [],
    bool $contractLines = false,
    bool $unresolvedDetails = false,
): array
{
    $forward = $reverse = $undirected = [];
    foreach ($eligible as $caller => $_) {
        foreach ($index['forward'][$caller] ?? [] as $offset) {
            $edge = $index['references'][$offset];
            $target = $edge['target'];
            if ($edge['status'] === 'resolved' && isset($eligible[$target ?? '']) && execution($edge)) {
                $forward[$caller][$target] = $reverse[$target][$caller] = true;
                $undirected[$caller][$target] = $undirected[$target][$caller] = true;
            }
        }
    }

    $groups = $groupByMember = [];
    foreach ($eligible as $id => $_) {
        if (isset($groupByMember[$id])) {
            continue;
        }
        $memberSet = reachable([$id], $undirected);
        $members = array_keys($memberSet);
        sort($members, SORT_STRING);
        $groupId = $members[0];
        $paths = $contexts = [];
        $lines = $incomingExecutable = $incomingOther = $ownedUnresolved = 0;
        foreach ($members as $member) {
            $groupByMember[$member] = $groupId;
            $symbol = $index['symbols'][$member];
            $paths[$symbol['path']] = true;
            $contexts += array_fill_keys($symbol['runtime_contexts'], true);
            $lines += $symbol['end_line'] - $symbol['line'] + 1;
            foreach ($index['reverse'][$member] ?? [] as $offset) {
                $edge = $index['references'][$offset];
                if (!isset($memberSet[$edge['caller']])) {
                    if (execution($edge)) {
                        $incomingExecutable++;
                    } else {
                        $incomingOther++;
                    }
                }
            }
            foreach ($index['forward'][$member] ?? [] as $offset) {
                if ($index['references'][$offset]['status'] === 'unresolved') {
                    $ownedUnresolved++;
                }
            }
        }
        ksort($paths, SORT_STRING);
        ksort($contexts, SORT_STRING);
        $groups[$groupId] = [
            'id' => $groupId, 'size' => count($members), 'members' => $members,
            'paths' => array_keys($paths), 'declaration_lines' => $lines, 'runtime_contexts' => array_keys($contexts),
            'incoming_executable' => $incomingExecutable, 'incoming_other' => $incomingOther,
            'owned_unresolved' => $ownedUnresolved, 'ambiguous_incoming' => 0,
            'cycles' => count(cycles($members, $forward, $reverse)),
        ];
    }
    foreach ($index['references'] as $edge) {
        if ($edge['status'] !== 'unresolved') {
            continue;
        }
        $possibleGroups = [];
        foreach ($edge['candidates'] as $candidate) {
            $groupId = $groupByMember[$candidate] ?? null;
            if ($groupId !== null && $groupId !== ($groupByMember[$edge['caller']] ?? null)) {
                $possibleGroups[$groupId] = true;
            }
        }
        foreach ($possibleGroups as $groupId => $_) {
            $groups[$groupId]['ambiguous_incoming']++;
        }
    }
    if ($componentIds !== []) {
        $selection = array_fill_keys($componentIds, true);
        $groups = array_intersect_key($groups, $selection);
        if (count($groups) !== count($selection)) {
            throw new \InvalidArgumentException('Unknown component ID. Use IDs from grouped review with the same snapshot and filters.');
        }
    }
    usort($groups, static fn (array $a, array $b): int => [
        $a['incoming_executable'], $a['ambiguous_incoming'], $a['incoming_other'],
        $a['size'] === 1, count($a['paths']), $a['size'], $a['id'],
    ] <=> [
        $b['incoming_executable'], $b['ambiguous_incoming'], $b['incoming_other'],
        $b['size'] === 1, count($b['paths']), $b['size'], $b['id'],
    ]);

    $rows = array_slice($groups, 0, $limit);
    foreach ($rows as &$row) {
        if ($unresolvedDetails) {
            $row['owned_unresolved_details'] = reviewOwnedUnresolved($index, $row['members']);
        }
        if ($contractRoot !== null) {
            $probedMembers = array_slice($row['members'], 0, min($memberLimit, DEFAULT_LIMIT));
            $hints = reviewContractFiles($contractRoot, $index['symbols'], $probedMembers);
            $symbolFiles = array_keys($hints['symbol_files']);
            $prioritized = [...$symbolFiles, ...array_diff($hints['files'], $symbolFiles)];
            $row['contract_files'] = array_slice($hints['files'], 0, $memberLimit);
            $row['contract_file_count'] = count($hints['files']);
            $row['contract_symbol_file_count'] = count($symbolFiles);
            $row['contract_matches'] = array_map(
                static fn (string $path): array => [
                    'path' => $path,
                    'kind' => isset($hints['symbol_files'][$path]) ? 'symbol' : 'source_path',
                ],
                array_slice($prioritized, 0, $memberLimit),
            );
            if ($contractLines) {
                $filesByKind = ['symbol' => [], 'source_path' => []];
                foreach ($row['contract_matches'] as $match) {
                    $filesByKind[$match['kind']][] = $match['path'];
                }
                $locations = contractPatternLines($contractRoot, $hints['names'], $filesByKind['symbol'])
                    + contractPatternLines($contractRoot, $hints['paths'], $filesByKind['source_path']);
                foreach ($row['contract_matches'] as &$match) {
                    $match['lines'] = $locations[$match['path']] ?? [];
                }
                unset($match);
            }
            $row['contract_members_truncated'] = count($probedMembers) < $row['size'];
        }
        $row['members'] = array_slice($row['members'], 0, $memberLimit);
        $row['truncated'] = $row['size'] > $memberLimit;
    }
    unset($row);
    return ['rows' => $rows, 'group_count' => count($groups), 'truncated' => count($groups) > $limit];
}

/**
 * Explain unresolved sites owned by the displayed group.
 * @param array<string,mixed> $index Fresh snapshot and forward adjacency.
 * @param list<string> $members Complete occurrence IDs for this group.
 * @return array{executable:int,reasons:list<array{reason:string,count:int}>,examples:list<array<string,string|int>>}
 *     Executable subtotal, reason counts, and up to three examples with executable sites first.
 */
function reviewOwnedUnresolved(array $index, array $members): array
{
    $executable = 0;
    $reasons = [];
    $examples = [[], []];
    foreach ($members as $id) {
        foreach ($index['forward'][$id] ?? [] as $offset) {
            $edge = $index['references'][$offset];
            if ($edge['status'] !== 'unresolved') {
                continue;
            }
            $isExecutable = execution($edge);
            $executable += (int) $isExecutable;
            $reason = $edge['reason'];
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            $bucket = $isExecutable ? 0 : 1;
            if (count($examples[$bucket]) < 3) {
                $examples[$bucket][] = array_intersect_key($edge, [
                    'caller' => true, 'path' => true, 'line' => true,
                    'kind' => true, 'reason' => true,
                ]);
            }
        }
    }
    ksort($reasons, SORT_STRING);
    $reasonCounts = [];
    foreach ($reasons as $reason => $count) {
        $reasonCounts[] = ['reason' => $reason, 'count' => $count];
    }
    return [
        'executable' => $executable,
        'reasons' => $reasonCounts,
        'examples' => array_slice([...$examples[0], ...$examples[1]], 0, 3),
    ];
}

/**
 * Locate tracked contract text that mentions a declaration name or its source path.
 *
 * @param string $root Checkout whose working source is searched.
 * @param array<string,array<string,mixed>> $symbols Fresh symbol records indexed by occurrence ID.
 * @param list<string> $members Bounded occurrence IDs for this group.
 * @return array{files:list<string>,symbol_files:array<string,true>,paths:array<string,true>,names:array<string,true>}
 *     Sorted possible contract files, the symbol-name subset and their search patterns.
 */
function reviewContractFiles(string $root, array $symbols, array $members): array
{
    $paths = $names = [];
    foreach ($members as $id) {
        $symbol = $symbols[$id];
        $paths[$symbol['path']] = true;
        $short = basename(str_replace(['\\', '::'], '/', $symbol['name']));
        if (preg_match('/^[a-z_][a-z0-9_]*$/iD', $short)) {
            $names[$short] = true;
        }
    }
    return [
        'files' => contractPatternFiles($root, $paths + $names),
        'symbol_files' => array_fill_keys(contractPatternFiles($root, $names), true),
        'paths' => $paths,
        'names' => $names,
    ];
}

/**
 * Find tracked contract files containing any given literal.
 *
 * @param string $root Checkout whose working source is searched.
 * @param array<string,true> $patterns Source paths or short declaration names to match.
 * @return list<string> Sorted matching file paths, empty when no pattern matches.
 */
function contractPatternFiles(string $root, array $patterns): array
{
    if ($patterns === []) {
        return [];
    }
    $arguments = ['grep', '-zilFw'];
    foreach ($patterns as $pattern => $_) {
        $arguments[] = '-e';
        $arguments[] = $pattern;
    }
    $found = git($root, [...$arguments, '--', 'tests', 'docs', 'scripts', 'database/migrations', '.github', ':(glob)*.md'], true);
    $paths = $found === '' ? [] : explode("\0", rtrim($found, "\0"));
    sort($paths, SORT_STRING);
    return $paths;
}

/**
 * Collect the first three matching text lines for each displayed contract file.
 * @param string $root Checkout whose working source is searched.
 * @param array<string,true> $patterns Source paths or short declaration names to match.
 * @param list<string> $paths Already selected contract files.
 * @return array<string,list<int>> Matching line numbers by repository-relative path.
 */
function contractPatternLines(string $root, array $patterns, array $paths): array
{
    if ($patterns === [] || $paths === []) {
        return [];
    }
    $arguments = ['grep', '-ziInFw', '--no-color', '-m', '3'];
    foreach ($patterns as $pattern => $_) {
        $arguments[] = '-e';
        $arguments[] = $pattern;
    }
    $pathspecs = array_map(static fn (string $path): string => ':(literal)' . $path, $paths);
    $found = git($root, [...$arguments, '--', ...$pathspecs], true);
    preg_match_all('/([^\x00]+)\x00([1-9][0-9]*)\x00[^\n]*\n/', $found, $sites, PREG_SET_ORDER);
    $lines = [];
    foreach ($sites as [, $path, $line]) {
        $lines[$path][] = (int) $line;
    }
    return $lines;
}
