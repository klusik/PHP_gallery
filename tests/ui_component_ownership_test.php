<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/ui_component_ownership_test.php
 * Module Type: Source Contract Test
 * Purpose: Enforce appearance ownership for canonical shared components.
 * Responsibilities:
 *   - Reserve shared visual declarations for their component stylesheets.
 *   - Permit feature layout and unrelated specialized component appearance.
 *   - Reserve shared token definitions for the role stylesheet.
 *   - Discover production consumers and validate reliable source markers.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

use function PhpGallery\SourceContracts\source_git_read;

require_once __DIR__ . '/support/ui_component_source_inventory.php';
require_once dirname(__DIR__) . '/scripts/source_contracts/changes.php';

/**
 * Identify literal targets in the final selector compound, including positive selector alternatives.
 * @param string $selectorList CSS selector list after string/comment removal.
 * @return list<string> Direct class names and bracketed attribute names, without ancestor or negative tests.
 */
function ui_component_css_targets(string $selectorList): array
{
    $arguments = '(?<arguments>\((?:[^()]++|(?&arguments))*\))';
    $attribute = '\[[^\]]*\]';
    $nested = "$arguments(*SKIP)(*F)|$attribute(*SKIP)(*F)|";
    $targets = [];
    foreach (preg_split("#$nested,#", $selectorList) ?: [] as $selector) {
        $compounds = preg_split("#{$nested}[\s>+~]+#", trim($selector)) ?: [];
        $target = end($compounds) ?: '';
        $plain = preg_replace("#$arguments#", '', $target) ?? '';
        preg_match_all('/\.([\w-]+)|\[([\w-]+)/', $plain, $hooks, PREG_SET_ORDER);
        foreach ($hooks as $hook) {
            $targets[] = $hook[1] !== '' ? $hook[1] : '[' . $hook[2] . ']';
        }
        preg_match_all("#:([\w-]+)$arguments#", $target, $functions, PREG_SET_ORDER);
        foreach ($functions as [, $pseudo, $content]) {
            if (in_array($pseudo, ['is', 'where'], true)) {
                array_push($targets, ...ui_component_css_targets(substr($content, 1, -1)));
            }
        }
    }
    return array_values(array_unique($targets));
}

/**
 * Report direct appearance declarations for a component outside its CSS owner.
 * @param string $css Project-authored style source, possibly with nested at-rules.
 * @param array<string,array{file:string,properties:list<string>}> $owners
 *     Literal classes or scoped attribute hooks mapped to appearance owners.
 * @param string $file Stylesheet name or path of the project Theme generator.
 * @return list<string> One finding per rule naming the unexpected class and property.
 */
function ui_component_appearance_findings(string $css, array $owners, string $file): array
{
    // Ignore comments and quoted CSS strings before identifying leaf rules.
    $source = preg_replace('~/\*.*?\*/|"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'~s', '', $css);
    preg_match_all('~([^{}]+)\{([^{}]*)\}~', (string) $source, $rules, PREG_SET_ORDER);
    $findings = [];
    foreach ($rules as [, $selectors, $body]) {
        foreach (ui_component_css_targets($selectors) as $name) {
            if (!isset($owners[$name]) || $owners[$name]['file'] === $file) {
                continue;
            }
            $property = ui_owned_declaration($body, $owners[$name]['properties']);
            if ($property !== null) {
                $findings[] = "$file: $name uses $property outside {$owners[$name]['file']}";
            }
        }
    }
    return $findings;
}

/**
 * Read signatures of standalone CSS blocks with several canonical appearance properties.
 * @param string $css Project-authored stylesheet text.
 * @param list<string> $properties Appearance property families from the registry.
 * @return array<string,list<string>> Rule selectors indexed by complete declaration signature.
 */
function ui_component_css_appearance_signatures(string $css, array $properties): array
{
    $css = preg_replace('~/\*.*?\*/~s', '', $css) ?? $css;
    preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);
    $signatures = [];
    foreach ($rules as [, $selectors, $body]) {
        $declarations = [];
        $appearanceCount = 0;
        foreach (explode(';', trim($body)) as $declaration) {
            if (trim($declaration) === '') {
                continue;
            }
            [$property, $value] = array_pad(explode(':', $declaration, 2), 2, '');
            $declarations[] = strtolower(trim($property)) . ':' . preg_replace('/\s+/', ' ', trim($value));
            $appearanceCount += (int) (ui_owned_declaration($declaration, $properties) !== null);
        }
        // A complete block must share at least three appearance declarations.
        if ($appearanceCount > 2) {
            $signatures[implode(';', $declarations)][] = trim($selectors);
        }
    }
    return $signatures;
}

/**
 * Reject exact copies of a canonical appearance block in another stylesheet.
 * @param string $css Candidate feature stylesheet text.
 * @param string $file Project-relative feature stylesheet path.
 * @param array<string,array{file:string,properties:list<string>,signatures:array<string,list<string>>}> $canonical
 *     Canonical owner, declaration families and root rule signatures indexed by family.
 * @return list<string> Copied appearance blocks naming the feature and canonical owner.
 */
function ui_component_duplicate_appearance_findings(string $css, string $file, array $canonical): array
{
    $properties = array_values(array_unique(array_merge(...array_column($canonical, 'properties'))));
    $signatures = ui_component_css_appearance_signatures($css, $properties);
    $findings = [];
    foreach ($canonical as $family => $owner) {
        if ($owner['file'] === $file) {
            continue;
        }
        foreach (array_intersect_key($signatures, $owner['signatures']) as $selectors) {
            foreach ($selectors as $selector) {
                $findings[] = "$file: $selector duplicates $family appearance from {$owner['file']}";
            }
        }
    }
    return $findings;
}

