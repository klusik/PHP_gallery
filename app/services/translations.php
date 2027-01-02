<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/translations.php
 * Module Type: Service Module
 *
 * Purpose:
 *   Provides the application translation layer for user-facing text.
 *
 * Responsibilities:
 *   - Resolve the active language for the current request
 *   - Load JSON and legacy PHP language files from app/lang
 *   - Keep English as the canonical default and fallback language
 *   - Restrict selectable languages to the maintained English/Czech/German/Swedish set
 *   - Return translated strings with safe fallback behavior
 *   - Record admin-visible diagnostics for missing translation keys
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * @phpstan-type TranslationCatalogValue string|int|float|bool|null|
 *     list<TranslationCatalogValue>|array<string,TranslationCatalogValue>
 * @phpstan-type TranslationCatalog array<array-key,TranslationCatalogValue>
 * @phpstan-type TranslationCatalogChunks list<TranslationCatalog>
 *
 * Last Updated:
 *   2026-08-13
 */

declare(strict_types=1);

namespace Gallery\Services;

require_once dirname(__DIR__) . '/session_context.php';

use function Gallery\Core\cms_config;
use function Gallery\Core\current_user;
use function Gallery\Core\session_context_get;
use function Gallery\Core\session_context_remove;
use function Gallery\Core\session_context_set;

/**
 * Name the legacy language-preference cookie shared with Admin language state.
 * Type: string. Units: cookie name. Scope: application language preference.
 * Consumers: public and administrator cookie intent builders.
 * Rationale: Preserve compatibility with callers that read the legacy cookie.
 */
const CMS_LANGUAGE_COOKIE = 'cms_language';

/**
 * Name the cookie carrying the administrator language preference.
 * Type: string. Units: cookie name. Scope: administrator language preference.
 * Consumers: administrator cookie intent builder.
 * Rationale: Keep Admin preference isolated while retaining its current key.
 */
const CMS_ADMIN_LANGUAGE_COOKIE = 'cms_admin_language';

/**
 * Name the cookie carrying the visitor's public language preference.
 * Type: string. Units: cookie name. Scope: public visitor language preference.
 * Consumers: public-language cookie intent and normalization helpers.
 * Rationale: Keep visitor preference distinct from administrator language.
 */
const CMS_PUBLIC_LANGUAGE_COOKIE = 'cms_public_language';

/**
 * Define the language codes exposed by the language selection helpers.
 * Type: list<string>. Units: ISO 639-1 language codes. Scope: installed UI.
 * Consumers: normalization, availability checks, and public selector options.
 * Rationale: These are the four catalogs maintained by this installation.
 */
const CMS_SELECTABLE_LANGUAGES = ['en', 'cs', 'de', 'sv'];

/**
 * Name the setting that controls the public language selector.
 * Type: string. Units: app-setting key. Scope: public UI preference.
 * Consumers: selector enablement reads and writes.
 * Rationale: Keep the persisted setting key stable across requests.
 */
const CMS_PUBLIC_LANGUAGE_SELECTOR_ENABLED_KEY = 'public_language_selector_enabled';

/**
 * Name the setting storing languages enabled in the public selector.
 * Type: string. Units: app-setting key. Scope: public UI preference.
 * Consumers: selector language configuration reads and writes.
 * Rationale: Keep the persisted setting key stable across requests.
 */
const CMS_PUBLIC_LANGUAGE_SELECTOR_LANGUAGES_KEY = 'public_language_selector_languages';

/**
 * Name the setting storing the public language selector's visual preset.
 * Type: string. Units: app-setting key. Scope: public UI preference.
 * Consumers: selector design configuration reads and writes.
 * Rationale: Keep the persisted setting key stable across requests.
 */
const CMS_PUBLIC_LANGUAGE_SELECTOR_DESIGN_KEY = 'public_language_selector_design';

/**
 * Return the five stable selector preset definitions and their complete defaults.
 *
 * @return array<string,array<string,mixed>> Presets keyed by architecture identifier.
 */
function translation_public_language_selector_design_presets(): array
{
    $base = [
        'use_theme_colors' => false,
        'container_bg' => '#fffaf0',
        'text_color' => '#2d2118',
        'border_color' => '#1d4ed8',
        'active_bg' => '#2563eb',
        'active_text' => '#fffdf8',
        'hover_bg' => '#dbeafe',
        'focus_color' => '#93c5fd',
        'selector_padding_x' => 0,
        'selector_padding_y' => 0,
        'selector_margin' => 0,
        'gap' => 5,
        'button_padding_x' => 8,
        'button_padding_y' => 5,
        'border_width' => 1,
        'border_style' => 'solid',
        'selector_radius' => 0,
        'button_radius' => 9,
        'flag_width' => 20,
        'flag_height' => 15,
        'font_size' => 11,
    ];
    return [
        'classic' => array_replace($base, [
            'label' => 'Classic',
            'use_theme_colors' => true,
        ]),
        'solid_pills' => array_replace($base, [
            'label' => 'Solid pills',
            'container_bg' => '#e2e8f0',
            'text_color' => '#0f172a',
            'border_color' => '#cbd5e1',
            'active_bg' => '#0f766e',
            'hover_bg' => '#ccfbf1',
            'focus_color' => '#2dd4bf',
            'selector_padding_x' => 6,
            'selector_padding_y' => 6,
            'selector_radius' => 999,
            'button_radius' => 999,
        ]),
        'outline' => array_replace($base, [
            'label' => 'Outline',
            'container_bg' => '#ffffff',
            'text_color' => '#1e3a8a',
            'border_color' => '#3b82f6',
            'active_bg' => '#eff6ff',
            'active_text' => '#1d4ed8',
            'hover_bg' => '#dbeafe',
            'focus_color' => '#60a5fa',
            'gap' => 7,
            'button_radius' => 6,
        ]),
        'soft_cards' => array_replace($base, [
            'label' => 'Soft cards',
            'container_bg' => '#f5f3ff',
            'text_color' => '#4c1d95',
            'border_color' => '#ddd6fe',
            'active_bg' => '#7c3aed',
            'hover_bg' => '#ede9fe',
            'focus_color' => '#a78bfa',
            'selector_padding_x' => 8,
            'selector_padding_y' => 8,
            'gap' => 8,
            'button_padding_x' => 10,
            'button_padding_y' => 8,
            'selector_radius' => 14,
            'button_radius' => 10,
        ]),
        'minimal' => array_replace($base, [
            'label' => 'Minimal',
            'container_bg' => '#ffffff',
            'text_color' => '#334155',
            'border_color' => '#94a3b8',
            'active_bg' => '#ffffff',
            'active_text' => '#0f172a',
            'hover_bg' => '#f1f5f9',
            'focus_color' => '#475569',
            'gap' => 10,
            'button_padding_x' => 3,
            'button_padding_y' => 3,
            'border_width' => 0,
            'button_radius' => 0,
            'font_size' => 12,
        ]),
    ];
}

/**
 * Return the complete canonical selector design configuration.
 *
 * @return array<string,mixed> Default global choices and per-preset values.
 */
function translation_public_language_selector_design_defaults(): array
{
    return [
        'preset' => 'classic',
        'show_flags' => true,
        'show_codes' => true,
        'show_names' => false,
        'orientation' => 'wrap',
        'density' => 'comfortable',
        'alignment' => 'start',
        'active_style' => 'filled',
        'presets' => translation_public_language_selector_design_presets(),
    ];
}

