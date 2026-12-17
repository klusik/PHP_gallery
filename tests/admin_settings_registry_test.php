<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/admin_settings_registry_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Verifies the centralized Admin Settings registry contract without a database.
 *
 * Responsibilities:
 *   - Ensure registered identifiers and canonical setting keys are unique
 *   - Ensure every registered group belongs to the stable section taxonomy
 *   - Ensure default/current resolvers and ownership metadata are present
 *   - Ensure sensitive entries remain redacted and non-editable
 *   - Ensure specialized routes referenced by the registry exist in the router
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

/**
 * Split a PHP call argument list on top-level commas.
 *
 * @param string $text Argument-list source.
 * @return list<string> Parsed top-level arguments.
 */
function settings_test_split_arguments(string $text): array
{
    $arguments = [];
    $current = '';
    $depth = 0;
    $quote = '';
    $escaped = false;
    $length = strlen($text);
    for ($index = 0; $index < $length; $index++) {
        $char = $text[$index];
        if ($quote !== '') {
            $current .= $char;
            if ($escaped) {
                $escaped = false;
            } elseif ($char === '\\') {
                $escaped = true;
            } elseif ($char === $quote) {
                $quote = '';
            }
            continue;
        }
        if ($char === "'" || $char === '"') {
            $quote = $char;
            $current .= $char;
            continue;
        }
        if ($char === '(' || $char === '[' || $char === '{') {
            $depth++;
            $current .= $char;
            continue;
        }
        if ($char === ')' || $char === ']' || $char === '}') {
            $depth--;
            $current .= $char;
            continue;
        }
        if ($char === ',' && $depth === 0) {
            $arguments[] = trim($current);
            $current = '';
            continue;
        }
        $current .= $char;
    }
    if (trim($current) !== '') {
        $arguments[] = trim($current);
    }
    return $arguments;
}

/**
 * Extract registry entry calls from the returned registry array.
 *
 * @param string $source Registry source.
 * @return list<list<string>> Parsed argument lists.
 */
