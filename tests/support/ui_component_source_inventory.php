<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/ui_component_source_inventory.php
 * Module Type: Regression Test Support
 * Purpose: Discover authored Web UI component consumers across production sources.
 * Responsibilities: Report literal markup and construction evidence without executing application code.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

use function Gallery\Core\release_file_policy_enumerate_files;
use function Gallery\Core\release_file_policy_is_production_path;
use function Gallery\Core\release_file_policy_read;
use function PhpGallery\SourceContracts\javascript_tokens;
use function PhpGallery\SourceContracts\php_declarations;
use function PhpGallery\SourceContracts\php_tokens;

require_once dirname(__DIR__, 2) . '/scripts/source_contracts/php.php';
require_once dirname(__DIR__, 2) . '/scripts/source_contracts/javascript.php';

/**
 * Discover packaged Web sources and new files below the same application roots.
 * @param string $root Reviewed repository or extracted source tree.
 * @return array<string,array{kind:string,scope:string,packaged:bool}>
 *     Source metadata indexed by sorted project-relative path.
 */
function ui_component_source_paths(string $root): array
{
    $packaged = array_fill_keys(release_file_policy_read($root)['production_files'], true);
    $paths = array_unique([
        ...array_keys($packaged),
        ...release_file_policy_enumerate_files($root, 'app'),
        ...release_file_policy_enumerate_files($root, 'public'),
    ]);
    sort($paths, SORT_STRING);
    $sources = [];
    foreach ($paths as $path) {
        if (!release_file_policy_is_production_path($path)) {
            continue;
        }
        $kind = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'php' => 'php',
            'js', 'mjs' => 'javascript',
            'css' => 'stylesheet',
            'html' => 'html',
            default => null,
        };
        if ($kind === null) {
            continue;
        }
        $scope = match (true) {
            str_starts_with($path, 'public/assets/vendor/') => 'bundled dependency',
            str_starts_with($path, 'custom_css/') => 'installation CSS template',
            !str_contains($path, '/'),
            str_starts_with($path, 'app/'),
            str_starts_with($path, 'public/') => 'Web Gallery',
            default => null,
        };
        if ($scope !== null) {
            $sources[$path] = ['kind' => $kind, 'scope' => $scope, 'packaged' => isset($packaged[$path])];
        }
    }
    return $sources;
}

/**
 * Parse the literal class attribute from an opening tag or a split PHP fragment.
 * @param string $attributes Authored tag attributes.
 * @return list<string> Classes in source order; dynamic expressions are omitted.
 */