/**
 * Return validation bounds for numeric selector design fields.
 *
 * @return array<string,array{0:int,1:int}> Inclusive minimum and maximum values.
 */
function translation_public_language_selector_design_numeric_bounds(): array
{
    return [
        'selector_padding_x' => [0, 40],
        'selector_padding_y' => [0, 40],
        'selector_margin' => [0, 64],
        'gap' => [0, 32],
        'button_padding_x' => [0, 32],
        'button_padding_y' => [0, 24],
        'border_width' => [0, 8],
        'selector_radius' => [0, 999],
        'button_radius' => [0, 999],
        'flag_width' => [12, 48],
        'flag_height' => [9, 36],
        'font_size' => [9, 24],
    ];
}

/**
 * Normalize an untrusted selector design configuration against canonical defaults.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value An array may provide `preset` (string), `show_flags`, `show_codes`, and `show_names` (filterable boolean values), layout strings `orientation`, `density`, `alignment`, and `active_style`, plus `presets` keyed by preset name. Each preset may provide color strings, `*_transparent` truthy flags, bounded numeric fields, `use_theme_colors`, and `border_style`. Unknown or invalid fields retain canonical defaults; non-array input returns the complete defaults.
 * @return array{preset:string,show_flags:bool,show_codes:bool,show_names:bool,orientation:string,density:string,alignment:string,active_style:string,presets:array<string,array<string,bool|int|string>>} Complete normalized selector design with five preset configurations.
 */
function translation_public_language_selector_design_normalize(mixed $value): array
{
    $defaults = translation_public_language_selector_design_defaults();
    if (!is_array($value)) {
        return $defaults;
    }
    $preset = (string) ($value['preset'] ?? 'classic');
    $defaults['preset'] = isset($defaults['presets'][$preset])
        ? $preset
        : 'classic';
    foreach (['show_flags', 'show_codes', 'show_names'] as $field) {
        if (array_key_exists($field, $value)) {
            $normalizedBoolean = filter_var(
                $value[$field],
                FILTER_VALIDATE_BOOL,
                FILTER_NULL_ON_FAILURE,
            );
            if ($normalizedBoolean !== null) {
                $defaults[$field] = $normalizedBoolean;
            }
        }
    }
    if (
        !$defaults['show_flags']
        && !$defaults['show_codes']
        && !$defaults['show_names']
    ) {
        $defaults['show_codes'] = true;
    }
    foreach ([
        'orientation' => ['horizontal', 'wrap', 'vertical'],
        'density' => ['comfortable', 'compact'],
        'alignment' => ['start', 'center', 'end'],
        'active_style' => ['filled', 'outline', 'underline'],
    ] as $field => $allowed) {
        $candidate = (string) ($value[$field] ?? '');
        if (in_array($candidate, $allowed, true)) {
            $defaults[$field] = $candidate;
        }
    }
    $colorFields = [
        'container_bg',
        'text_color',
        'border_color',
        'active_bg',
        'active_text',
        'hover_bg',
        'focus_color',
    ];
    $bounds = translation_public_language_selector_design_numeric_bounds();
    $submittedPresets = is_array($value['presets'] ?? null)
        ? $value['presets']
        : [];
    foreach ($defaults['presets'] as $presetId => &$presetValues) {
        $submitted = is_array($submittedPresets[$presetId] ?? null)
            ? $submittedPresets[$presetId]
            : [];
        if (array_key_exists('use_theme_colors', $submitted)) {
            $normalizedThemeColors = filter_var(
                $submitted['use_theme_colors'],
                FILTER_VALIDATE_BOOL,
                FILTER_NULL_ON_FAILURE,
            );
            if ($normalizedThemeColors !== null) {
                $presetValues['use_theme_colors'] = $normalizedThemeColors;
            }
        }
        foreach ($colorFields as $field) {
            $candidate = !empty($submitted[$field . '_transparent'])
                ? 'transparent'
                : trim((string) ($submitted[$field] ?? ''));
            if ($candidate === 'transparent') {
                $presetValues[$field] = 'transparent';
            } elseif (preg_match('/^#[0-9a-f]{6}$/i', $candidate) === 1) {
                $presetValues[$field] = strtolower($candidate);
            }
        }
        foreach ($bounds as $field => [$minimum, $maximum]) {
            if (isset($submitted[$field]) && is_numeric($submitted[$field])) {
                $presetValues[$field] = max($minimum, min(
                    $maximum,
                    (int) round((float) $submitted[$field]),
                ));
            }
        }
        $borderStyle = (string) ($submitted['border_style'] ?? '');
        if (in_array(
            $borderStyle,
            ['solid', 'dashed', 'dotted', 'double'],
            true,
        )) {
            $presetValues['border_style'] = $borderStyle;
        }
    }
    unset($presetValues);
    return $defaults;
}

/**
 * Return the normalized persisted public selector design configuration.
 *
 * @return array<string,mixed> Complete safe configuration.
 */
function translation_public_language_selector_design(): array
{
    if (!function_exists('Gallery\\Services\\app_setting')) {
        return translation_public_language_selector_design_defaults();
    }
    $stored = trim((string) app_setting(
        CMS_PUBLIC_LANGUAGE_SELECTOR_DESIGN_KEY,
        '',
    ));
    if ($stored === '') {
        return translation_public_language_selector_design_defaults();
    }
    $decoded = json_decode($stored, true);
    return translation_public_language_selector_design_normalize($decoded);
}

/**
 * Persist a complete normalized public selector design configuration.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Submitted design candidate with the same supported keys and field formats as translation_public_language_selector_design_normalize(); non-array or unsupported input is normalized to the canonical defaults before persistence.
 * @return void Persists the normalized selector design when settings storage is available.
 */
function translation_save_public_language_selector_design(mixed $value): void
{
    if (!function_exists('Gallery\\Services\\set_app_setting')) {
        return;
    }
    set_app_setting(
        CMS_PUBLIC_LANGUAGE_SELECTOR_DESIGN_KEY,
        (string) json_encode(
            translation_public_language_selector_design_normalize($value),
            JSON_UNESCAPED_SLASHES,
        ),
    );
}

/**
 * Return safe CSS custom properties for the active selector preset.
 *
 * @param array{preset?:string,show_flags?:bool,show_codes?:bool,show_names?:bool,orientation?:string,density?:string,alignment?:string,active_style?:string,presets?:array<string,array<string,bool|int|string>>} $design Selector design configuration.
 * @return string Semicolon-separated CSS custom properties for the selected preset.
 */