/**
 * Find the first owned declaration in a CSS declaration list.
 * @param string $body CSS declarations, including a literal inline style value.
 * @param list<string> $properties Owned property names and shorthand families.
 * @return ?string First matching declaration name, or null when the list is clear.
 */
function ui_owned_declaration(string $body, array $properties): ?string
{
    preg_match_all('/(?:^|;)\s*([\w-]+)\s*:/', $body, $declarations);
    foreach ($declarations[1] as $property) {
        $property = strtolower($property);
        foreach ($properties as $owned) {
            if ($property === $owned || str_starts_with($property, $owned . '-')) {
                return $property;
            }
        }
    }
    return null;
}

/**
 * Match a literal feature hook without depending on its required UI class.
 * @param string $hook Dot-prefixed class, hash-prefixed id or literal attribute.
 * @param string $attributes Authored opening tag attributes, possibly concatenated.
 * @param list<string> $classes The literal classes on the opening tag.
 * @return bool Whether the opening tag has the independent feature hook.
 */
function ui_markup_hook_matches(string $hook, string $attributes, array $classes): bool
{
    if (str_starts_with($hook, '.')) {
        return in_array(substr($hook, 1), $classes, true);
    }
    if (str_starts_with($hook, '#')) {
        $hook = 'id="' . substr($hook, 1) . '"';
    }
    if (preg_match('/^([\w-]+)="([^"]*)"$/D', $hook, $valued)) {
        $pattern = '~(?:^|\s)' . preg_quote($valued[1], '~')
            . '\s*=\s*(["\'])' . preg_quote($valued[2], '~') . '\1~';
        return preg_match($pattern, $attributes) === 1;
    }
    return preg_match('/\s' . preg_quote($hook, '/') . '(?![\w-])/', $attributes) === 1;
}

/**
 * Detect unregistered parts and modifiers of an existing component family.
 * @param list<string> $actual Literal class tokens in markup or a JavaScript assignment.
 * @param list<string> $classes All classes registered for the family.
 * @param string $family Component family identifier.
 * @return list<string> Unknown classes in the family's owned namespace.
 */
function ui_component_unknown_classes(array $actual, array $classes, string $family): array
{
    $prefixes = array_unique(array_map(
        static fn (string $class): string => preg_split('/--|__/', $class, 2)[0],
        $classes,
    ));
    return array_values(array_filter(
        array_diff($actual, $classes),
        // The separate breadcrumb test checks the Theme style picker registry.
        static fn (string $class): bool => ($family !== 'navigation' || !str_starts_with($class, 'breadcrumbs--'))
            && in_array(preg_split('/--|__/', $class, 2)[0], $prefixes, true),
    ));
}

/**
 * Check directly authored HTML opening tags, including concatenated PHP strings.
 * Dynamic values and complete DOM relationships are covered by rendered tests.
 * @param string $source PHP or HTML containing literal opening tags.
 * @param array<string,string> $hooks Stable hook expressions mapped to required classes.
 * @param string $family Component family identifier.
 * @param list<string> $classes All allowed canonical family classes.
 * @param list<string> $states Supported explicit state values.
 * @param list<string> $properties Owned appearance declarations.
 * @param bool $requireNative Whether each native tag in this audited source uses the family.
 * @param array<string,array{tags:list<string>,properties:list<string>,attributes?:array<string,?string>}> $parts Allowed native markup for each registered class.
 * @param array<string,string> $specializations Verified specialization IDs for this source path mapped to their family.
 * @return list<string> Missing hooks and violations of the literal tag contract.
 */
