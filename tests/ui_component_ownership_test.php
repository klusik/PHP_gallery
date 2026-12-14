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
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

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
        // Dynamic selector functions are checked in the browser cascade.
        // Match direct final compounds here, including explicit data hooks.
        $literal = preg_replace(
            '~(?<group>\((?:[^()]++|(?&group))*\))~',
            '',
            $selectors,
        );
        foreach (explode(',', (string) $literal) as $selector) {
            preg_match_all('/(?:[^\s>+~\[]|\[[^\]]*\])+/', trim($selector), $compounds);
            $target = end($compounds[0]) ?: '';
            preg_match_all('/\.([\w-]+)|\[([\w-]+)/', $target, $hooks, PREG_SET_ORDER);
            foreach ($hooks as $hook) {
                $name = $hook[1] !== '' ? $hook[1] : '[' . $hook[2] . ']';
                if (!isset($owners[$name]) || $owners[$name]['file'] === $file) {
                    continue;
                }
                $property = ui_owned_declaration($body, $owners[$name]['properties']);
                if ($property !== null) {
                    $findings[] = "$file: $name uses $property outside {$owners[$name]['file']}";
                }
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
 * Check directly authored HTML opening tags, including concatenated PHP strings.
 * Dynamic values and complete DOM relationships are covered by rendered tests.
 * @param string $source PHP or HTML containing literal opening tags.
 * @param array<string,string> $hooks Stable hook expressions mapped to required classes.
 * @param string $family Component family identifier.
 * @param list<string> $classes All allowed canonical family classes.
 * @param list<string> $states Supported explicit state values.
 * @param list<string> $properties Owned appearance declarations.
 * @param bool $requireNative Whether each native tag in this audited source uses the family.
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
): array {
    $source = preg_replace("~'\s*\.\s*'~", '', $source) ?? $source;
    preg_match_all('/<([a-z][\w-]*)\b([^<>]*)/i', $source, $tags, PREG_SET_ORDER);
    $findings = [];
    $seen = [];
    foreach ($tags as [, $tag, $attributes]) {
        preg_match('/\bclass="([\w\s-]+)"/', $attributes, $classValue);
        $actual = preg_split('/\s+/', trim($classValue[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $nativeClass = match ([$family, strtolower($tag)]) {
            ['dialog', 'dialog'] => 'ui-dialog',
            ['progress', 'progress'] => 'ui-progress__bar',
            default => null,
        };
        if ($requireNative && $nativeClass !== null && !in_array($nativeClass, $actual, true)) {
            $findings[] = "Native <$tag> requires $nativeClass in the scoped source";
        }
        $active = array_intersect($actual, $classes) !== [];
        foreach ($hooks as $hook => $required) {
            if (!preg_match('/\s' . preg_quote($hook, '/') . '(?![\w-])/', $attributes)) {
                continue;
            }
            $seen[$hook] = true;
            $active = true;
            if (array_diff(explode(' ', $required), $actual) !== []) {
                $findings[] = "$hook requires $required";
            }
        }
        foreach ($actual as $class) {
            if (preg_match('/^ui-' . preg_quote($family, '/') . '(?:--|__)/', $class)
                && !in_array($class, $classes, true)) {
                $findings[] = "Unknown $family class $class";
            }
        }
        if (!$active) {
            continue;
        }
        if (($family === 'dialog' && in_array('ui-dialog', $actual, true) && $tag !== 'dialog')
            || ($family === 'progress' && in_array('ui-progress__bar', $actual, true) && $tag !== 'progress')) {
            $findings[] = "Unexpected <$tag> for $family";
        }
        if (in_array($family, ['feedback', 'progress'], true) && in_array("ui-$family", $actual, true)) {
            if (!str_contains($attributes, 'data-ui-state="')
                || (preg_match('/\bdata-ui-state="([\w-]*)"/', $attributes, $state)
                    && !in_array($state[1], $states, true))) {
                $findings[] = "$family requires a supported data-ui-state";
            }
        }
        if (preg_match('/\bstyle=(["\'])(.*?)\1/s', $attributes, $style)
            && ui_owned_declaration($style[2], $properties) !== null) {
            $findings[] = "Inline appearance override for $family";
        }
    }
    foreach (array_diff_key($hooks, $seen) as $hook => $required) {
        $findings[] = "Missing $hook ($required)";
    }
    return $findings;
}

/**
 * Check the explicit canonical branches in the mounted upload component builder.
 * @param string $source Upload JavaScript module containing the element assignments.
 * @return list<string> Missing canonical branches or unexpected literal classes.
 */
function ui_mounted_upload_findings(string $source): array
{
    $required = [
        "meter.className = enabled ? 'ui-progress__bar'",
        "message.className = enabled ? 'ui-feedback ui-feedback--notice'",
        "wrapper.className = 'ui-progress'",
        "const bar = document.createElement('progress')",
        "bar.className = canonical ? 'ui-progress__bar'",
        "if (canonical) row.classList.add('ui-progress')",
        'meter.parentElement.dataset.uiState = state',
        'message.dataset.uiState = feedbackState[state]',
    ];
    $findings = [];
    foreach ($required as $fragment) {
        if (!str_contains($source, $fragment)) {
            $findings[] = "Mounted upload builder missing $fragment";
        }
    }
    return $findings;
}

$root = dirname(__DIR__);
require_once $root . '/app/views/ui_components.php';
$registry = \Gallery\Views\view_ui_component_registry();
$owners = [];
$findings = [];
foreach ($registry as $family => $contract) {
    $file = $contract['stylesheet'];
    $owner = ['file' => $file, 'properties' => $contract['owned_declarations']];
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
        ) as $finding) {
            $findings[] = "$path: $finding";
        }
    }
    $css = file_get_contents("$root/public/assets/styles/$file");
    preg_match_all('/var\((--ui-[\w-]+)/', $css, $usedTokens);
    if (array_diff($usedTokens[1], $contract['tokens']) || array_diff($contract['tokens'], $usedTokens[1])) {
        $findings[] = "$file: semantic token usage differs from the registry";
    }
}

$styleDirectory = "$root/public/assets/styles/";
$tokenSource = file_get_contents($styleDirectory . 'ui-tokens.css');
preg_match_all('/(--ui-[\w-]+)\s*:/', $tokenSource, $sharedTokens);
foreach ($registry as $family => $contract) {
    foreach (array_diff($contract['tokens'], $sharedTokens[1]) as $token) {
        $findings[] = "$family: $token is missing from ui-tokens.css";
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
foreach (glob($styleDirectory . '*.css') ?: [] as $path) {
    $cssSources[basename($path)] = file_get_contents($path);
}
// Inspect complete CSS blocks in Theme source strings. Dynamic values and
// selectors assembled across fragments are covered by browser cascade tests.
foreach (['app/controllers/theme_assets.php', 'app/services/theme.php'] as $path) {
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
    if ($file !== 'ui-tokens.css') {
        preg_match_all('/(--ui-[\w-]+)\s*:/', $source, $declaredTokens);
        foreach (array_intersect($sharedTokens[1], $declaredTokens[1]) as $duplicate) {
            $findings[] = "$file: $duplicate is declared outside ui-tokens.css";
        }
    }
}
// Keep the historic public notice rule at its owner while other legacy
// notice consumers retain their scoped presentation until migration.
array_push($findings, ...ui_component_appearance_findings(
    $cssSources['public.css'],
    ['notice' => ['file' => 'ui-feedback.css', 'properties' => $registry['feedback']['owned_declarations']]],
    'public.css',
));
$assets = "$root/public/assets/gallery-modules";
$upload = file_get_contents("$assets/admin-browser-upload.js");
array_push($findings, ...ui_mounted_upload_findings($upload));
$panel = file_get_contents("$assets/admin-side-panel.js");
if (!str_contains($panel, 'configureBrowserUploadProgress(progress, mountedBrowserUpload)')) {
    $findings[] = 'admin-side-panel.js: mounted upload must activate canonical presentation';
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
    . '@media (forced-colors: active) { .gallery-download-dialog::backdrop { background: red; } }';
$composedCss = '.ui-field .specialized-meter { border: thin solid; }'
    . '.ui-field { grid-column: 2; }'
    . 'input:where(:not(.ui-field__control)) { background: white; }';
$invalidUpload = str_replace("wrapper.className = 'ui-progress'", "wrapper.className = 'custom-progress'", $upload);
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
if (count(ui_component_appearance_findings($competingCss, $owners, 'feature.css')) !== 2
    || ui_component_appearance_findings($composedCss, $owners, 'feature.css') !== []
    || ui_mounted_upload_findings($invalidUpload) === []
    || $unregisteredProgress === []) {
    $findings[] = 'Component ownership or dynamic usage contract failed its scope probes';
}
if ($findings !== []) {
    throw new RuntimeException(implode("\n", $findings));
}
echo "Shared UI component CSS ownership and source usage checks passed.\n";