function translation_public_language_selector_design_style(array $design): string
{
    $design = translation_public_language_selector_design_normalize($design);
    $canonicalPresets = translation_public_language_selector_design_presets();
    $preset = isset($canonicalPresets[$design['preset']])
        ? (string) $design['preset']
        : 'classic';
    $values = array_replace(
        $canonicalPresets[$preset],
        is_array($design['presets'][$preset] ?? null)
            ? $design['presets'][$preset]
            : [],
    );
    $properties = [
        '--language-selector-bg' => $values['container_bg'],
        '--language-selector-text' => $values['text_color'],
        '--language-selector-border' => $values['border_color'],
        '--language-selector-active-bg' => $values['active_bg'],
        '--language-selector-active-text' => $values['active_text'],
        '--language-selector-hover-bg' => $values['hover_bg'],
        '--language-selector-focus' => $values['focus_color'],
        '--language-selector-padding-x' => $values['selector_padding_x'] . 'px',
        '--language-selector-padding-y' => $values['selector_padding_y'] . 'px',
        '--language-selector-margin' => $values['selector_margin'] . 'px',
        '--language-selector-gap' => $values['gap'] . 'px',
        '--language-button-padding-x' => $values['button_padding_x'] . 'px',
        '--language-button-padding-y' => $values['button_padding_y'] . 'px',
        '--language-selector-border-width' => $values['border_width'] . 'px',
        '--language-selector-border-style' => $values['border_style'],
        '--language-selector-radius' => $values['selector_radius'] . 'px',
        '--language-button-radius' => $values['button_radius'] . 'px',
        '--language-flag-width' => $values['flag_width'] . 'px',
        '--language-flag-height' => $values['flag_height'] . 'px',
        '--language-code-size' => $values['font_size'] . 'px',
    ];
    if (!empty($values['use_theme_colors'])) {
        $properties['--language-selector-bg'] = 'transparent';
        $properties['--language-selector-text'] = 'var(--ink,#2d2118)';
        $properties['--language-selector-border'] = 'color-mix(in srgb,var(--accent-dark,#1d4ed8) 55%,transparent)';
        $properties['--language-selector-active-bg'] = 'var(--accent,#2563eb)';
        $properties['--language-selector-active-text'] = '#fffdf8';
        $properties['--language-selector-hover-bg'] = 'color-mix(in srgb,var(--accent,#2563eb) 18%,var(--surface,#fffaf0))';
        $properties['--language-selector-focus'] = 'color-mix(in srgb,var(--accent,#2563eb) 35%,white)';
        $properties['--language-button-bg'] = 'color-mix(in srgb,var(--accent,#2563eb) 9%,var(--surface,#fffaf0))';
    } else {
        $properties['--language-button-bg'] = 'transparent';
    }
    return implode(';', array_map(
        static fn(string $name, string $propertyValue): string => (
            $name . ':' . $propertyValue
        ),
        array_keys($properties),
        $properties,
    ));
}

/**
 * Return stable presentation metadata for maintained selectable languages.
 *
 * Flags are a compact visual aid only. Public controls must expose the native
 * language name through accessible labels so language selection is not flag-only.
 *
 * @return array<string,array{name:string,flag_asset:string}> Presentation label and flag asset path keyed by maintained language code.
 */
function translation_language_presentation(): array
{
    return [
        'en' => ['name' => 'English', 'flag_asset' => 'assets/flags/gb.svg'],
        'cs' => ['name' => 'Čeština', 'flag_asset' => 'assets/flags/cz.svg'],
        'de' => ['name' => 'Deutsch', 'flag_asset' => 'assets/flags/de.svg'],
        'sv' => ['name' => 'Svenska', 'flag_asset' => 'assets/flags/se.svg'],
    ];
}

/**
 * Return the directory where application language files are stored.
 *
 * @return string Text result for the caller.
 */
function translation_language_dir(): string
{
    return dirname(__DIR__) . '/lang';
}

/**
 * Normalize a language code into the conservative format used for file lookup.
 *
 * @param string $language Language value.
 * @return string Text result for the caller.
 */
function translation_normalize_language_code(string $language): string
{
    $language = strtolower(trim(str_replace('_', '-', $language)));
    if (
        $language === ''
        || preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $language) !== 1
    ) {
        return '';
    }
    return $language;
}

/**
 * Return the configured default language, falling back to English.
 *
 * @return string Text result for the caller.
 */
function translation_default_language(): string
{
    $config = cms_config();
    $language = '';
    if (isset($config['language']) && is_array($config['language'])) {
        $language = translation_normalize_language_code(
            (string) ($config['language']['default'] ?? ''),
        );
    }
    if ($language === '') {
        $language = translation_normalize_language_code(
            (string) ($config['default_language'] ?? ''),
        );
    }
    if (
        $language !== ''
        && in_array($language, CMS_SELECTABLE_LANGUAGES, true)
    ) {
        return $language;
    }
    return 'en';
}

/**
 * Return detected language packs from app/lang.
 */

/**
 * Return the JSON language-pack path for one normalized language code.
 *
 * @param string $language Language value.
 * @return string Text result for the caller.
 */
function translation_language_json_path(string $language): string
{
    $language = translation_normalize_language_code($language);
    if ($language === '') {
        return '';
    }
    return translation_language_dir() . '/' . $language . '.json';
}

/**
 * Clear the in-request language and pack discovery caches after admin edits.
 *
 * @return void Increments the cache version so later reads rebuild their
 *     request-local catalog and pack lists.
 */
function translation_clear_runtime_cache(): void
{
    $GLOBALS['cms_translation_cache_version'] =
        (int) ($GLOBALS['cms_translation_cache_version'] ?? 0) + 1;
}

/**
 * Discover editable language packs without flattening their lookup caches.
 *
 * Counts retain native duplicate-key semantics across bounded chunks.
 *
 * @return list<array{code:string,name:string,has_json:bool,has_php:bool,string_count:int,loaded:bool}> Detected language packs and their loadable dictionary status.
 */
function translation_detected_language_packs(): array
{
    static $cache = null;
    static $cacheVersion = -1;
    $currentCacheVersion = (int) (
        $GLOBALS['cms_translation_cache_version'] ?? 0
    );
    if ($cache !== null && $cacheVersion === $currentCacheVersion) {
        return $cache;
    }
    $cacheVersion = $currentCacheVersion;

    // $directory stores the application language-pack directory.
    $directory = translation_language_dir();
    if (!is_dir($directory)) {
        return $cache = [];
    }

    $packs = [];
    foreach (glob($directory . '/*.{json,php}', GLOB_BRACE) ?: [] as $path) {
        // $code stores the language code inferred from the file name.
        $code = translation_normalize_language_code(pathinfo(
            (string) $path,
            PATHINFO_FILENAME,
        ));
        if ($code === '') {
            continue;
        }
        if (!isset($packs[$code])) {
            $packs[$code] = [
                'code' => $code,
                'name' => strtoupper($code),
                'has_json' => false,
                'has_php' => false,
                'string_count' => 0,
                'loaded' => false,
            ];
        }
        if (
            strtolower(pathinfo((string) $path, PATHINFO_EXTENSION)) === 'json'
        ) {
            $packs[$code]['has_json'] = true;
        } else {
            $packs[$code]['has_php'] = true;
        }
    }

    foreach (array_keys($packs) as $code) {
        // Pack discovery runs on public pages too: retain bounded lookup maps
        // rather than materializing every language just to count/name it.
        $chunks = translation_catalog_metadata_chunks((string) $code);
        $packs[$code]['string_count'] = translation_catalog_chunks_count($chunks);
        $packs[$code]['loaded'] = $chunks !== [];
        $name = translation_catalog_chunks_value($chunks, '_language_name');
        if (is_string($name) && trim($name) !== '') {
            $packs[$code]['name'] = trim($name);
        }
        unset($chunks);
    }

    ksort($packs);
    return $cache = array_values($packs);
}