function settings_test_registry_calls(string $source): array
{
    $calls = [];
    $offset = 0;
    while (preg_match(
        '/(?:admin_settings_entry|\$selectEntry)\(/',
        $source,
        $match,
        PREG_OFFSET_CAPTURE,
        $offset,
    ) === 1) {
        [$needle, $start] = $match[0];
        $open = $start + strlen($needle) - 1;
        $depth = 1;
        $quote = '';
        $escaped = false;
        $index = $open + 1;
        $length = strlen($source);
        for (; $index < $length; $index++) {
            $char = $source[$index];
            if ($quote !== '') {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($char === "'" || $char === '"') {
                $quote = $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
        }
        if ($depth !== 0) {
            throw new RuntimeException('Unbalanced admin_settings_entry call.');
        }
        $calls[] = settings_test_split_arguments(substr(
            $source,
            $open + 1,
            $index - $open - 1,
        ));
        $offset = $index + 1;
    }
    return $calls;
}

/**
 * Decode one quoted PHP string literal used by the registry declaration.
 */
/**
 * Extract the string literal expression used by the registry fixture.
 * @param string $expression PHP expression to inspect.
 * @return string The extracted literal expression or an empty string when absent.
 */
function settings_test_literal(string $expression): string
{
    $expression = trim($expression);
    if (preg_match("/^'((?:\\\\.|[^'])*)'$/s", $expression, $match) === 1) {
        return stripcslashes($match[1]);
    }
    if (preg_match('/^"((?:\\\\.|[^"])*)"$/s', $expression, $match) === 1) {
        return stripcslashes($match[1]);
    }
    return '';
}

$registrySource = file_get_contents(__DIR__
    . '/../app/services/admin_settings_registry.php');
$bootstrapSource =
    (string) file_get_contents(__DIR__ . '/../app/bootstrap.php')
    . (string) file_get_contents(__DIR__ . '/../app/bootstrap/dispatch.php');
if (!is_string($registrySource) || !is_string($bootstrapSource)) {
    throw new RuntimeException(
        'Unable to read Settings registry or router source.',
    );
}

$sections = [
    'general',
    'site',
    'appearance',
    'content',
    'media',
    'uploads',
    'privacy',
    'advanced',
];
$calls = settings_test_registry_calls($registrySource);
$ids = [];
$entryDefinitions = [];
$canonicalKeys = [];
$routes = [];
foreach ($calls as $arguments) {
    if (count($arguments) < 9) {
        continue;
    }
    $id = settings_test_literal($arguments[0]);
    $group = settings_test_literal($arguments[1]);
    if ($id === '' || $group === '') {
        continue;
    }
    if (isset($ids[$id])) {
        throw new RuntimeException('Duplicate Settings registry id: ' . $id);
    }
    $ids[$id] = true;
    $entryDefinitions[$id] = $arguments;
    if (!in_array($group, $sections, true)) {
        throw new RuntimeException('Unknown Settings registry group: '
            . $group);
    }

    $keyExpression = (string) preg_replace(
        '/^static fn\(\): string =>\s*/',
        '',
        trim($arguments[4]),
    );
    $key = settings_test_literal($keyExpression);
    if (
        $key === ''
        && $keyExpression === 'PUBLIC_THUMBNAIL_RENDERING_SETTING_KEY'
    ) {
        $key = 'public_thumbnail_rendering_mode';
    } elseif (
        $key === ''
        && $keyExpression === 'exif_gps_default_enabled_setting_key()'
    ) {
        $key = 'exif_gps_maps_default_enabled';
    } elseif (
        $key === ''
        && $keyExpression === 'CMS_PUBLIC_LANGUAGE_SELECTOR_DESIGN_KEY'
    ) {
        $key = 'public_language_selector_design';
    }
    if ($key !== '') {
        if (isset($canonicalKeys[$key])) {
            throw new RuntimeException('Duplicate canonical Settings key: '
                . $key);
        }
        $canonicalKeys[$key] = $id;
    }

    $route = settings_test_literal($arguments[8]);
    if ($route !== '') {
        $routes[$route] = true;
    }

    if (
        isset($arguments[10])
        && settings_test_literal($arguments[10]) === ''
        && trim($arguments[10]) !== "''"
        && trim($arguments[10]) !== '""'
    ) {
        throw new RuntimeException('Settings registry specialized fragment must be a string for: '
            . $id);
    }
}

foreach ([
    'default_resolver',
    'current_resolver',
    'fallback_behavior',
    'owner',
    'specialized_route',
    'central_editable',
    'sensitivity',
    'migration_required',
] as $field) {
    if (!str_contains($registrySource, "'{$field}' =>")) {
        throw new RuntimeException('Registry metadata field missing: '
            . $field);
    }
}

foreach ($routes as $route => $_unused) {
    if (!str_contains($bootstrapSource, "'{$route}' =>")) {
        throw new RuntimeException('Registry specialized route is not registered: '
            . $route);
    }
}

$musicTitleSetting = $entryDefinitions['music_show_file_extensions'] ?? [];
if (
    settings_test_literal($musicTitleSetting[1] ?? '') !== 'media'
    || settings_test_literal($musicTitleSetting[4] ?? '')
        !== 'music_show_file_extensions'
    || settings_test_literal($musicTitleSetting[5] ?? '') !== 'checkbox'
    || settings_test_literal($musicTitleSetting[8] ?? '') !== 'admin_music'
    || !str_contains(
        $registrySource,
        "if (\$id === 'music_show_file_extensions') {\n        return 'music_catalog';",
    )
) {
    throw new RuntimeException(
        'The filename-extension preference must remain a Music Manager checkbox owned by music_catalog.',
    );
}

foreach ([
    'password_reset_smtp_password',
    'site_maintenance_token',
    'account_credentials',
] as $sensitiveId) {
    if (!isset($ids[$sensitiveId])) {
        throw new RuntimeException('Sensitive registry entry missing: '
            . $sensitiveId);
    }
}
if (
    !str_contains(
        $registrySource,
        "admin_settings_sensitive_status('password_reset_smtp_password')",
    )
    || !str_contains(
        $registrySource,
        "admin_settings_sensitive_status('site_maintenance_token')",
    )
) {
    throw new RuntimeException(
        'Sensitive Settings values are not summarized through the redaction helper.',
    );
}

foreach ([
    'site_name',
    'public_language',
    'public_language_selector_enabled',
    'public_language_selector_languages',
    'url_rewrite_enabled',
    'public_home_search_enabled',
    'public_thumbnail_rendering_mode',
    'exif_gps_maps_default_enabled',
    'dev_mode_enabled',
] as $centralId) {
    if (!isset($ids[$centralId])) {
        throw new RuntimeException('Expected centrally editable registry id missing: '
            . $centralId);
    }
}

// Global upload preferences are ordinary central controls; routes keep their historical contracts.
foreach ([
    'admin_legacy_upload_navigation_enabled',
    'admin_upload_client_format_mode',
    'admin_upload_auto_rename_enabled',
    'browser_upload_enabled',
    'browser_upload_default_worker_count',
    'browser_upload_max_worker_count',
    'browser_upload_hard_worker_cap',
    'browser_upload_batch_size_policy',
    'browser_upload_zip_size_threshold_ratio',
    'browser_upload_max_items_per_batch',
    'browser_upload_max_zip_batch_bytes',
    'browser_thumbnail_rebuild_source_chunk_bytes',
] as $uploadId) {
    $definition = $entryDefinitions[$uploadId] ?? [];
    if (
        settings_test_literal($definition[1] ?? '') !== 'uploads'
        || trim($definition[11] ?? '') !== 'true'
        || settings_test_literal($definition[4] ?? '') !== $uploadId
        || in_array(
            settings_test_literal($definition[5] ?? ''),
            ['summary', 'specialized', ''],
            true,
        )
    ) {
        throw new RuntimeException('Upload setting must be centrally editable with its canonical key: '
            . $uploadId);
    }
}

foreach ([
    'theme_accent',
    'theme_favicon',
    'theme_custom_css_editor',
    'telemetry_raw_retention_days',
    'thumbnail_exact_scan',
    'site_maintenance_time_budget_seconds',
    'navigation_data_update',
    'database_optimize',
    'password_reset_transport',
    'google_account_linking',
    'openai_model',
] as $discoveryId) {
    $discoveryPattern =
        '/\\[\\s*\'' . preg_quote($discoveryId, '/') . '\'\\s*,/';
    if (preg_match($discoveryPattern, $registrySource) !== 1) {
        throw new RuntimeException('Specialized Settings discovery entry missing: '
            . $discoveryId);
    }
}
if (
    substr_count($registrySource, "['") < 100
    || !str_contains($registrySource, "['discovery_only'] = true")
) {
    throw new RuntimeException(
        'Specialized Settings discovery catalog is unexpectedly incomplete.',
    );
}

if (
    !str_contains($registrySource, "'normalization_callback' =>")
    || !str_contains($registrySource, "'save_callback' =>")
) {
    throw new RuntimeException(
        'Registry does not expose canonical normalization/save callback metadata.',
    );
}

echo "Admin Settings registry tests passed.\n";