function ui_component_literal_classes(string $attributes): array
{
    preg_match('~(?:^|\s)class\s*=\s*(["\'])([\w\s-]*)(?:\1|$)~i', $attributes, $classValue);
    return preg_split('/\s+/', trim($classValue[2] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/**
 * Read a wholly literal HTML attribute value without interpreting template code.
 * @param string $attributes Authored tag attributes.
 * @param string $name Exact HTML attribute name.
 * @return ?string Attribute value or null if absent, incomplete or dynamic.
 */
function ui_component_literal_attribute(string $attributes, string $name): ?string
{
    $pattern = '~(?:^|\s)' . preg_quote($name, '~')
        . '\s*=\s*(?:(["\'])([\w.:-]*)\1|([\w.:-]+)(?=\s|/?>|$))~i';
    if (preg_match($pattern, $attributes, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
        return null;
    }
    return $match[2] ?? $match[3];
}

/**
 * Identify markup with independently recognizable native or ARIA semantics.
 * @param string $tag Lowercase HTML tag name.
 * @param string $attributes Authored tag attributes, which can be incomplete.
 * @return ?string Candidate family; a plain checkbox remains a selection or preference candidate for review.
 */
function ui_component_semantic_candidate(string $tag, string $attributes): ?string
{
    $role = ui_component_literal_attribute($attributes, 'role');
    if ($role !== null) {
        $family = match ($role) {
            'alert', 'status' => 'feedback',
            'alertdialog', 'dialog' => 'dialog',
            'progressbar' => 'progress',
            'switch' => 'switch',
            'tab', 'tablist' => 'tabs',
            default => null,
        };
        if ($family !== null) {
            return $family;
        }
    }
    return match ($tag) {
        'button' => 'button',
        'details', 'summary' => 'disclosure',
        'dialog' => 'dialog',
        'nav' => 'navigation',
        'progress' => 'progress',
        'select', 'textarea' => 'field',
        'table' => 'table',
        'input' => match (ui_component_literal_attribute($attributes, 'type')) {
            'submit', 'button', 'reset' => 'button',
            'date', 'datetime-local', 'email', 'number', 'password', 'search',
            'tel', 'text', 'time', 'url' => 'field',
            default => null,
        },
        default => null,
    };
}

/**
 * Identify native controls whose presentation family is unambiguous in complete markup.
 * @param string $tag Lowercase HTML tag name.
 * @param string $attributes Complete literal attributes, including migrated class names.
 * @return list<string> Allowed canonical parts for this interaction, or an empty list for review-only semantics.
 */
function ui_component_standard_parts(string $tag, string $attributes): array
{
    $type = ui_component_literal_attribute($attributes, 'type');
    return match ($tag) {
        'button' => ['ui-button', 'ui-help__trigger', 'ui-tabs__item', 'ui-chip-pill', 'ui-chip-suggestions__option'],
        'select', 'textarea' => ['ui-field__control'],
        'dialog' => ['ui-dialog'],
        'progress' => ['ui-progress__bar'],
        'input' => match ($type) {
            'text', 'search', 'email', 'password', 'url', 'number', 'tel' => ['ui-field__control'],
            'submit', 'reset', 'button' => ['ui-button'],
            'checkbox' => ui_component_literal_attribute($attributes, 'role') === 'switch' ? ['ui-switch'] : [],
            default => [],
        },
        default => [],
    };
}

/**
 * Read a string token holding an authored identifier or class list.
 * @param string $text JavaScript token text including its original quotes.
 * @return ?string A static value, or null for a dynamic or escaped expression.
 */
function ui_component_javascript_literal(string $text): ?string
{
    return preg_match('~^(["\'`])([\w\s-]*)\1$~D', $text, $match) === 1 ? $match[2] : null;
}

/**
 * Collect straightforward, literal DOM creations with nearby assignments to the same binding.
 * @param string $source First-party JavaScript module containing authored builders.
 * @return list<array{kind:string,line:int,text:string,tag:string,complete:bool}>
 *     DOM controls with a statically matched class assignment and any adjacent specialization marker.
 */
function ui_component_literal_builders(string $source): array
{
    $tokens = array_values(array_filter(
        javascript_tokens($source),
        static fn (array $token): bool => !in_array($token['id'], [T_COMMENT, T_DOC_COMMENT], true),
    ));
    $values = array_column($tokens, 'text');
    $builders = [];
    foreach ($values as $index => $keyword) {
        // A direct local binding and adjacent assignments establish the same
        // element without making assumptions about interprocedural data flow.
        if (!in_array($keyword, ['const', 'let'], true) || ($tokens[$index + 1]['id'] ?? 0) !== T_STRING
            || ($values[$index + 2] ?? '') !== '=' || !in_array($values[$index + 3] ?? '', ['document', 'ownerDocument'], true)
            || array_slice($values, $index + 4, 3) !== ['.', 'createElement', '(']
            || array_slice($values, $index + 8, 2) !== [')', ';']) {
            continue;
        }
        $tag = ui_component_javascript_literal($values[$index + 7] ?? '');
        if ($tag === null || ($tag !== 'input' && ui_component_standard_parts($tag, '') === [])) {
            continue;
        }
        $variable = $values[$index + 1];
        $classes = null;
        $type = null;
        $specialization = null;
        for ($position = $index + 10; array_slice($values, $position, 2) === [$variable, '.'];) {
            if (array_slice($values, $position + 2, 4) === ['classList', '.', 'add', '(']) {
                $entries = [];
                for ($entry = $position + 6; ($class = ui_component_javascript_literal($values[$entry] ?? '')) !== null; $entry += 2) {
                    if (preg_match('/^[\w-]+$/D', $class) !== 1) {
                        $entries = [];
                        break;
                    }
                    $entries[] = $class;
                    if (($values[$entry + 1] ?? '') !== ',') {
                        break;
                    }
                }
                if ($entries === [] || array_slice($values, $entry + 1, 2) !== [')', ';']) {
                    break;
                }
                $classes = trim(($classes ?? '') . ' ' . implode(' ', $entries));
                $position = $entry + 3;
                continue;
            }
            $assignment = array_slice($values, $position + 2, 4);
            if (($assignment[1] ?? '') === '=' && ($assignment[3] ?? '') === ';') {
                $literal = ui_component_javascript_literal($assignment[2]);
                if ($assignment[0] === 'className') {
                    $classes = $literal;
                } elseif ($assignment[0] === 'type') {
                    $type = $literal;
                }
                $position += 6;
                continue;
            }
            if (array_slice($values, $position + 2, 4) === ['dataset', '.', 'uiSpecialization', '=']
                && ($values[$position + 7] ?? '') === ';') {
                $specialization = ui_component_javascript_literal($values[$position + 6]);
                $position += 8;
                continue;
            }
            break;
        }
        $appended = ($values[$position + 1] ?? '') === '.'
            && in_array($values[$position + 2] ?? '', ['append', 'appendChild', 'prepend'], true)
            && array_slice($values, $position + 3, 2) === ['(', $variable];
        if ($classes !== null || $specialization !== null || $appended) {
            $builders[] = [
                'kind' => 'DOM builder', 'line' => $tokens[$index]['line'],
                'text' => ($classes !== null ? ' class="' . $classes . '"' : '')
                    . ($type !== null ? ' type="' . $type . '"' : '')
                    . ($specialization !== null ? ' data-ui-specialization="' . $specialization . '"' : ''),
                'tag' => $tag, 'complete' => true,
            ];
        }
    }
    return $builders;
}

/**
 * Check new complete native controls and validate every explicitly named specialization.
 * @param string $path Project-relative producer path.
 * @param list<array{kind:string,line:int,text:string,tag?:string,complete?:bool,family?:string}> $current
 *     Literal tags and independent construction evidence from the current source.
 * @param ?list<array{kind:string,line:int,text:string,tag?:string,complete?:bool,family?:string}> $base
 *     Matching producer markers from the immutable base, or null without change evidence.
 * @param array<string,string> $specializations Verified specialization IDs for this source path mapped to their semantic family.
 * @return list<string> Reliable ownership failures and missing or unregistered specialization markers.
 */
function ui_component_new_consumer_findings(string $path, array $current, ?array $base, array $specializations): array
{
    $priorControls = [];
    foreach ($base ?? [] as $marker) {
        if (($marker['complete'] ?? false) && isset($marker['tag'])) {
            $signature = $marker['kind'] . '<' . $marker['tag'] . str_replace("\r\n", "\n", $marker['text']) . '>';
            $priorControls[$signature] = ($priorControls[$signature] ?? 0) + 1;
        }
    }
    $findings = [];
    $seen = [];
    foreach ($current as $marker) {
        if (!($marker['complete'] ?? false) || !isset($marker['tag'])) {
            continue;
        }
        $tag = $marker['tag'];
        $attributes = $marker['text'];
        $signature = $marker['kind'] . '<' . $tag . str_replace("\r\n", "\n", $attributes) . '>';
        $position = $path . ':' . $marker['line'];
        $specialization = ui_component_literal_attribute($attributes, 'data-ui-specialization');
        if ($specialization !== null) {
            $family = ui_component_semantic_candidate($tag, $attributes);
            if ($family === null || ($specializations[$specialization] ?? null) !== $family || isset($seen[$specialization])) {
                $findings[] = "$position: unregistered, mismatched or repeated specialization $specialization";
            } else {
                $seen[$specialization] = true;
            }
            continue;
        }
        if (($priorControls[$signature] ?? 0) > 0) {
            $priorControls[$signature]--;
            continue;
        }
        $parts = ui_component_standard_parts($tag, $attributes);
        if ($base !== null && $parts !== [] && array_intersect($parts, ui_component_literal_classes($attributes)) === []) {
            $findings[] = "$position: new <$tag> {$marker['kind']} requires an existing component part: " . implode(', ', $parts);
        }
    }
    foreach (array_diff_key($specializations, $seen) as $specialization => $family) {
        $findings[] = "$path: missing reviewed $family specialization $specialization";
    }
    return $findings;
}

/**
 * Locate producer evidence without evaluating PHP or trying to resolve JS data flow.
 * @param string $source Project source text for one file.
 * @param string $kind Source kind returned by ui_component_source_paths().
 * @param array<string,string> $renderers Canonical PHP helper names keyed to their family.
 * @return list<array{kind:string,line:int,text:string,tag?:string,complete?:bool,family?:string}>
 *     Literal tags and independent renderer or DOM construction markers in source order.
 */
function ui_component_source_markers(string $source, string $kind, array $renderers): array
{
    $markers = [];
    $fragments = [['source' => $source, 'line' => 1]];
    if ($kind === 'php') {
        $fragments = [];
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => !is_array($token)
                || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                continue;
            }
            [$type, $text, $line] = $token;
            if (in_array($type, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && ($tokens[$index + 1] ?? null) === '(') {
                $name = substr($text, strrpos('\\' . $text, '\\'));
                $previous = $tokens[$index - 1] ?? null;
                if (isset($renderers[$name]) && (!is_array($previous) || !in_array($previous[0], [
                    T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON,
                ], true))) {
                    $markers[] = [
                        'kind' => 'renderer call', 'line' => $line,
                        'text' => $name, 'family' => $renderers[$name],
                    ];
                }
            }
            if ($type === T_CONSTANT_ENCAPSED_STRING) {
                // Unquote only attribute delimiters. Preserve other authored bytes.
                $text = str_replace('\\' . $text[0], $text[0], substr($text, 1, -1));
            } elseif (!in_array($type, [T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE], true)) {
                continue;
            }
            if (str_contains($text, '<')) {
                $fragments[] = ['source' => $text, 'line' => $line];
            }
        }
    } elseif ($kind === 'javascript') {
        // Standalone comment lines are documentation. Match only well-defined
        // literal assignments and native constructor calls as other evidence.
        $source = preg_replace_callback(
            '~(?m)^\h*(?://[^\r\n]*|/\*[\s\S]*?\*/)~',
            static fn (array $comment): string => preg_replace('/[^\r\n]/', ' ', $comment[0]) ?? '',
            $source,
        ) ?? $source;
        $fragments = [['source' => $source, 'line' => 1]];
        $patterns = [
            'DOM construction' => '~\b(?:document|ownerDocument)\.createElement\(\s*(["\'])([a-z][\w-]*)\1\s*\)~i',
            'class assignment' => '~(?:\.className\s*=\s*|\.classList\.add\(\s*)(["\'`])([\w -]+)\1~',
        ];
        foreach ($patterns as $markerKind => $pattern) {
            preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $offset = $match[0][1];
                $text = $match[2][0];
                $marker = [
                    'kind' => $markerKind,
                    'line' => substr_count($source, "\n", 0, $offset) + 1,
                    'text' => $text,
                ];
                if ($markerKind === 'DOM construction') {
                    $tag = strtolower($text);
                    $family = ui_component_semantic_candidate($tag, '');
                    if ($family === null) {
                        continue;
                    }
                    $marker += ['tag' => $tag, 'family' => $family];
                }
                $markers[] = $marker;
            }
        }
    }
    foreach ($fragments as $fragment) {
        $text = preg_replace_callback(
            '~<!--[\s\S]*?-->~',
            static fn (array $comment): string => preg_replace('/[^\r\n]/', ' ', $comment[0]) ?? '',
            $fragment['source'],
        ) ?? $fragment['source'];
        preg_match_all('~<([a-z][\w-]*)(?=\s|/?>)([^<>]*)~i', $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            [$matched, $offset] = $tag[0];
            $attributes = $tag[2][0];
            $markers[] = [
                'kind' => 'markup',
                'line' => $fragment['line'] + substr_count($text, "\n", 0, $offset),
                'text' => $attributes,
                'tag' => strtolower($tag[1][0]),
                'complete' => ($text[$offset + strlen($matched)] ?? '') === '>'
                    && !str_contains($attributes, '${'),
            ];
        }
    }
    usort($markers, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);
    return $markers;
}

/**
 * Record the route context suggested by the source owner.
 * @param string $path Project-relative source path.
 * @return string Context hint for browser review; shared files can execute in multiple routes.
 */
function ui_component_source_context(string $path): string
{
    $name = basename($path);
    return match (true) {
        $name === 'admin_component_catalog.php' => 'protected catalog',
        in_array($name, ['install.php', 'setup-gallery.php', 'setup.php'], true),
        str_starts_with($name, 'admin_setup'), str_starts_with($name, 'admin-setup') => 'setup',
        $name === 'admin_auth.php', $name === 'viewer_accounts.php', $name === 'reset.php' => 'account and authentication',
        str_contains($name, 'lightbox'), $name === 'simbrief-ofp-viewer.js' => 'media overlay',
        str_starts_with($name, 'admin_'), str_starts_with($name, 'admin-') => 'Admin or mounted Admin',
        str_starts_with($name, 'public_'), str_starts_with($name, 'public-') => 'public, authenticated public or preview',
        default => 'shared workflow',
    };
}

/**
 * Resolve PHP renderer line spans using the existing source-contract parser.
 * @param string $source Complete producer source text.
 * @return array<string,list<array{start:int,end:int}>> Named PHP callables and their inclusive spans.
 */
function ui_component_renderer_lines(string $source): array
{
    $tokens = php_tokens($source);
    $spans = [];
    foreach (php_declarations($source) as $declaration) {
        if ($declaration['kind'] === 'callable') {
            $spans[$declaration['name']][] = [
                'start' => $declaration['line'],
                'end' => $tokens[$declaration['end_token']]['line'],
            ];
        }
    }
    return $spans;
}

/**
 * Find consumers from the registered classes, exact hooks and native markup signals.
 * @param string $path Project-relative source path for the producer.
 * @param list<array{kind:string,line:int,text:string,tag?:string,complete?:bool,family?:string}> $markers
 *     Literal tags and independent construction evidence from the source.
 * @param array<string,array{stylesheet:string,classes:list<string>,css_aliases:list<string>,
 *     states:list<string>,source_scope:array<string,array<string,string>>,
 *     owned_declarations:list<string>,js_scope?:array<string,list<string>>,
 *     passive_specimens?:array<string,array<string,array{renderer:string,tag:string,class:string,
 *         reason:string,browser_fixture:string}>>,
 *     rendered_parts?:array<string,array{tags:list<string>,properties:list<string>,attributes?:array<string,?string>}>}> $registry
 *     Registered contracts indexed by component family.
 * @param string $source Original producer text for renderer scope verification, defaulting to empty for markers without specimens.
 * @param array<string,string> $specializations Verified specialization IDs for this source path indexed to their family.
 * @return array{consumers:list<array{path:string,line:int,context:string,family:string,kind:string,
 *     identity:string,hook:?string,role:?string,type:?string,owner:?string,classification:?string,classes:list<string>,
 *     source_coverage:list<string>,specialization?:string,browser_coverage?:list<string>}>,findings:list<string>}
 *     Source evidence rows and reliably provable contract failures in the discovered markup.
 */
function ui_component_inventory_rows(
    string $path,
    array $markers,
    array $registry,
    string $source = '',
    array $specializations = [],
): array
{
    $rows = [];
    $findings = [];
    $context = ui_component_source_context($path);
    $rendererLines = null;
    $seenSpecimens = [];
    foreach ($markers as $marker) {
        $attributes = $marker['text'];
        $tag = $marker['tag'] ?? null;
        $isMarkup = $marker['kind'] === 'markup';
        $classes = match ($marker['kind']) {
            'markup' => ui_component_literal_classes($attributes),
            'class assignment' => explode(' ', trim($attributes)),
            default => [],
        };
        $semanticFamily = $marker['family'] ?? ($tag === null
            ? null : ui_component_semantic_candidate($tag, $attributes));
        $specializationId = $isMarkup ? ui_component_literal_attribute($attributes, 'data-ui-specialization') : null;
        $position = $path . ':' . $marker['line'];
        foreach ($registry as $family => $contract) {
            $canonicalClasses = array_intersect($classes, $contract['classes']);
            $aliases = array_intersect($classes, $contract['css_aliases']);
            $unknownClasses = ui_component_unknown_classes($classes, $contract['classes'], $family);
            $hooks = [];
            $passive = null;
            if ($isMarkup) {
                foreach ($contract['source_scope'] as $scopePath => $sourceHooks) {
                    foreach ($sourceHooks as $hook => $required) {
                        if (($scopePath === $path || str_starts_with($hook, 'data-'))
                            && ui_markup_hook_matches($hook, $attributes, $classes)) {
                            $hooks[$hook] = $required;
                        }
                    }
                }
                foreach ($contract['passive_specimens'][$path] ?? [] as $hook => $specimen) {
                    if (!ui_markup_hook_matches($hook, $attributes, $classes)) {
                        continue;
                    }
                    $seenSpecimens[$family][$hook] = true;
                    $hooks[$hook] = $specimen['class'];
                    $rendererLines ??= ui_component_renderer_lines($source);
                    $spans = $rendererLines[$specimen['renderer']] ?? [];
                    // This exception is a read-only specimen inside one named
                    // renderer. A copied hook or interactive element fails.
                    if (count($spans) === 1 && $marker['line'] >= $spans[0]['start']
                        && $marker['line'] <= $spans[0]['end'] && ($marker['complete'] ?? false)
                        && $tag === $specimen['tag'] && in_array($specimen['class'], $classes, true)
                        && preg_match('~\s(?:role|tabindex|href|contenteditable|on\w+)(?=\s|=|$)~i', $attributes) === 0) {
                        $passive = $specimen;
                    } else {
                        $findings[] = "$position: $hook requires its reviewed passive {$specimen['tag']} within {$specimen['renderer']}";
                    }
                }
            }
            $renderedByHelper = $marker['kind'] === 'renderer call' && $semanticFamily === $family;
            $canonical = $canonicalClasses !== [] || $renderedByHelper;
            $hasLiteralTag = $marker['complete'] ?? false;
            $reviewedSpecialization = $specializationId !== null && ($specializations[$specializationId] ?? null) === $family;
            $requiresNativeClass = $hasLiteralTag && !$reviewedSpecialization
                && $tag === $family && in_array($tag, ['dialog', 'progress'], true);
            if (!$canonical && !$requiresNativeClass && $aliases === [] && $hooks === []
                && $unknownClasses === [] && $family !== $semanticFamily) {
                continue;
            }
            // Some native controls, such as a button in a player, need review
            // before assigning their appearance owner.
            $classification = match (true) {
                $passive !== null || $reviewedSpecialization => 'Specialized',
                $aliases !== [] && $canonical => 'Compatibility alias',
                $canonical => 'Canonical',
                $aliases !== [] => 'Legacy',
                $requiresNativeClass => 'Legacy',
                default => null,
            };
            $coverage = [];
            if ($hooks !== []) {
                $coverage[] = 'registered feature hook';
            }
            if (isset($contract['js_scope'][$path])) {
                $coverage[] = 'registered JS builder';
            }
            if ($renderedByHelper) {
                $coverage[] = 'registered PHP helper';
            }
            if ($passive !== null) {
                $coverage[] = 'reviewed passive specimen contract';
            }
            if ($hasLiteralTag) {
                if ($canonical || $requiresNativeClass || $hooks !== [] || $unknownClasses !== []) {
                    $coverage[] = 'literal usage contract';
                    $fullTag = '<' . $tag . $attributes . '>';
                    $parts = $contract['rendered_parts'] ?? [];
                    if ($passive !== null) {
                        $parts[$passive['class']]['tags'][] = $passive['tag'];
                    }
                    foreach (ui_markup_findings(
                        $fullTag,
                        $hooks,
                        $family,
                        $contract['classes'],
                        $contract['states'],
                        $contract['owned_declarations'],
                        $requiresNativeClass,
                        $parts,
                    ) as $finding) {
                        $findings[] = "$position: $finding";
                    }
                }
            } elseif ($marker['kind'] === 'class assignment') {
                foreach ($unknownClasses as $class) {
                    $findings[] = "$position: Unknown $family class $class";
                }
            }
            $hook = array_key_first($hooks);
            if ($isMarkup && $hook === null) {
                $id = ui_component_literal_attribute($attributes, 'id');
                if ($id !== null && $id !== '') {
                    $hook = '#' . $id;
                } elseif (preg_match('/\s(data-(?!ui-)[\w-]+)(?=\s|=|$)/', $attributes, $data)) {
                    $hook = $data[1];
                }
            }
            $identity = $tag ?? ($marker['kind'] === 'renderer call' ? $marker['text'] : implode(' ', $classes));
            $row = [
                'path' => $path,
                'line' => $marker['line'],
                'context' => $context,
                'family' => $family,
                'kind' => $marker['kind'],
                'identity' => $identity,
                'hook' => $hook,
                'role' => $isMarkup ? ui_component_literal_attribute($attributes, 'role') : null,
                'type' => $isMarkup ? ui_component_literal_attribute($attributes, 'type') : null,
                'owner' => $canonical ? $contract['stylesheet'] : null,
                'classification' => $classification,
                'classes' => $classes,
                'source_coverage' => $coverage,
            ];
            if ($passive !== null) {
                $row['specialization'] = $passive['reason'];
                $row['renderer'] = $passive['renderer'];
                $row['browser_coverage'] = [$passive['browser_fixture']];
            }
            $rows[] = $row;
        }
        if (($marker['complete'] ?? false)
            && array_intersect($classes, ['ui-feedback', 'ui-progress', 'ui-chip-badge']) === []
            && ui_component_literal_attribute($attributes, 'data-ui-state') !== null) {
            $findings[] = "$position: data-ui-state requires its registered feedback, progress or badge component";
        }
    }
    foreach ($registry as $family => $contract) {
        foreach (array_diff_key($contract['passive_specimens'][$path] ?? [], $seenSpecimens[$family] ?? []) as $hook => $specimen) {
            $findings[] = "$path: missing reviewed passive specimen $hook within {$specimen['renderer']}";
        }
    }
    return ['consumers' => $rows, 'findings' => array_values(array_unique($findings))];
}