/**
 * Return the configured subset of the maintained languages that may be selected.
 *
 * @return list<'en'|'cs'|'de'|'sv'> Ordered maintained language codes enabled for selection, including the configured default.
 */
function translation_supported_languages(): array
{
    $config = cms_config();
    $configured = [];
    if (isset($config['language']) && is_array($config['language'])) {
        $configured = $config['language']['available'] ?? [];
    }
    if (!is_array($configured)) {
        $configured = [];
    }

    // Only the explicitly maintained UI languages are selectable. Merely adding
    // another app/lang file must not make an unfinished pack active in selectors.
    $selectable = array_fill_keys(CMS_SELECTABLE_LANGUAGES, true);
    $languages = [];
    foreach ($configured as $language) {
        $normalized = translation_normalize_language_code((string) $language);
        if ($normalized !== '' && isset($selectable[$normalized])) {
            $languages[$normalized] = true;
        }
    }
    if ($languages === []) {
        $languages = $selectable;
    }

    $default = translation_default_language();
    $languages[$default] = true;

    // Preserve the canonical selector order regardless of config ordering.
    return array_values(array_filter(
        CMS_SELECTABLE_LANGUAGES,
        static fn(string $language): bool => isset($languages[$language]),
    ));
}

/**
 * Return true when a language code may be used for the current installation.
 *
 * @param string $language Language value.
 * @return bool True when the condition matches.
 */
function translation_language_allowed(string $language): bool
{
    $language = translation_normalize_language_code($language);
    if ($language === '') {
        return false;
    }
    return in_array($language, translation_supported_languages(), true);
}

/**
 * Return whether visitors may choose a personal public interface language.
 *
 * Missing storage means enabled so existing and new installations retain the
 * established public selector behavior until an administrator opts out.
 *
 * @return bool Whether visitors may select a personal public interface language.
 */
function translation_public_language_selector_enabled(): bool
{
    if (!function_exists('Gallery\\Services\\app_setting')) {
        return true;
    }
    return (
        (string) app_setting(CMS_PUBLIC_LANGUAGE_SELECTOR_ENABLED_KEY, '1')
            !== '0'
    );
}

/**
 * Return the maintained languages exposed by the public viewer selector.
 *
 * @return array<int,string> Ordered selectable language codes.
 */
function translation_public_language_selector_languages(): array
{
    $supported = translation_supported_languages();
    if (!function_exists('Gallery\\Services\\app_setting')) {
        return $supported;
    }

    $stored = trim((string) app_setting(
        CMS_PUBLIC_LANGUAGE_SELECTOR_LANGUAGES_KEY,
        '',
    ));
    if ($stored === '') {
        return $supported;
    }
    $decoded = json_decode($stored, true);
    $candidates = is_array($decoded)
        ? $decoded
        : preg_split('/[\s,]+/', $stored, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($candidates)) {
        return $supported;
    }

    $enabled = [];
    foreach ($candidates as $candidate) {
        $language = translation_normalize_language_code((string) $candidate);
        if ($language !== '' && in_array($language, $supported, true)) {
            $enabled[$language] = true;
        }
    }

    $resolved = array_values(array_filter(
        $supported,
        static fn(string $language): bool => isset($enabled[$language]),
    ));
    return $resolved !== [] ? $resolved : $supported;
}

/**
 * Return whether one language may be selected by a public visitor.
 *
 * @param string $language Candidate normalized language code.
 * @return bool True when the selector is enabled and the code is one of its configured languages.
 */
function translation_public_language_selector_language_allowed(string $language): bool
{
    $language = translation_normalize_language_code($language);
    return $language !== ''
        && translation_public_language_selector_enabled()
        && in_array(
            $language,
            translation_public_language_selector_languages(),
            true,
        );
}

/**
 * Normalize one submitted public viewer-language selection.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $languages Expected array of language-code values, each string-cast and normalized before checking against maintained languages. Non-array input becomes an empty list; unsupported codes are discarded, while malformed values are string-cast according to PHP rules.
 * @return array<int,string> Ordered unique maintained language codes.
 */
function translation_public_language_selector_normalize_languages(mixed $languages): array
{
    if (!is_array($languages)) {
        $languages = [];
    }
    $submitted = [];
    foreach ($languages as $language) {
        $normalized = translation_normalize_language_code((string) $language);
        if ($normalized !== '' && translation_language_allowed($normalized)) {
            $submitted[$normalized] = true;
        }
    }

    return array_values(array_filter(
        translation_supported_languages(),
        static fn(string $language): bool => isset($submitted[$language]),
    ));
}

/**
 * Persist the complete public viewer-language selector configuration.
 *
 * @param bool $enabled Whether visitors may choose a personal language.
 * @param array<int,string> $languages Maintained language codes.
 * @return void Persists enabled state and the normalized ordered language list when settings storage is available; throws InvalidArgumentException for an empty list.
 */
function translation_save_public_language_selector_settings(
    bool $enabled,
    array $languages,
): void {
    $languages =
        translation_public_language_selector_normalize_languages($languages);
    if ($languages === []) {
        throw new \InvalidArgumentException(t(
            'admin.theme.language.viewer_languages_required',
            'Enable at least one viewer language.',
        ));
    }
    if (!function_exists('Gallery\\Services\\set_app_setting')) {
        return;
    }
    set_app_setting(
        CMS_PUBLIC_LANGUAGE_SELECTOR_ENABLED_KEY,
        $enabled ? '1' : '0',
    );
    set_app_setting(
        CMS_PUBLIC_LANGUAGE_SELECTOR_LANGUAGES_KEY,
        (string) json_encode($languages, JSON_UNESCAPED_SLASHES),
    );
}

/**
 * Return true when a route belongs to the administration interface.
 *
 * @param string $route Route value.
 * @return bool True when the condition matches.
 */
function translation_route_is_admin(string $route): bool
{
    return $route === 'setup'
        || $route === 'admin'
        || str_starts_with($route, 'admin_');
}

/**
 * Resolve the persisted public visitor language.
 *
 * @return string Text result for the caller.
 */
function translation_public_language(): string
{
    $candidate = '';
    if (function_exists('Gallery\\Services\\app_setting')) {
        $candidate = translation_normalize_language_code((string) app_setting(
            'public_language',
            '',
        ));
    }
    if ($candidate !== '' && translation_language_allowed($candidate)) {
        return $candidate;
    }

    // New installations and upgraded installations without an explicit public
    // language setting should show the public site in English. Existing saved
    // values in app_settings.public_language are still honored above.
    if (translation_language_allowed('en')) {
        return 'en';
    }

    return translation_default_language();
}

/**
 * Resolve the current admin interface language.
 *
 * @param string $adminCookie Current administrator-language cookie value.
 * @param string $legacyCookie Legacy shared-language cookie value used as fallback.
 * @return string Valid selected language code for the administrator interface.
 */
function translation_admin_language(
    string $adminCookie = '',
    string $legacyCookie = '',
): string {
    $candidate = translation_normalize_language_code(
        (string) (session_context_get('cms_admin_language') ?? ''),
    );
    if ($candidate !== '' && translation_language_allowed($candidate)) {
        return $candidate;
    }

    $candidate = translation_normalize_language_code(
        $adminCookie !== '' ? $adminCookie : $legacyCookie,
    );
    if ($candidate !== '' && translation_language_allowed($candidate)) {
        return $candidate;
    }

    return translation_default_language();
}

