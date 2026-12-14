<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/ui_component_ownership_test.php
 * Module Type: Source Contract Test
 * Purpose: Enforce appearance ownership for canonical Phase 3A components.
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
 * @param array<string,string> $owners Literal class names mapped to their owning stylesheet filename.
 * @param string $file Stylesheet filename under the shared style directory.
 * @return list<string> One finding per rule naming the unexpected class and property.
 */
function ui_component_appearance_findings(string $css, array $owners, string $file): array
{
    // Ignore comments and quoted CSS strings before identifying leaf rules.
    $source = preg_replace('~/\*.*?\*/|"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'~s', '', $css);
    preg_match_all('~([^{}]+)\{([^{}]*)\}~', (string) $source, $rules, PREG_SET_ORDER);
    $findings = [];
    foreach ($rules as [, $selectors, $body]) {
        if (!preg_match(
            '~(?:^|;)\s*((?:background|border|outline|font)(?:-[\w-]+)?|color|box-shadow|backdrop-filter|line-height)\s*:~i',
            $body,
            $visual,
        )) {
            continue;
        }
        // Pseudo-class arguments and attribute selectors are conditions. Inspect
        // the literal class in the final compound, not its ancestor or negation.
        $literal = preg_replace('~\[[^\]]*\]|(?<group>\((?:[^()]++|(?&group))*\))~', '', $selectors);
        foreach (explode(',', (string) $literal) as $selector) {
            $compounds = preg_split('/[\s>+~]+/', trim($selector));
            $target = $compounds === false ? '' : (string) end($compounds);
            preg_match_all('/\.([\w-]+)/', $target, $classes);
            foreach ($classes[1] as $class) {
                if (isset($owners[$class]) && $owners[$class] !== $file) {
                    $findings[] = "$file: .$class uses {$visual[1]} outside {$owners[$class]}";
                }
            }
        }
    }
    return $findings;
}

$owners = [];
foreach ([
    'ui-field.css' => ['ui-field', 'ui-field__label', 'ui-field__control', 'ui-field__description', 'ui-field__feedback'],
    'ui-surface.css' => ['ui-surface', 'ui-surface--flat', 'ui-surface--subtle', 'ui-surface--translucent', 'ui-surface--elevated', 'ui-surface--media', 'admin-gallery-identity-card'],
    'ui-help.css' => ['ui-help', 'ui-help__trigger', 'ui-help__panel'],
    'ui-disclosure.css' => ['ui-disclosure', 'ui-disclosure__summary', 'ui-disclosure__body', 'admin-content-translations'],
] as $owner => $classes) {
    foreach ($classes as $class) {
        $owners[$class] = $owner;
    }
}

$owningSelectors = '.editor .ui-field__control:focus-visible { outline: none; }';
$composedSelectors = '.editor .ui-field { grid-column: 2; }'
    . '.ui-surface .specialized-meter { border: thin solid; }'
    . '.legacy input:where(:not(.ui-field__control)) { background: white; }';
if (count(ui_component_appearance_findings($owningSelectors, $owners, 'feature.css')) !== 1
    || ui_component_appearance_findings($composedSelectors, $owners, 'feature.css') !== []) {
    throw new RuntimeException('Component ownership contract failed its scope probes.');
}

$styleDirectory = dirname(__DIR__) . '/public/assets/styles/';
$tokenSource = file_get_contents($styleDirectory . 'ui-tokens.css');
if ($tokenSource === false) {
    throw new RuntimeException('Cannot read semantic token owner.');
}
preg_match_all('/(--ui-[\w-]+)\s*:/', $tokenSource, $sharedTokens);
$findings = [];
foreach (glob($styleDirectory . '*.css') ?: [] as $path) {
    $file = basename($path);
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException("Cannot read $path.");
    }
    array_push($findings, ...ui_component_appearance_findings($source, $owners, $file));
    if ($file !== 'ui-tokens.css') {
        preg_match_all('/(--ui-[\w-]+)\s*:/', $source, $declaredTokens);
        foreach (array_intersect($sharedTokens[1], $declaredTokens[1]) as $duplicate) {
            $findings[] = "$file: $duplicate is declared outside ui-tokens.css";
        }
    }
}
if ($findings !== []) {
    throw new RuntimeException(implode("\n", $findings));
}
echo "Shared UI component CSS ownership checks passed.\n";