function ui_markup_findings(
    string $source,
    array $hooks,
    string $family,
    array $classes,
    array $states,
    array $properties,
    bool $requireNative = false,
    array $parts = [],
    array $specializations = [],
): array {
    $source = preg_replace("~'\s*\.\s*'~", '', $source) ?? $source;
    preg_match_all('/<([a-z][\w-]*)\b([^<>]*)/i', $source, $tags, PREG_SET_ORDER);
    $findings = [];
    $seen = [];
    foreach ($tags as [, $tag, $attributes]) {
        // A PHP string can end after the literal classes and add a selected
        // class before it emits the closing double quote.
        $actual = ui_component_literal_classes($attributes);
        if ($actual === [] && preg_match('/\bclass="([\w\s-]+)(?=["\']|$)/', $attributes, $partial)) {
            $actual = preg_split('/\s+/', trim($partial[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $tag = strtolower($tag);
        $nativeClass = match ([$family, $tag]) {
            ['dialog', 'dialog'] => 'ui-dialog',
            ['progress', 'progress'] => 'ui-progress__bar',
            default => null,
        };
        $specialization = ui_component_literal_attribute($attributes, 'data-ui-specialization');
        $specialized = $specialization !== null && ($specializations[$specialization] ?? null) === $family;
        if ($requireNative && !$specialized && $nativeClass !== null && !in_array($nativeClass, $actual, true)) {
            $findings[] = "Native <$tag> requires $nativeClass in the scoped source";
        }
        $active = array_intersect($actual, $classes) !== [];
        foreach ($hooks as $hook => $required) {
            if (!ui_markup_hook_matches($hook, $attributes, $actual)) {
                continue;
            }
            $seen[$hook] = true;
            $active = true;
            if (array_diff(explode(' ', $required), $actual) !== []) {
                $findings[] = "$hook requires $required";
            }
        }
        foreach (ui_component_unknown_classes($actual, $classes, $family) as $class) {
            $findings[] = "Unknown $family class $class";
        }
        foreach ($actual as $class) {
            $part = $parts[$class] ?? null;
            if ($part === null) {
                continue;
            }
            if (!in_array($tag, $part['tags'], true)) {
                $findings[] = "Unexpected <$tag> for $class";
            }
            foreach ($part['attributes'] ?? [] as $attribute => $value) {
                $expected = $attribute . '="' . ($value === null ? '' : $value . '"');
                $present = $value === null
                    ? preg_match('~\s' . preg_quote($attribute, '~') . '\s*=\s*["\']~', $attributes) === 1
                    : ui_markup_hook_matches($expected, $attributes, $actual);
                if (!$present) {
                    $findings[] = "$class requires $expected";
                }
            }
        }
        if (!$active) {
            continue;
        }
        if (($family === 'dialog' && in_array('ui-dialog', $actual, true) && $tag !== 'dialog')
            || ($family === 'progress' && in_array('ui-progress__bar', $actual, true) && $tag !== 'progress')) {
            $findings[] = "Unexpected <$tag> for $family";
        }
        if ($family === 'tabs' && preg_match('/\bdata-admin-(?:sub)?tab-target\b/', $attributes)) {
            if (!in_array($tag, ['a', 'button'], true)
                || !ui_markup_hook_matches('role="tab"', $attributes, $actual)
                || !preg_match('~\saria-controls\s*=\s*["\']~', $attributes)
                || !preg_match('~\saria-selected\s*=\s*["\']~', $attributes)) {
                $findings[] = 'Panel tab requires a control, tab role, panel and selected state';
            }
            $selected = ui_component_literal_attribute($attributes, 'aria-selected');
            if ((in_array('is-active', $actual, true) && $selected === 'false') || $selected === 'mixed') {
                $findings[] = 'Panel tab selected state conflicts with its presentation';
            }
        }
        if ($family === 'tabs' && $tag === 'label' && in_array('ui-tabs__item', $actual, true)
            && !preg_match('~\sfor\s*=\s*["\']~', $attributes)) {
            $findings[] = 'Segmented radio label requires its native control reference';
        }
        if ($family === 'chip' && in_array('ui-chip', $actual, true)) {
            $variants = array_intersect($actual, ['ui-chip--link', 'ui-chip--metadata', 'ui-chip--overflow', 'ui-chip--disclosure']);
            if (count($variants) !== 1 || in_array('ui-chip-pill', $actual, true)
                || in_array('ui-chip-suggestions__option', $actual, true)) {
                $findings[] = 'Public chip requires one public variant without Admin entry classes';
            }
        }
        $requiresState = in_array($family, ['feedback', 'progress'], true)
            ? in_array("ui-$family", $actual, true)
            : ($family === 'chip' && in_array('ui-chip-badge', $actual, true));
        if ($requiresState) {
            $state = ui_component_literal_attribute($attributes, 'data-ui-state');
            if (!preg_match('~\sdata-ui-state\s*=\s*["\']~', $attributes)
                || ($state !== null && !in_array($state, $states, true))) {
                $findings[] = "$family requires a supported data-ui-state";
            }
        }
        if (preg_match('/(?:^|\s)style\s*=\s*(["\'])(.*?)\1/s', $attributes, $style)
            && (ui_owned_declaration($style[2], $properties) !== null
                || preg_match('/(?:^|;)\s*--ui-[\w-]+\s*:/', $style[2]))) {
            $findings[] = "Inline appearance override for $family";
        }
    }
    foreach (array_diff_key($hooks, $seen) as $hook => $required) {
        $findings[] = "Missing $hook ($required)";
    }
    return $findings;
}

/**
 * Check expected literal branches in one known dynamic builder.
 * @param string $source Project JavaScript source containing the builder.
 * @param list<string> $fragments Verified element, class and state assignments.
 * @return list<string> Missing construction fragments with actionable diagnostics.
 */
function ui_builder_findings(string $source, array $fragments): array
{
    $findings = [];
    foreach ($fragments as $fragment) {
        if (!str_contains($source, $fragment)) {
            $findings[] = "Missing literal construction: $fragment";
        }
    }
    return $findings;
}

/**
 * Check that project-owned CSS defines shared and component tokens only at their owners.
 * @param string $source Project stylesheet or literal generated Theme rules.
 * @param array<string,list<string>> $sources Allowed owner paths by token name.
 * @param string $file Stylesheet name or path of the project Theme generator.
 * @return list<string> Unregistered or competing token declarations.
 */
function ui_token_findings(string $source, array $sources, string $file): array
{
    $source = preg_replace('~/\*.*?\*/~s', '', $source) ?? $source;
    preg_match_all('/(--ui-[\w-]+)\s*:/', $source, $declared);
    $findings = [];
    foreach (array_unique($declared[1]) as $token) {
        if (!in_array($file, $sources[$token] ?? [], true)) {
            $findings[] = "$file: unexpected definition of $token";
        }
    }
    return $findings;
}

/**
 * Check the common progress builder and the measured upload metric builder.
 * @param string $source Upload JavaScript module containing the element assignments.
 * @param string $core Common Admin JavaScript module containing the native meter and live status.
 * @return list<string> Missing shared markup or state operations.
 */
function ui_admin_upload_progress_findings(string $source, string $core): array
{
    $metricRequirements = [
        "const bar = document.createElement('progress')",
        "bar.className = 'ui-progress__bar ui-progress__bar--compact'",
        "row.classList.add('ui-progress')",
        "updateBasicProgress(progress, state === 'complete' ? 100 : null",
    ];
    $coreRequirements = [
        '<progress class="ui-progress__bar" data-thumbnail-progress-fill',
        'class="ui-progress" data-ui-state="ready"',
        'class="ui-feedback ui-feedback--notice" data-thumbnail-progress-text role="status"',
        "meter.setAttribute('aria-label', label)",
        "meter.removeAttribute('value')",
        'meter.parentElement.dataset.uiState = phase',
    ];
    $findings = [];
    foreach ([[$source, $metricRequirements], [$core, $coreRequirements]] as [$builder, $requirements]) {
        foreach ($requirements as $fragment) {
            if (!str_contains($builder, $fragment)) {
                $findings[] = "Admin progress builder missing $fragment";
            }
        }
    }
    return $findings;
}

/**
 * Resolve the central audit's immutable comparison revision and changed file membership.
 * @param string $root Repository or explicitly extracted source directory.
 * @param bool $allowExtracted Report an extracted inventory without Git comparison when requested.
 * @return array{base:?string,tracked:array<string,true>,changed:array<string,true>}
 *     Exact comparison revision, its existing file membership and changed working paths.
 */
function ui_component_comparison(string $root, bool $allowExtracted): array
{
    $requested = trim((string) getenv('PHP_GALLERY_SOURCE_BASE'));
    if ($requested !== '' && preg_match('/^[a-f0-9]{40}$/D', $requested) !== 1) {
        throw new RuntimeException('Invalid immutable UI ownership comparison revision.');
    }
    $resolved = source_git_read(['rev-parse', '--verify', ($requested !== '' ? $requested : 'HEAD') . '^{commit}'], $root);
    $base = trim($resolved['stdout']);
    if ($resolved['status'] !== 0 || preg_match('/^[a-f0-9]{40}$/D', $base) !== 1) {
        if ($allowExtracted && $requested === '') {
            return ['base' => null, 'tracked' => [], 'changed' => []];
        }
        throw new RuntimeException('UI ownership comparison revision is unavailable.');
    }
    $ancestor = source_git_read(['merge-base', '--is-ancestor', $base, 'HEAD'], $root);
    $tracked = source_git_read(['ls-tree', '-r', '-z', '--name-only', $base], $root);
    $changed = source_git_read(['diff', '--name-only', '-z', '--no-renames', $base, '--'], $root);
    if ($ancestor['status'] !== 0 || $tracked['status'] !== 0 || $changed['status'] !== 0) {
        throw new RuntimeException('UI ownership comparison ancestry or source membership is unavailable.');
    }
    return [
        'base' => $base,
        'tracked' => array_fill_keys(explode("\0", rtrim($tracked['stdout'], "\0")), true),
        'changed' => array_fill_keys(explode("\0", rtrim($changed['stdout'], "\0")), true),
    ];
}

/**
 * Read exact source bytes for one changed production file from the comparison commit.
 * @param string $root Repository checkout.
 * @param string $path Project-relative admitted source path.
 * @param array{base:?string,tracked:array<string,true>,changed:array<string,true>} $comparison Immutable source evidence.
 * @return ?string Prior contents, an empty string for a file absent from the base, or null outside the comparison delta.
 */
function ui_component_previous_source(string $root, string $path, array $comparison): ?string
{
    if ($comparison['base'] === null) {
        return null;
    }
    if (!isset($comparison['tracked'][$path])) {
        return '';
    }
    if (!isset($comparison['changed'][$path])) {
        return null;
    }
    $blob = source_git_read(['cat-file', 'blob', $comparison['base'] . ':' . $path], $root);
    if ($blob['status'] !== 0) {
        throw new RuntimeException("UI ownership comparison source is unavailable for $path.");
    }
    return $blob['stdout'];
}

$inventoryOption = $argv[1] ?? '';
$reportInventory = $inventoryOption === '--inventory' || str_starts_with($inventoryOption, '--inventory=');
$root = str_starts_with($inventoryOption, '--inventory=') ? substr($inventoryOption, strlen('--inventory=')) : dirname(__DIR__);
require_once $root . '/app/release_file_policy.php';
require_once $root . '/app/views/ui_components.php';
$registry = \Gallery\Views\view_ui_component_registry();
$sourcePaths = ui_component_source_paths($root);
$comparison = ui_component_comparison($root, str_starts_with($inventoryOption, '--inventory='));
$owners = [];
$findings = [];
$renderers = [];
$specializations = [];
$canonical = [];
$styleDirectory = 'public/assets/styles/';
$tokenPath = $styleDirectory . 'ui-tokens.css';
$tokenSource = file_get_contents("$root/$tokenPath");
preg_match_all('/(--ui-[\w-]+)\s*:/', $tokenSource, $sharedTokens);
$tokenOwners = array_fill_keys($sharedTokens[1], [$tokenPath]);
foreach ($registry as $family => $contract) {
    $file = $styleDirectory . $contract['stylesheet'];
    $owner = ['file' => $file, 'properties' => $contract['owned_declarations']];
    foreach ($contract['renderers'] as $renderer) {
        $renderers[$renderer] = $family;
    }
    foreach ($contract['passive_specimens'] ?? [] as $path => $specimens) {
        foreach ($specimens as $hook => $specimen) {
            if (($sourcePaths[$path]['kind'] ?? '') !== 'php' || trim($specimen['reason']) === ''
                || !is_file("$root/{$specimen['browser_fixture']}")
                || !isset($contract['rendered_parts'][$specimen['class']])) {
                $findings[] = "$path: $hook requires reviewed PHP scope, component and browser evidence reference";
            }
        }
    }
    foreach ($contract['specialized_consumers'] ?? [] as $path => $consumers) {
        foreach ($consumers as $identifier => $consumer) {
            if (($sourcePaths[$path]['scope'] ?? '') !== 'Web Gallery'
                || ($sourcePaths[$consumer['owner'] ?? '']['scope'] ?? '') !== 'Web Gallery'
                || trim($consumer['purpose'] ?? '') === '' || trim($consumer['reason'] ?? '') === ''
                || !is_file($root . '/' . ($consumer['browser_fixture'] ?? '')) || isset($specializations[$path][$identifier])) {
                $findings[] = "$path: $identifier requires unique production scope, owner, purpose, rationale and browser evidence reference";
                continue;
            }
            $specializations[$path][$identifier] = $family;
        }
    }
    foreach ([...$contract['classes'], ...$contract['css_aliases']] as $class) {
        $owners[$class] = $owner;
    }
    foreach ($contract['source_scope'] as $path => $hooks) {
        foreach ($hooks as $hook => $classes) {
            if (str_starts_with($hook, 'data-')) {
                $owners["[$hook]"] = $owner;
            }
        }
        $source = file_get_contents("$root/$path");
        foreach (ui_markup_findings(
            $source,
            $hooks,
            $family,
            $contract['classes'],
            $contract['states'],
            $contract['owned_declarations'],
            in_array($family, ['dialog', 'progress'], true),
            $contract['rendered_parts'] ?? [],
            $specializations[$path] ?? [],
        ) as $finding) {
            $findings[] = "$path: $finding";
        }
    }
    $css = file_get_contents("$root/$file");
    $componentSelectors = array_fill_keys(array_map(
        static fn (string $class): string => '.' . $class,
        $contract['classes'],
    ), true);
    $canonical[$family] = $owner + ['signatures' => array_filter(
        ui_component_css_appearance_signatures($css, $owner['properties']),
        static fn (array $selectors): bool => array_filter(
            $selectors,
            static fn (string $selector): bool => array_intersect_key(
                array_fill_keys(array_map('trim', explode(',', $selector)), true),
                $componentSelectors,
            ) !== [],
        ) !== [],
    )];
    preg_match_all('/var\((--ui-[\w-]+)/', $css, $usedTokens);
    if (array_diff($usedTokens[1], $contract['tokens']) || array_diff($contract['tokens'], $usedTokens[1])) {
        $findings[] = "$file: semantic token usage differs from the registry";
    }
    foreach ($contract['tokens'] as $token) {
        if (array_key_exists($token, $tokenOwners)) {
            continue;
        }
        $sources = array_map(
            static fn (string $path): string => str_contains($path, '/') ? $path : $styleDirectory . $path,
            $contract['token_sources'][$token] ?? [],
        );
        if ($sources === [] && str_starts_with($token, "--ui-$family-")
            && preg_match('/' . preg_quote($token, '/') . '\s*:/', $css)) {
            $sources = [$file];
        }
        if ($sources === []) {
            $findings[] = "$family: $token has no documented owner";
        }
        $tokenOwners[$token] = $sources;
    }
    foreach ($contract['js_scope'] ?? [] as $path => $fragments) {
        foreach (ui_builder_findings(file_get_contents("$root/$path"), $fragments) as $finding) {
            $findings[] = "$path: $finding";
        }
    }
}

$catalog = file_get_contents("$root/app/views/admin_component_catalog.php");
foreach (['feedback', 'progress', 'dialog'] as $family) {
    $contract = $registry[$family];
    if (!str_contains($catalog, '<' . match ($family) {
        'feedback' => 'p',
        'progress' => 'div',
        'dialog' => 'dialog',
    } . ' class="ui-' . $family)) {
        $findings[] = "Component catalog: no canonical $family example";
    }
    array_push($findings, ...ui_markup_findings(
        $catalog,
        [],
        $family,
        $contract['classes'],
        $contract['states'],
        $contract['owned_declarations'],
        in_array($family, ['dialog', 'progress'], true),
    ));
}

$cssSources = [];
$consumers = [];
$discoveryFindings = [];
foreach ($sourcePaths as $path => $metadata) {
    if ($metadata['scope'] !== 'Web Gallery') {
        continue;
    }
    $source = file_get_contents("$root/$path");
    if ($source === false) {
        throw new RuntimeException("Could not read Web UI source $path");
    }
    if ($metadata['kind'] === 'stylesheet') {
        $cssSources[$path] = $source;
        continue;
    }
    $markers = ui_component_source_markers($source, $metadata['kind'], $renderers);
    $usage = ui_component_inventory_rows($path, $markers, $registry, $source, $specializations[$path] ?? []);
    array_push($discoveryFindings, ...$usage['findings']);
    $priorSource = ui_component_previous_source($root, $path, $comparison);
    if ($priorSource !== null || isset($specializations[$path]) || str_contains($source, 'ui-specialization')
        || str_contains($source, 'uiSpecialization')) {
        $priorMarkers = $priorSource === null ? null : ui_component_source_markers($priorSource, $metadata['kind'], $renderers);
        if ($metadata['kind'] === 'javascript') {
            array_push($markers, ...ui_component_literal_builders($source));
            if ($priorMarkers !== null) {
                array_push($priorMarkers, ...ui_component_literal_builders($priorSource));
            }
        }
        array_push($discoveryFindings, ...ui_component_new_consumer_findings(
            $path, $markers, $priorMarkers, $specializations[$path] ?? [],
        ));
    }
    if ($reportInventory) {
        array_push($consumers, ...$usage['consumers']);
    }
}
// Inspect complete CSS blocks in Theme source strings. Dynamic values and
// selectors assembled across fragments are covered by browser cascade tests.
$themeSources = ['app/controllers/theme_assets.php', 'app/services/theme.php'];
foreach ($themeSources as $path) {
    $cssSources[$path] = '';
    foreach (token_get_all(file_get_contents("$root/$path")) as $token) {
        if (!is_array($token)) {
            continue;
        }
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $cssSources[$path] .= substr($token[1], 1, -1) . "\n";
        } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
            $cssSources[$path] .= $token[1] . "\n";
        }
    }
}
foreach ($cssSources as $file => $source) {
    array_push($findings, ...ui_component_appearance_findings($source, $owners, $file));
    array_push($findings, ...ui_token_findings($source, $tokenOwners, $file));
    if (isset($sourcePaths[$file])) {
        array_push($findings, ...ui_component_duplicate_appearance_findings($source, $file, $canonical));
    }
}
// Keep the historic public notice rule at its owner while other legacy
// notice consumers retain their scoped presentation until migration.
array_push($findings, ...ui_component_appearance_findings(
    $cssSources[$styleDirectory . 'public.css'],
    ['notice' => ['file' => $styleDirectory . 'ui-feedback.css', 'properties' => $registry['feedback']['owned_declarations']]],
    $styleDirectory . 'public.css',
));
array_push($findings, ...$discoveryFindings);
if ($reportInventory) {
    $classificationCounts = array_count_values(array_map(
        static fn (array $row): string => $row['classification'] ?? 'Needs review',
        $consumers,
    ));
    ksort($classificationCounts, SORT_STRING);
    echo json_encode([
        'sources' => $sourcePaths,
        'comparison_base' => $comparison['base'],
        'theme_stylesheet_generators' => $themeSources,
        'family_verification' => array_map(
            static fn (array $contract): array => $contract['verification'],
            $registry,
        ),
        'named_specializations' => array_filter(array_map(
            static fn (array $contract): array => $contract['specialized_consumers'] ?? [],
            $registry,
        )),
        'counts' => $classificationCounts,
        'consumers' => $consumers,
        'findings' => $findings,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
$assets = "$root/public/assets/gallery-modules";
$upload = file_get_contents("$assets/admin-browser-upload.js");
$coreProgress = file_get_contents("$assets/admin-core.js");
array_push($findings, ...ui_admin_upload_progress_findings($upload, $coreProgress));
$panel = file_get_contents("$assets/admin-side-panel.js");
if (!str_contains($panel, 'configureBrowserUploadProgress(progress, mountedBrowserUpload)')) {
    $findings[] = 'admin-side-panel.js: preserve the mounted upload recovery scope';
}

$feedback = $registry['feedback'];
$feedbackHook = ['data-admin-settings-changes' => 'ui-feedback'];
$validFeedback = '<p class="ui-feedback" data-admin-settings-changes data-ui-state="info" style="margin:0">';
if (ui_markup_findings(
    $validFeedback,
    $feedbackHook,
    'feedback',
    $feedback['classes'],
    $feedback['states'],
    $feedback['owned_declarations'],
) !== []) {
    $findings[] = 'Usage contract rejected canonical markup with layout-only inline styling';
}
foreach ([
    '<p class="notice" data-admin-settings-changes data-ui-state="info">',
    '<p class="ui-feedback ui-feedback--urgent" data-admin-settings-changes data-ui-state="info">',
    '<p class="ui-feedback" data-admin-settings-changes data-ui-state="unknown">',
    '<p class="ui-feedback" data-admin-settings-changes data-ui-state="info" style="color:red">',
] as $invalid) {
    if (ui_markup_findings(
        $invalid,
        $feedbackHook,
        'feedback',
        $feedback['classes'],
        $feedback['states'],
        $feedback['owned_declarations'],
    ) === []) {
        $findings[] = "Usage contract accepted negative probe $invalid";
    }
}
$competingCss = '[data-admin-settings-feedback] { color: red; }'
    . '@media (forced-colors: active) { .gallery-download-dialog::backdrop { background: red; } }'
    . '.screen :where(a, :is(.ui-button, .screen .ui-field__control)) { background: red; }';
$composedCss = '.ui-field .specialized-meter { border: thin solid; }'
    . '.ui-field { grid-column: 2; }'
    . 'input:where(:not(.ui-field__control)) { background: white; }'
    . '.specialized-meter:has(.ui-button) { border: thin solid; }';
$invalidUpload = str_replace("bar.className = 'ui-progress__bar ui-progress__bar--compact'", "bar.className = 'custom-progress'", $upload);
$invalidCoreProgress = str_replace('class="ui-progress__bar"', 'class="custom-progress"', $coreProgress);
$progress = $registry['progress'];
$unregisteredProgress = ui_markup_findings(
    '<progress aria-label="Transfer">',
    [],
    'progress',
    $progress['classes'],
    $progress['states'],
    $progress['owned_declarations'],
    true,
);
if (count(ui_component_appearance_findings($competingCss, $owners, 'feature.css')) !== 4
    || ui_component_appearance_findings($composedCss, $owners, 'feature.css') !== []
    || ui_admin_upload_progress_findings($invalidUpload, $coreProgress) === []
    || ui_admin_upload_progress_findings($upload, $invalidCoreProgress) === []
    || $unregisteredProgress === []) {
    $findings[] = 'Component ownership or dynamic usage contract failed its scope probes';
}

$contentProbes = [
    'chip' => [
        'hooks' => ['.tag' => 'ui-chip'],
        'valid' => '<a class="tag ui-chip ui-chip--link" href="/tag/shore">Shore</a>',
        'invalid' => [
            '<a class="tag" href="/tag/shore">Shore</a>',
            '<a class="tag ui-chip ui-chip--link ui-chip--other" href="/tag/shore">Shore</a>',
            '<span class="tag ui-chip ui-chip--link">Shore</span>',
            '<button class="tag ui-chip-pill" type="button">Shore</button>',
            '<span class="tag ui-chip ui-chip--metadata" style="--ui-chip-public-text:red">Shore</span>',
        ],
    ],
    'tabs' => [
        'hooks' => ['data-admin-tab-target' => 'ui-tabs__item'],
        'valid' => '<button class="ui-tabs__item is-active" role="tab" aria-controls="details" aria-selected="true" data-admin-tab-target>',
        'invalid' => [
            '<button class="ui-tabs__item is-active" role="tab" aria-controls="details" aria-selected="false" data-admin-tab-target>',
            '<span class="ui-tabs__item" role="tab" aria-controls="details" aria-selected="true" data-admin-tab-target>',
            '<button class="ui-tabs__item" aria-controls="details" aria-selected="true" data-admin-tab-target>',
        ],
    ],
    'switch' => [
        'hooks' => ['data-preference' => 'ui-switch'],
        'valid' => '<input type="checkbox" class="ui-switch" data-preference>',
        'invalid' => ['<input type="radio" class="ui-switch" data-preference>'],
    ],
];
foreach ($contentProbes as $family => $probe) {
    $contract = $registry[$family];
    foreach ([$probe['valid'], ...$probe['invalid']] as $index => $markup) {
        $violations = ui_markup_findings(
            $markup,
            $probe['hooks'],
            $family,
            $contract['classes'],
            $contract['states'],
            $contract['owned_declarations'],
            false,
            $contract['rendered_parts'],
        );
        if (($violations === []) !== ($index === 0)) {
            $findings[] = "Unexpected $family contract result for $markup";
        }
    }
}
$chipBuilderPath = 'public/assets/gallery-modules/tag-suggestions.js';
$chipBuilder = file_get_contents("$root/$chipBuilderPath");
$invalidChipBuilder = str_replace("button.className = 'ui-chip-suggestions__option'", "button.className = 'local-option'", $chipBuilder);
if (ui_builder_findings($invalidChipBuilder, $registry['chip']['js_scope'][$chipBuilderPath]) === []
    || ui_token_findings('.ui-chip { --ui-chip-public-text: red; }', $tokenOwners, 'feature.css') === []
    || ui_component_appearance_findings('.admin-tag-row { background: white; }', $owners, 'feature.css') === []) {
    $findings[] = 'Navigation and content ownership must reject competing tokens, appearance and dynamic markup';
}

$newPhp = <<<'PHP'
    <?php
    echo '<button class="ui-button">Canonical action</button>';
    echo '<button data-admin-settings-reset>Reset without canonical action</button>';
    echo '<span class="ui-button">Incorrect native element</span>';
    echo '<p data-ui-state="saving">Unowned component state</p>';
    echo '<button>Check native media action separately</button>';
    echo '<nav class="ui-navigation" aria-labelledby="sidebar-group"><a class="ui-navigation__link" href="/">Home</a></nav>';
    echo '<span class="ui-navigation__link">Incorrect native destination</span>';
    echo '<th class="ui-table__row-heading" scope="row">Gallery</th>';
    echo '<th class="ui-table__row-heading" scope="col">Wrong table heading scope</th>';
    echo '<dialog aria-label="Preferences">Local dialog</dialog>';
    echo '<dialog class="ui-dialog" aria-label="Preferences">Shared dialog</dialog>';
    echo '<aside role="dialog" aria-label="Drawer">Drawer</aside>';
    PHP;
$newJs = <<<'JS'
    const action = document.createElement('button');
    action.className = 'ui-button--invented';
    transfer.innerHTML = '<progress aria-label="Transfer"></progress>';
    summary.innerHTML = '<progress class="ui-progress__bar" aria-label="Transfer"></progress>';
    JS;
$newPhpUsage = ui_component_inventory_rows(
    'app/views/new_workspace.php',
    ui_component_source_markers($newPhp, 'php', $renderers),
    $registry,
);
$newJsUsage = ui_component_inventory_rows(
    'public/assets/new_workspace.js',
    ui_component_source_markers($newJs, 'javascript', $renderers),
    $registry,
);
if ($newPhpUsage['findings'] !== [
    'app/views/new_workspace.php:3: data-admin-settings-reset requires ui-button ui-button--quiet',
    'app/views/new_workspace.php:4: Unexpected <span> for ui-button',
    'app/views/new_workspace.php:5: data-ui-state requires its registered feedback, progress or badge component',
    'app/views/new_workspace.php:8: Unexpected <span> for ui-navigation__link',
    'app/views/new_workspace.php:8: ui-navigation__link requires href="',
    'app/views/new_workspace.php:10: ui-table__row-heading requires scope="row"',
    'app/views/new_workspace.php:11: Native <dialog> requires ui-dialog in the scoped source',
] || $newJsUsage['findings'] !== [
    'public/assets/new_workspace.js:2: Unknown button class ui-button--invented',
    'public/assets/new_workspace.js:3: Native <progress> requires ui-progress__bar in the scoped source',
]
    || !in_array('Canonical', array_column($newPhpUsage['consumers'], 'classification'), true)
    || !in_array(null, array_column($newJsUsage['consumers'], 'classification'), true)) {
    $findings[] = 'Discovery failed to distinguish registered usage and native candidates outside explicit source scopes';
}

$ordinaryControlsPath = 'app/views/extra_controls.php';
$existingControls = <<<'PHP'
    <?php
    echo '<button type="submit" class="legacy-submit">Save</button>';
    PHP;
$changedControls = $existingControls . <<<'PHP'

    echo '<input type="search" name="query">';
    echo '<button type="submit" class="ui-button" style="margin:0">Search</button>';
    PHP;
$existingMarkers = ui_component_source_markers($existingControls, 'php', $renderers);
$changedMarkers = ui_component_source_markers($changedControls, 'php', $renderers);
$newControls = ui_component_new_consumer_findings($ordinaryControlsPath, $changedMarkers, $existingMarkers, []);
if (count($newControls) !== 1 || !str_contains($newControls[0], 'new <input> markup')) {
    $findings[] = 'The comparison must reject an added ordinary field and admit a shared action with layout-only styling';
}

$dynamicProducerPath = 'public/assets/extra_controls.js';
$dynamicControls = <<<'JS'
    const apply = document.createElement('button');
    apply.className = 'local-action';
    toolbar.append(apply);
    const search = document.createElement('button');
    search.classList.add('ui-button', 'ui-button--quiet');
    toolbar.append(search);
    const reset = document.createElement('button');
    toolbar.append(reset);
    // search.className = 'local-action';
    JS;
$newBuilders = ui_component_new_consumer_findings(
    $dynamicProducerPath, ui_component_literal_builders($dynamicControls), [], [],
);
if (count($newBuilders) !== 2 || !str_contains($newBuilders[0], ':1: new <button> DOM builder')
    || !str_contains($newBuilders[1], ':7: new <button> DOM builder')) {
    $findings[] = 'The independent constructor check must reject both local and unstyled new DOM actions';
}

$specializedBuilder = <<<'JS'
    const documentViewer = document.createElement('dialog');
    documentViewer.className = 'special-presentation';
    documentViewer.dataset.uiSpecialization = 'fixture-document-viewer';
    JS;
$specializedMarkers = ui_component_literal_builders($specializedBuilder);
$unregistered = ui_component_new_consumer_findings($dynamicProducerPath, $specializedMarkers, [], []);
$registered = ['fixture-document-viewer' => 'dialog'];
if (count($unregistered) !== 1 || !str_contains($unregistered[0], 'unregistered, mismatched or repeated specialization')
    || ui_component_new_consumer_findings($dynamicProducerPath, $specializedMarkers, [], $registered) !== []
    || ui_component_new_consumer_findings($dynamicProducerPath, [], [], $registered) === []) {
    $findings[] = 'A named DOM specialization must have one matching reviewed producer and cannot waive another control';
}

$duplicateBody = array_key_first($canonical['button']['signatures']);
if ($duplicateBody === null || ui_component_duplicate_appearance_findings(
    '.new-local-action { ' . $duplicateBody . '; }',
    'public/assets/styles/feature.css',
    $canonical,
) !== ['public/assets/styles/feature.css: .new-local-action duplicates button appearance from public/assets/styles/ui-button.css']
    || ui_component_duplicate_appearance_findings('.new-local-action { grid-column:2; color:var(--ink); }', 'feature.css', $canonical) !== []) {
    $findings[] = 'The appearance comparison must reject a copied canonical rule and admit unrelated feature layout';
}

$button = $registry['button'];
$inlineAppearance = ui_markup_findings(
    '<button class="ui-button" style = "background: red">Submit</button>',
    [], 'button', $button['classes'], $button['states'], $button['owned_declarations'],
);
$inlineData = ui_markup_findings(
    '<button class="ui-button" data-style="background: red" style="grid-column:2">Submit</button>',
    [], 'button', $button['classes'], $button['states'], $button['owned_declarations'],
);
if ($inlineAppearance !== ['Inline appearance override for button'] || $inlineData !== []) {
    $findings[] = 'An inline appearance declaration must fail while independent data and layout remain valid';
}

$previewSpecimenPath = 'app/views/admin_theme.php';
$previewSpecimenProbe = <<<'PHP'
    <?php
    function view_render_admin_theme_live_preview(): void
    {
        echo '<span class="theme-preview-link ui-button">Read-only preview</span>';
    }
    function copy_preview_link_as_action(): void
    {
        echo '<span class="theme-preview-link ui-button" tabindex="0">Wrong renderer and focusable</span>';
    }
    PHP;
$previewSpecimenUsage = ui_component_inventory_rows(
    $previewSpecimenPath,
    ui_component_source_markers($previewSpecimenProbe, 'php', $renderers),
    $registry,
    $previewSpecimenProbe,
);
if (array_column($previewSpecimenUsage['consumers'], 'classification') !== ['Specialized', 'Canonical']
    || $previewSpecimenUsage['findings'] !== [
        'app/views/admin_theme.php:8: .theme-preview-link requires its reviewed passive span within view_render_admin_theme_live_preview',
        'app/views/admin_theme.php:8: Unexpected <span> for ui-button',
    ]) {
    $findings[] = 'The scope of a passive preview specimen must exclude interactive markup and other renderers';
}
if ($findings !== []) {
    throw new RuntimeException(implode("\n", $findings));
}
echo "Shared UI component CSS ownership and source usage checks passed.\n";