/**
 * Resolve and persist the active language for this request.
 *
 * Admin routes use a private admin language preference. Public routes use the
 * site-wide public language setting, with an optional visitor override through
 * a request-provided language value and public-language cookie. Cookie emission
 * is returned as transport intent for the bootstrap boundary.
 *
 * @param ?string $route Route value.
 * @param array{query?:array<string,mixed>,admin_cookie?:string,legacy_cookie?:string,public_cookie?:string} $requestContext Request context prepared by bootstrap.
 * @return array<int,array{name:string,value:string,expires:int,path:string,httponly:bool,samesite:string}> Cookie instructions.
 */
function translation_bootstrap_request(
    ?string $route = null,
    array $requestContext = [],
): array {
    $route = (string) ($route ?? '');
    $query = is_array($requestContext['query'] ?? null)
        ? $requestContext['query']
        : [];
    $adminCookie = (string) ($requestContext['admin_cookie'] ?? '');
    $legacyCookie = (string) ($requestContext['legacy_cookie'] ?? '');
    $publicCookie = (string) ($requestContext['public_cookie'] ?? '');
    $cookieIntents = [];
    $isAdminRoute = translation_route_is_admin($route);
    session_context_set(
        'cms_translation_context',
        $isAdminRoute ? 'admin' : 'public',
    );

    if ($isAdminRoute) {
        $selected = translation_admin_language($adminCookie, $legacyCookie);
        session_context_set('cms_admin_language', $selected);
        session_context_set('cms_language', $selected);
        return [];
    }

    $selected = '';
    // The browser i18n controller uses lang as an immutable asset cache key.
    // It must never create or reset a viewer preference merely because a page
    // loaded its translated JavaScript payload.
    $acceptViewerLanguageRequest =
        $route !== 'browser_i18n'
        && translation_public_language_selector_enabled();
    if ($acceptViewerLanguageRequest && array_key_exists('lang', $query)) {
        $requestedLanguage = strtolower(trim((string) $query['lang']));
        if ($requestedLanguage === 'default') {
            session_context_remove('cms_public_language_override');
            $cookieIntents[] = translation_public_language_cookie_intent(
                '',
                time() - 3600,
            );
            $selected = translation_public_language();
        }

        $candidate = translation_normalize_language_code($requestedLanguage);
        if (
            $selected === ''
            && $candidate !== ''
            && translation_public_language_selector_language_allowed($candidate)
        ) {
            $selected = $candidate;
            session_context_set('cms_public_language_override', $selected);
            $cookieIntents[] = translation_public_language_cookie_intent(
                $selected,
                time() + 31536000,
            );
        }
    }

    if ($selected === '') {
        $candidate = translation_normalize_language_code(
            (string) (
                session_context_get('cms_public_language_override') ?? ''
            ),
        );
        if (
            $candidate !== ''
            && translation_public_language_selector_language_allowed($candidate)
        ) {
            $selected = $candidate;
        }
    }

    if ($selected === '') {
        $candidate = translation_normalize_language_code($publicCookie);
        if (
            $candidate !== ''
            && translation_public_language_selector_language_allowed($candidate)
        ) {
            $selected = $candidate;
            session_context_set('cms_public_language_override', $selected);
        }
    }

    if ($selected === '') {
        $selected = translation_public_language();
    }

    session_context_set('cms_language', $selected);
    return $cookieIntents;
}

/**
 * Build one public-language cookie transport instruction.
 *
 * @param string $value Cookie value, or an empty string to clear the cookie.
 * @param int $expires Expiration timestamp.
 * @return array{name:string,value:string,expires:int,path:string,httponly:bool,samesite:'Lax'} Cookie transport instruction for the public-language preference.
 */
function translation_public_language_cookie_intent(
    string $value,
    int $expires,
): array {
    return [
        'name' => CMS_PUBLIC_LANGUAGE_COOKIE,
        'value' => $value,
        'expires' => $expires,
        'path' => '/',
        'httponly' => false,
        'samesite' => 'Lax',
    ];
}

/**
 * Build administrator-language cookie transport instructions.
 *
 * @param string $language Valid normalized language code.
 * @return list<array{name:string,value:string,expires:int,path:string,httponly:bool,samesite:'Lax'}> Two cookie instructions on a valid language, or an empty list when the code is unsupported.
 */
function translation_admin_language_cookie_intents(string $language): array
{
    $language = translation_normalize_language_code($language);
    if ($language === '' || !translation_language_allowed($language)) {
        return [];
    }
    $expires = time() + 31536000;
    return [
        [
            'name' => CMS_ADMIN_LANGUAGE_COOKIE,
            'value' => $language,
            'expires' => $expires,
            'path' => '/',
            'httponly' => false,
            'samesite' => 'Lax',
        ],
        [
            'name' => CMS_LANGUAGE_COOKIE,
            'value' => $language,
            'expires' => $expires,
            'path' => '/',
            'httponly' => false,
            'samesite' => 'Lax',
        ],
    ];
}

/**
 * Return whether the public visitor currently has a valid personal override.
 *
 * @param string $publicCookie Current public-language cookie value.
 * @return bool True when a valid session or cookie override is active.
 */
function translation_public_language_override_active(string $publicCookie = ''): bool
{
    if (!translation_public_language_selector_enabled()) {
        return false;
    }
    $sessionLanguage = translation_normalize_language_code(
        (string) (session_context_get('cms_public_language_override') ?? ''),
    );
    if (
        $sessionLanguage !== ''
        && translation_public_language_selector_language_allowed(
            $sessionLanguage,
        )
    ) {
        return true;
    }

    $cookieLanguage = translation_normalize_language_code($publicCookie);
    return $cookieLanguage !== ''
        && translation_public_language_selector_language_allowed(
            $cookieLanguage,
        );
}

/**
 * Build a same-page public language link while preserving route state.
 *
 * Only the language parameter is replaced. The cookie established by the next
 * request carries the selection to later pages without polluting ordinary URLs.
 *
 * @param string $language Requested language code or "default".
 * @param string $requestUri Current request URI whose query and fragment are retained.
 * @param string $scriptName Fallback path when the request URI has no path.
 * @return string Same-page URL with its lang query parameter replaced.
 */
function translation_public_language_url(
    string $language,
    string $requestUri = '',
    string $scriptName = '/index.php',
): string {
    $language = strtolower(trim($language));
    if ($language !== 'default') {
        $language = translation_normalize_language_code($language);
        if (
            $language === ''
            || !translation_public_language_selector_language_allowed($language)
        ) {
            $language = translation_public_language();
        }
    }

    $parts = parse_url($requestUri);
    $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
    if ($path === '') {
        $path = $scriptName !== '' ? $scriptName : '/index.php';
    }

    $query = [];
    if (is_array($parts)) {
        parse_str((string) ($parts['query'] ?? ''), $query);
    }
    $query['lang'] = $language;

    $url = $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    if (is_array($parts) && isset($parts['fragment'])) {
        $url .= '#' . rawurlencode((string) $parts['fragment']);
    }
    return $url;
}

/**
 * Return the language already selected by request translation bootstrap.
 *
 * Read the prepared value without resolving preferences again. An isolated
 * caller without a prepared scope can still use the ordinary language policy.
 *
 * @return string|null Prepared request language, or null when no language was selected.
 */
function translation_bootstrapped_language(): ?string
{
    $selected = session_context_get('cms_language');
    return is_string($selected) && $selected !== '' ? $selected : null;
}

/**
 * Return the currently active language for translation lookup.
 *
 * @return string Text result for the caller.
 */
function translation_active_language(): string
{
    $context = (string) (
        session_context_get('cms_translation_context') ?? 'public'
    );
    if ($context === 'admin') {
        return translation_admin_language();
    }

    $candidate = translation_normalize_language_code(
        (string) (session_context_get('cms_language') ?? ''),
    );
    if ($candidate !== '' && translation_language_allowed($candidate)) {
        return $candidate;
    }
    return translation_public_language();
}

/** Keep lookup storage below large hash-table reallocation boundaries.
 * Type: int.
 * Units: translation keys per chunk.
 * Scope: one request's cached language catalog.
 * Consumers: translation_catalog_read_chunks and translation_catalog_chunks.
 * Rationale: 1024 bounds individual tables while arbitrary catalog growth does
 *     not retain a doubled sparse table in every public rendering request.
 */
const TRANSLATION_CATALOG_CHUNK_KEYS = 1024;

/**
 * Read the maintained one-entry-per-line JSON format with native value parsing.
 * @param string $path Trusted catalog path under the application language root.
 * @param bool $metadataOnly Keep values only for the language display name;
 *     discovery needs keys/counts without retaining thousands of translated texts.
 * @return TranslationCatalogChunks|null Parsed chunks, or null when formatting
 *     requires the permanent native JSON compatibility reader.
 */
function translation_catalog_read_chunks(string $path, bool $metadataOnly = false): ?array
{
    $stream = @fopen($path, 'rb');
    if ($stream === false) {
        return null;
    }
    $opened = false;
    $closed = false;
    $hasEntry = false;
    $comma = false;
    $chunks = [];
    $current = [];
    try {
        while (($raw = fgets($stream)) !== false) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            if (!$opened) {
                if ($line !== '{') {
                    return null;
                }
                $opened = true;
                continue;
            }
            if ($closed) {
                return null;
            }
            if ($line === '}') {
                if ($comma) {
                    return null; // A trailing comma is not valid JSON.
                }
                $closed = true;
                continue;
            }
            if ($hasEntry && !$comma) {
                return null;
            }
            $comma = str_ends_with($line, ',');
            $entry = $comma ? substr($line, 0, -1) : $line;
            $decoded = json_decode('{' . $entry . '}', true);
            // One physical line must contain exactly one JSON object member.
            if (!is_array($decoded) || count($decoded) !== 1
                || json_last_error() !== JSON_ERROR_NONE
            ) {
                return null;
            }
            $key = array_key_first($decoded);
            $current[$key] = $metadataOnly && $key !== '_language_name'
                ? null : $decoded[$key];
            $hasEntry = true;
            if (count($current) >= TRANSLATION_CATALOG_CHUNK_KEYS) {
                $chunks[] = $current;
                $current = [];
            }
        }
    } finally {
        fclose($stream);
    }
    if (!$opened || !$closed) {
        return null;
    }
    if ($current !== []) {
        $chunks[] = $current;
    }
    return $chunks;
}

/**
 * Inspect language-pack metadata without retaining its translated text values.
 * @param string $language Requested normalized catalog language.
 * @return TranslationCatalogChunks Key-only chunks with the display name;
 *     editable noncanonical JSON/PHP packs retain their native reader semantics.
 */
function translation_catalog_metadata_chunks(string $language): array
{
    $language = translation_normalize_language_code($language);
    if ($language === '') return [];
    $path = translation_language_dir() . '/' . $language . '.json';
    $chunks = is_file($path) ? translation_catalog_read_chunks($path, true) : null;
    return $chunks ?? translation_catalog_chunks($language, false);
}

/**
 * Read bounded catalog chunks using the existing runtime invalidation version.
 * @param string $language Requested language code, normalized before file access.
 * @param bool $retain Whether a newly read pack should stay cached. Discovery
 *     reads metadata only and releases unused language dictionaries immediately.
 * @return TranslationCatalogChunks Parsed/cached values; missing/invalid packs
 *     are empty.
 */
function translation_catalog_chunks(string $language, bool $retain = true): array
{
    static $cache = [];
    static $cacheVersion = -1;
    $version = (int) ($GLOBALS['cms_translation_cache_version'] ?? 0);
    if ($cacheVersion !== $version) {
        $cache = [];
        $cacheVersion = $version;
    }
    $language = translation_normalize_language_code($language);
    if ($language === '') {
        return [];
    }
    if (array_key_exists($language, $cache)) {
        return $cache[$language];
    }
    $base = translation_language_dir() . '/' . $language;
    if (is_file($base . '.json')) {
        $chunks = translation_catalog_read_chunks($base . '.json');
        if ($chunks !== null) {
            return $retain ? $cache[$language] = $chunks : $chunks;
        }
        // Language packs are editable. Arbitrary valid JSON formatting remains
        // permanently supported by PHP's native decoder; invalid JSON is empty.
        $values = json_decode((string) file_get_contents($base . '.json'), true);
    } elseif (is_file($base . '.php')) {
        // Existing installations may still use only their native PHP catalog.
        $values = require $base . '.php';
    } else {
        $values = [];
    }
    $chunks = is_array($values)
        ? array_chunk($values, TRANSLATION_CATALOG_CHUNK_KEYS, true) : [];
    return $retain ? $cache[$language] = $chunks : $chunks;
}

/**
 * Find a raw catalog value with native last-duplicate-key semantics.
 * @param TranslationCatalogChunks $chunks Catalog chunks in original order.
 * @param string $key Requested key.
 * @return TranslationCatalogValue Raw JSON value, or null for an absent/null key.
 */
function translation_catalog_chunks_value(array $chunks, string $key): mixed
{
    for ($index = count($chunks) - 1; $index >= 0; $index--) {
        if (array_key_exists($key, $chunks[$index])) {
            return $chunks[$index][$key];
        }
    }
    return null;
}

/**
 * Count distinct native keys without allocating a complete flat dictionary.
 * @param TranslationCatalogChunks $chunks Bounded native catalog chunks.
 * @return int Unique key count; later duplicate definitions count once.
 */
function translation_catalog_chunks_count(array $chunks): int
{
    $count = 0;
    foreach ($chunks as $index => $chunk) {
        foreach ($chunk as $key => $value) {
            for ($later = $index + 1; $later < count($chunks); $later++) {
                if (array_key_exists($key, $chunks[$later])) continue 2;
            }
            $count++;
        }
    }
    return $count;
}

/**
 * Resolve one key without materializing the complete language dictionary.
 * @param string $language Requested language code.
 * @param string $key Exact catalog key, including an optional cardinal suffix.
 * @return TranslationCatalogValue Raw JSON value, or null when absent/null.
 */
function translation_catalog_value(string $language, string $key): mixed
{
    return translation_catalog_chunks_value(translation_catalog_chunks($language), $key);
}

/**
 * Materialize a complete language dictionary for explicit bulk consumers.
 *
 * Ordinary t() calls use bounded cached chunks directly. Invalid/missing files
 * retain the existing empty-dictionary result and native-format compatibility.
 * @param string $language Requested language code.
 * @return TranslationCatalog Complete JSON/PHP dictionary, or empty.
 */
function translation_load_language(string $language): array
{
    $chunks = translation_catalog_chunks($language);
    return $chunks === [] ? [] : array_replace(...$chunks);
}

/**
 * Return a pretty JSON representation of the editable language pack.
 *
 * @param string $language Language value.
 * @return string Text result for the caller.
 */
function translation_language_pack_json_text(string $language): string
{
    $language = translation_normalize_language_code($language);
    if ($language === '') {
        return "{}\n";
    }

    $jsonPath = translation_language_json_path($language);
    if (is_file($jsonPath)) {
        $raw = (string) file_get_contents($jsonPath);
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return translation_encode_language_json($decoded);
        }
        return $raw;
    }

    $strings = translation_load_language($language);
    if ($strings === []) {
        return "{}\n";
    }
    return translation_encode_language_json($strings);
}

/**
 * Encode a language dictionary in the maintained JSON format.
 *
 * @param array<string,string> $strings Translation keys mapped to localized text.
 * @return string Pretty JSON language dictionary with a trailing newline, or an empty JSON object on encoding failure.
 */
function translation_encode_language_json(array $strings): string
{
    $encoded = json_encode(
        $strings,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
    if (!is_string($encoded)) {
        return "{}\n";
    }
    return $encoded . "\n";
}

/**
 * Validate editable language-pack JSON and return normalized strings or errors.
 *
 * @param string $json Json JSON data.
 * @return array{valid:false,strings:array{},errors:list<string>}|array{valid:true,strings:array<string,string>,errors:list<string>} Validation result with normalized strings or localized errors.
 */
function translation_validate_language_json(string $json): array
{
    $decoded = json_decode($json, true);
    if (
        !is_array($decoded)
        || array_keys($decoded) === range(0, count($decoded) - 1)
    ) {
        return [
            'valid' => false,
            'strings' => [],
            'errors' => [t(
                'admin.theme.language.error_json_object',
                'Language JSON must be an object with translation keys and string values.',
            )],
        ];
    }

    $errors = [];
    $strings = [];
    foreach ($decoded as $key => $value) {
        if (!is_string($key) || trim($key) === '') {
            $errors[] = t(
                'admin.theme.language.error_empty_key',
                'Every translation key must be a non-empty string.',
            );
            continue;
        }
        if (!is_string($value)) {
            $errors[] = t(
                'admin.theme.language.error_string_value',
                'Translation key "{key}" must contain a string value.',
                ['key' => (string) $key],
            );
            continue;
        }
        $strings[$key] = $value;
    }

    ksort($strings, SORT_NATURAL);
    return [
        'valid' => $errors === [],
        'strings' => $strings,
        'errors' => $errors,
    ];
}

/**
 * Save one editable JSON language pack after validation.
 *
 * @param string $language Language value.
 * @param string $json Json JSON data.
 * @return array{saved:false,errors:list<string>}|array{saved:true,errors:array{}} Save outcome and localized validation or filesystem errors.
 */
function translation_save_language_json(string $language, string $json): array
{
    $language = translation_normalize_language_code($language);
    if ($language === '') {
        return [
            'saved' => false,
            'errors' => [t(
                'admin.theme.language.error_invalid_code',
                'Invalid language code.',
            )],
        ];
    }

    $validation = translation_validate_language_json($json);
    if (empty($validation['valid'])) {
        return [
            'saved' => false,
            'errors' => $validation['errors'],
        ];
    }

    $directory = translation_language_dir();
    if (!is_dir($directory)) {
        mkdir($directory, 0775, true);
    }

    $path = translation_language_json_path($language);
    if (
        $path === ''
        || file_put_contents(
            $path,
            translation_encode_language_json((array) $validation['strings']),
            LOCK_EX,
        ) === false
    ) {
        return [
            'saved' => false,
            'errors' => [t(
                'admin.theme.language.error_write_failed',
                'Language file could not be written.',
            )],
        ];
    }

    translation_clear_runtime_cache();
    return [
        'saved' => true,
        'errors' => [],
    ];
}

/**
 * Compare a language pack against the default English dictionary.
 *
 * @param string $language Language value.
 * @return array{language:string,translated_count:int,default_count:int,missing_count:int,extra_count:int,missing_keys:list<string>,extra_keys:list<string>} Translation coverage counts and differing key lists.
 */
function translation_language_coverage(string $language): array
{
    $language = translation_normalize_language_code($language);
    $defaultStrings = translation_load_language(translation_default_language());
    $languageStrings = translation_load_language($language);

    $defaultKeys = array_values(array_filter(
        array_keys($defaultStrings),
        static fn(int|string $key): bool => is_string($key) && $key !== '_language_name',
    ));
    $languageKeys = array_values(array_filter(
        array_keys($languageStrings),
        static fn(int|string $key): bool => is_string($key) && $key !== '_language_name',
    ));
    $missing = array_values(array_diff($defaultKeys, $languageKeys));
    $extra = array_values(array_diff($languageKeys, $defaultKeys));
    sort($missing, SORT_NATURAL);
    sort($extra, SORT_NATURAL);

    return [
        'language' => $language,
        'translated_count' => count(array_intersect(
            $defaultKeys,
            $languageKeys,
        )),
        'default_count' => count($defaultKeys),
        'missing_count' => count($missing),
        'extra_count' => count($extra),
        'missing_keys' => $missing,
        'extra_keys' => $extra,
    ];
}

/**
 * Replace simple {placeholder} values in a translated string.
 *
 * @param string $text Text value.
 * @param array<string,scalar|null> $parameters Scalar replacements keyed by placeholder name.
 * @return string Text result for the caller.
 */
function translation_interpolate(string $text, array $parameters): string
{
    if (!$parameters) {
        return $text;
    }

    $replacements = [];
    foreach ($parameters as $name => $value) {
        $replacements['{' . (string) $name . '}'] = (string) $value;
    }
    return strtr($text, $replacements);
}

/**
 * Persist the selected language for the current admin/browser session.
 *
 * @param string $language Requested language code to normalize and validate.
 * @return bool True when the code is supported and persisted to both established
 *     session keys; a signed-in administrator's mail language is remembered too.
 */
function translation_set_active_language(string $language): bool
{
    $language = translation_normalize_language_code($language);
    if ($language === '' || !translation_language_allowed($language)) {
        return false;
    }

    session_context_set('cms_admin_language', $language);
    session_context_set('cms_language', $language);
    // Standalone translation consumers have no authentication boundary. They
    // permanently retain session-only selection; real requests also save the
    // account language for an updater running without the browser's session.
    if (function_exists('Gallery\\Core\\current_user')) {
        $user = current_user();
        if ($user && ($user['role'] ?? '') === 'admin'
            && empty($user['support_access'])) {
            translation_remember_admin_language((int) $user['id'], $language);
        }
    }
    return true;
}

/**
 * Remember the last administrator interface language for background release mail.
 *
 * @param int $userId Persisted administrator identity, never a viewer identity.
 * @param string $language Validated administrator interface language.
 * @return void Saves only changed values; optional mail metadata cannot break
 *     page rendering or the existing browser language preference.
 */
function translation_remember_admin_language(int $userId, string $language): void
{
    try {
        $key = 'admin_interface_language.' . $userId;
        if (app_setting($key) !== $language) {
            set_app_setting($key, $language);
        }
    } catch (\Throwable) {
        // Older/isolated translation consumers may have no settings storage.
        // Keep session-only selection until that permanent dependency exists.
    }
}

/**
 * Persist the site-wide language shown to anonymous/public visitors by default.
 *
 * @param string $language Language value.
 * @return bool True when the condition matches.
 */
function translation_set_public_language(string $language): bool
{
    $language = translation_normalize_language_code($language);
    if ($language === '' || !translation_language_allowed($language)) {
        return false;
    }

    if (function_exists('Gallery\\Services\\set_app_setting')) {
        set_app_setting('public_language', $language);
    }
    return true;
}

/**
 * Return whether the current request may collect admin translation diagnostics.
 *
 * @return bool True when the condition matches.
 */
function translation_diagnostics_enabled(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }
    if (!function_exists('Gallery\\Core\\current_user')) {
        return false;
    }
    // $user stores the authenticated account when one exists.
    $user = current_user();
    return is_array($user) && ($user['role'] ?? '') === 'admin';
}

/**
 * Store one missing translation detail for display in the admin language tab.
 *
 * @param string $key Lookup key.
 * @param string $active Language active when the lookup missed.
 * @param string $fallbackUsed Fallback language or text returned for the lookup.
 * @return void Does not return a value.
 */
function translation_record_missing_key(
    string $key,
    string $active,
    string $fallbackUsed,
): void {
    if (!translation_diagnostics_enabled()) {
        return;
    }
    $rows = session_context_get('cms_translation_missing');
    session_context_set(
        'cms_translation_missing',
        translation_missing_diagnostic_rows_updated(
            is_array($rows) ? $rows : [],
            $key,
            $active,
            $fallbackUsed,
            date('Y-m-d H:i:s'),
        ),
    );
}

/**
 * Update one keyed missing-translation diagnostic while retaining other rows.
 *
 * Existing malformed or legacy values are preserved so the presentation reader
 * remains responsible for filtering them out of its result.
 *
 * @param array<string,mixed> $rows Existing diagnostics keyed by their stable composite key.
 * @param string $key Missing translation lookup key.
 * @param string $active Active translation language.
 * @param string $fallbackUsed Fallback language or text that supplied the result.
 * @param string $lastSeen Current formatted observation time.
 * @return array<string,mixed> Updated keyed diagnostic rows with unrelated values retained.
 */
function translation_missing_diagnostic_rows_updated(
    array $rows,
    string $key,
    string $active,
    string $fallbackUsed,
    string $lastSeen,
): array {
    $diagnosticKey = $active . '|' . $key . '|' . $fallbackUsed;
    $rows[$diagnosticKey] = [
        'key' => $key,
        'active_language' => $active,
        'fallback_used' => $fallbackUsed,
        'last_seen' => $lastSeen,
    ];
    return $rows;
}

/**
 * Return collected missing translation diagnostics for the current admin session.
 *
 * @return list<array<string,mixed>> Valid diagnostic rows in their stored order.
 */
function translation_missing_diagnostics(): array
{
    // $rows stores the missing-key diagnostics collected for this session.
    $rows = session_context_get('cms_translation_missing') ?? [];
    if (!is_array($rows)) {
        return [];
    }
    return array_values(array_filter($rows, static fn(mixed $row): bool => is_array(
        $row,
    )));
}

/**
 * Build presentation-ready metadata for the reusable public language selector editor.
 *
 * The View layer consumes this structure without calling translation services.
 *
 * @return array<string,mixed> Selector state and static presentation metadata.
 */
function translation_public_language_selector_view_data(): array
{
    return [
        'enabled' => translation_public_language_selector_enabled(),
        'languages' => translation_public_language_selector_languages(),
        'design' => translation_public_language_selector_design(),
        'design_defaults' =>
            translation_public_language_selector_design_defaults(),
        'design_bounds' =>
            translation_public_language_selector_design_numeric_bounds(),
        'presentations' => translation_language_presentation(),
        'supported_languages' => translation_supported_languages(),
    ];
}

/**
 * Clear collected missing translation diagnostics for the current admin session.
 *
 * @return void Does not return a value.
 */
function translation_clear_missing_diagnostics(): void
{
    session_context_remove('cms_translation_missing');
}

/**
 * Return whether admin-visible missing key markers should be appended.
 *
 * @return bool True when the condition matches.
 */
function translation_missing_key_markers_enabled(): bool
{
    $config = cms_config();
    if (!isset($config['language']) || !is_array($config['language'])) {
        return false;
    }

    // Missing keys are still recorded in the language diagnostics table. Visual
    // key suffixes are deliberately opt-in because they can leak into normal
    // admin pages during updates when PHP files and JSON packs are temporarily
    // out of sync.
    return !empty($config['language']['append_missing_keys_to_ui']);
}

/**
 * Mark fallback text for admins when the active language is missing a key.
 *
 * @param string $text Text value.
 * @param string $key Lookup key.
 * @return string Text result for the caller.
 */
function translation_admin_missing_key_text(string $text, string $key): string
{
    if (
        !translation_diagnostics_enabled()
        || !translation_missing_key_markers_enabled()
    ) {
        return $text;
    }
    return $text . ' [' . $key . ']';
}

/**
 * Translate a string key using the active language with safe fallbacks.
 *
 * Integer count replacements opt into a catalog's .one/.few cardinal forms.
 * Existing catalogs without those forms retain their original base-key text.
 *
 * @param string $key Lookup key, optionally owning cardinal-form variants.
 * @param string|array<string,scalar|null>|null $fallback Literal fallback text,
 *     or placeholder replacements supplied in the second argument.
 * @param array<string,scalar|null> $parameters Scalar replacements keyed by
 *     placeholder name; an integer count selects an available cardinal form.
 * @return string Interpolated active-language text, default-language text,
 *     explicit fallback or the untranslated key when no translation exists.
 */
function t(
    string $key,
    string|array|null $fallback = null,
    array $parameters = [],
): string {
    if (is_array($fallback)) {
        $parameters = $fallback;
        $fallback = null;
    }

    $active = translation_active_language();
    $default = translation_default_language();

    $count = $parameters['count'] ?? null;
    if (is_int($count)) {
        // Cardinal grammar boundaries, not operational configuration: one is
        // singular; Czech integers two through four use the paucal form.
        $suffix = $count === 1 ? '.one' : '';
        if ($active === 'cs' && $count >= 2 && $count <= 4) {
            $suffix = '.few';
        }
        if ($suffix !== ''
            && translation_catalog_value($active, $key . $suffix) !== null
        ) {
            $key .= $suffix;
        }
    }

    $activeValue = translation_catalog_value($active, $key);
    if (is_string($activeValue)) {
        return translation_interpolate($activeValue, $parameters);
    }

    if ($active !== $default) {
        $defaultValue = translation_catalog_value($default, $key);
        if (is_string($defaultValue)) {
            translation_record_missing_key($key, $active, $default);
            return translation_admin_missing_key_text(
                translation_interpolate($defaultValue, $parameters),
                $key,
            );
        }
    }

    if ($fallback !== null) {
        translation_record_missing_key($key, $active, 'provided fallback');
        return translation_admin_missing_key_text(
            translation_interpolate($fallback, $parameters),
            $key,
        );
    }

    translation_record_missing_key($key, $active, 'key');
    return translation_admin_missing_key_text($key, $key);
}
