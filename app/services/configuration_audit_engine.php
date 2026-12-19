<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/configuration_audit_engine.php
 * Module Type: Service
 * Purpose: Evaluate the canonical installation configuration without side effects.
 * Responsibilities: Resolve values, classify findings and redact values before persistence.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Services;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use function Gallery\Core\cms_config;
use function Gallery\Models\configuration_audit_model_settings;

/**
 * Version the serialized meaning of normalized, redacted finding evidence.
 * Type: string. Units: rule-state encoding version. Scope: audit fingerprints.
 * Consumers: configuration_audit_finding and acknowledgement matching.
 * Rationale: Reassess acknowledgements when the common rule encoding changes,
 * independent of application version and evaluation time.
 */
const CONFIGURATION_AUDIT_RULE_VERSION = '1';

/**
 * Build a locale-independent finding from values already approved for display.
 * @param array<string,mixed> $entry Canonical ID/key, group, label and editor metadata.
 * @param string $status Stable classification identifier.
 * @param string|null $effective Safe effective value or redacted state.
 * @param string|null $default Safe applicable default or redacted state.
 * @param string $source Effective value provenance identifier.
 * @param string $format Value representation, literal value, toggle or safe status.
 * @param array{rule?:string,reason?:string,severity?:string,recommended?:string,
 *     non_default?:bool,reset?:bool,state?:array<string,string|int|bool|null>} $options
 *     Rule identity, safe additional evidence and action eligibility.
 * @return array<string,mixed> Finding projection with stable identity, safe
 *     values, editor descriptor, severity and rule-state digest.
 */
function configuration_audit_finding(
    array $entry,
    string $status,
    ?string $effective,
    ?string $default,
    string $source,
    string $format = 'value',
    array $options = [],
): array {
    $rule = $options['rule'] ?? 'setting';
    $reason = $options['reason'] ?? $status;
    $severity = $options['severity'] ?? 'info';
    $recommended = $options['recommended'] ?? null;
    $state = $options['state'] ?? [];
    ksort($state);
    return [
        'id' => $rule . '.' . $entry['id'],
        'rule' => $rule,
        'setting' => $entry['key'] ?? $entry['id'],
        'group' => $entry['group'],
        'label' => $entry['label'],
        'label_key' => $entry['label_key'] ?? ('admin.settings.item.' . $entry['id']),
        'status' => $status,
        'severity' => $severity,
        'reason' => $reason,
        'source' => $source,
        'effective' => $effective,
        'default' => $default,
        'recommended' => $recommended,
        'value_format' => $format,
        'non_default' => $options['non_default'] ?? false,
        'editor' => [
            'route' => ($entry['specialized_route'] ?? '') ?: 'admin_settings',
            'params' => !empty($entry['specialized_route'])
                ? ($entry['specialized_params'] ?? [])
                : ['section' => $entry['group']],
            'fragment' => $entry['specialized_fragment'] ?? '',
        ],
        'reset' => $options['reset'] ?? false,
        'fingerprint' => hash('sha256', json_encode([
            CONFIGURATION_AUDIT_RULE_VERSION, $rule, $reason, $status, $severity,
            $effective, $default, $recommended, $source, $state,
        ], JSON_THROW_ON_ERROR)),
    ];
}

/**
 * Identify checkbox values and switches whose canonical editor is on another page.
 * @param array<string,mixed> $entry Resolved canonical setting definition.
 * @return bool Whether the value is a switch even when Settings lists it read-only.
 */
function configuration_audit_is_toggle(array $entry): bool
{
    return $entry['input_type'] === 'checkbox'
        || ($entry['input_type'] === 'summary' && in_array($entry['id'], [
            'pagination_enabled', 'thumbnail_background_warmup_enabled',
            'seo_request_guard_enabled', 'seo_request_guard_logging_enabled',
            'gallery_trash_enabled', 'gallery_trash_auto_purge_enabled',
            'application_autoupdate_enabled', 'site_maintenance_enabled',
        ], true));
}

/**
 * Normalize an audited scalar or language selection with the applicable editor policy.
 * @param array<string,mixed> $entry Resolved canonical declaration and validation bounds.
 * @param scalar|array<array-key,mixed>|null $value Candidate stored or effective preference.
 * @return string|null Safe normalized literal or null when the type has no safe
 *     display domain. Invalid recognized representations throw InvalidArgumentException.
 */
function configuration_audit_normalize(array $entry, mixed $value): ?string
{
    $id = $entry['id'];
    $input = $entry['input_type'];
    $validation = $entry['validation'] ?? [];
    if ($id === 'gallery_pdf_render_dpi' || $id === 'public_language') {
        return (string) admin_settings_normalize_editable_value($entry, $value);
    }
    if ($input === 'language-multicheckbox') {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded)
                ? $decoded : preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException('Invalid language selection.');
        }
        foreach ($value as $language) {
            if (!is_string($language) || !in_array(
                translation_normalize_language_code($language), $validation['allowed'], true,
            )) {
                throw new InvalidArgumentException('Unsupported language in selection.');
            }
        }
        $languages = admin_settings_normalize_editable_value($entry, $value);
        return implode(', ', $languages);
    }
    if (configuration_audit_is_toggle($entry)) {
        $candidate = is_bool($value) ? (string) (int) $value : trim((string) $value);
        if (!in_array($candidate, ['0', '1'], true)) {
            throw new InvalidArgumentException('Invalid checkbox setting.');
        }
        return $candidate;
    }
    if (isset($validation['allowed'])) {
        $candidate = trim((string) $value);
        if (!in_array($candidate, array_map('strval', $validation['allowed']), true)) {
            throw new InvalidArgumentException('Invalid setting choice.');
        }
        return $candidate;
    }
    if ($input === 'number' || is_numeric($entry['default'])) {
        $candidate = is_scalar($value) ? trim((string) $value) : '';
        if (!is_numeric($candidate)) {
            throw new InvalidArgumentException('Invalid numeric setting.');
        }
        $number = (float) $candidate;
        if (!is_finite($number)
            || (isset($validation['min']) && $number < $validation['min'])
            || (isset($validation['max']) && $number > $validation['max'])
            || (($validation['step'] ?? 1) === 1 && floor($number) !== $number)
        ) {
            throw new InvalidArgumentException('Numeric setting out of bounds.');
        }
        return (string) $number;
    }
    return null;
}

/**
 * Compare one Admin Settings entry with its applicable factory value.
 * @param array<string,mixed> $entry Resolved canonical setting definition.
 * @param array<string,string|null> $raw Captured settings including unavailable oversized values.
 * @return array<string,mixed>|null Safe finding, or null when the setting matches its default.
 */
function configuration_audit_compare(array $entry, array $raw): ?array
{
    $id = $entry['id'];
    $key = $entry['key'];
    $explicit = array_key_exists($key, $raw);
    $source = $entry['source'];
    if ($entry['migration_required'] || ($explicit && $raw[$key] === null)) {
        return configuration_audit_finding(
            $entry, 'unknown', 'unavailable', null, 'unavailable', 'status',
            ['reason' => 'unavailable'],
        );
    }
    if ($id === 'base_url') {
        return configuration_audit_base_url($entry);
    }
    if ($id === 'site_name' && $explicit && trim((string) $raw[$key]) === '') {
        return configuration_audit_finding(
            $entry, 'missing_optional', 'missing', 'configured', 'fallback', 'status',
            ['reason' => 'missing_site_name'],
        );
    }
    if ($id === 'public_language' && !$explicit) {
        $entry['default'] = translation_language_allowed('en')
            ? $entry['default'] : translation_default_language();
        $source = translation_language_allowed('en') ? $source : 'environment';
    }
    try {
        $default = configuration_audit_normalize($entry, $entry['default']);
        $effective = configuration_audit_normalize($entry, $entry['current']);
    } catch (InvalidArgumentException) {
        return configuration_audit_finding(
            $entry, 'invalid', 'invalid', null, 'fallback', 'status',
            ['severity' => 'warning'],
        );
    }
    $stored = $explicit ? $raw[$key] : null;
    $format = configuration_audit_is_toggle($entry) ? 'toggle' : 'value';
    if ($explicit && in_array($id, [
        'browser_upload_max_zip_batch_bytes', 'browser_thumbnail_rebuild_source_chunk_bytes',
    ], true) && ctype_digit(trim((string) $stored))) {
        $stored = (string) admin_settings_upload_bytes_to_megabytes((int) $stored);
    }
    try {
        $persisted = $explicit ? configuration_audit_normalize($entry, $stored) : null;
    } catch (InvalidArgumentException) {
        return configuration_audit_finding(
            $entry, 'invalid', $effective ?? 'invalid', $default, 'fallback',
            $effective === null ? 'status' : $format,
            ['severity' => 'warning', 'non_default' => $effective !== $default],
        );
    }
    $changed = $effective === null
        ? $entry['current'] !== $entry['default']
        : $effective !== $default;
    if (!$changed && (!$explicit || $persisted === $effective)) {
        return null;
    }
    if ($persisted !== null && $effective !== $persisted) {
        $source = 'fallback';
    }
    if ($effective === null) {
        // Text, URLs and structured appearance data may contain arbitrary user
        // input. Compare in memory and persist safe state, never the text or a digest.
        return configuration_audit_finding(
            $entry, 'customized', 'configured', 'configured', $source, 'status',
            ['non_default' => $changed, 'reason' => $source === 'fallback' ? 'fallback' : 'customized'],
        );
    }
    return configuration_audit_finding(
        $entry, 'customized', $effective, $default, $source, $format,
        [
            'non_default' => $changed,
            'reason' => $source === 'fallback' ? 'fallback' : 'customized',
            'state' => ['stored' => $persisted],
            'reset' => $changed && $explicit && $persisted === $effective
                && $entry['central_editable']
                && in_array($id, CONFIGURATION_AUDIT_RESTORABLE, true),
        ],
    );
}

/**
 * Assess the configured website address without retaining the URL or probing it.
 * @param array<string,mixed> $entry Canonical Website URL definition.
 * @return array<string,mixed>|null Missing, invalid or configured address evidence.
 */
function configuration_audit_base_url(array $entry): ?array
{
    try {
        $url = trim(site_url_current_value());
    } catch (Throwable) {
        return configuration_audit_finding(
            $entry, 'unknown', 'unavailable', null, 'unavailable', 'status',
            ['reason' => 'unavailable'],
        );
    }
    $required = feature_capability_effective_enabled('cooperative_galleries');
    if ($url === '') {
        return configuration_audit_finding(
            $entry, $required ? 'missing_required' : 'missing_optional',
            'missing', 'missing', 'environment', 'status',
            [
                'severity' => $required ? 'critical' : 'info',
                'reason' => $required ? 'base_url_required' : 'missing_optional',
            ],
        );
    }
    try {
        $valid = site_url_normalize($url);
    } catch (InvalidArgumentException) {
        return configuration_audit_finding(
            $entry, 'invalid', 'invalid', 'missing', 'configured', 'status',
            ['severity' => $required ? 'critical' : 'warning', 'reason' => 'invalid_base_url'],
        );
    }
    if ($required && strtolower((string) parse_url($valid, PHP_URL_SCHEME)) !== 'https') {
        return configuration_audit_finding(
            $entry, 'conflicting', 'configured', 'missing', 'configured', 'status',
            ['severity' => 'critical', 'reason' => 'base_url_required', 'non_default' => true],
        );
    }
    return configuration_audit_finding(
        $entry, 'customized', 'configured', 'missing', 'configured', 'status',
        ['non_default' => true],
    );
}

/**
 * Observe telemetry definitions and cost relationships without querying raw events.
 * @return array{coverage:list<string>,findings:list<array<string,mixed>>} Canonical
 *     telemetry inputs and redacted configuration observations.
 */
function configuration_audit_telemetry(): array
{
    telemetry_settings_snapshot(true);
    $snapshot = telemetry_settings_snapshot();
    $definitions = telemetry_admin_editable_setting_definitions();
    $entries = [];
    $findings = [];
    $values = [];
    $available = $snapshot['status'] === 'available';
    $stored = $snapshot['settings'];
    $enabled = $available && ($stored['telemetry_enabled'] ?? $definitions['telemetry_enabled']['default']) === '1';
    foreach ($definitions as $id => $definition) {
        $entry = [
            'id' => $id,
            'group' => 'telemetry',
            'label' => ucwords(str_replace('_', ' ', substr($id, strlen('telemetry_')))),
            'label_key' => 'admin.configuration_audit.setting.' . $id,
            'specialized_route' => 'admin_telemetry',
        ];
        $entries[$id] = $entry;
        $default = $definition['default'];
        if (!$available) {
            $findings[] = configuration_audit_finding(
                $entry, 'unknown', 'unavailable', null, 'unavailable', 'status',
                ['reason' => 'unavailable'],
            );
            continue;
        }
        $source = array_key_exists($id, $stored) ? 'configured' : 'default';
        $raw = $stored[$id] ?? $default;
        if ($id === 'telemetry_database_mode') {
            $raw = telemetry_database_mode($stored);
            $source = array_key_exists('telemetry_database_enabled', $stored)
                || array_key_exists('telemetry_database_fingerprints_enabled', $stored)
                ? 'configured' : 'default';
        }
        try {
            $current = telemetry_admin_setting_normalize($id, $raw);
        } catch (InvalidArgumentException) {
            $findings[] = configuration_audit_finding(
                $entry, 'invalid', 'invalid', null, 'fallback', 'status',
                ['severity' => 'warning'],
            );
            continue;
        }
        $values[$id] = $current;
        if ($current !== $default
            && !($id === 'telemetry_database_enabled' && $current === '0')
        ) {
            $status = ($enabled || $id === 'telemetry_enabled') ? 'customized' : 'not_applicable';
            $findings[] = configuration_audit_finding(
                $entry, $status, $current, $default, $source,
                $definition['input_type'] === 'checkbox' ? 'toggle' : 'value',
                ['non_default' => true],
            );
        }
    }
    $retention = $values['telemetry_database_retention_days'] ?? null;
    $mode = $values['telemetry_database_mode'] ?? null;
    if ($enabled && $mode === 'full' && $retention !== null
        && (int) $retention > TELEMETRY_DATABASE_RETENTION_DEFAULT_DAYS
    ) {
        $findings[] = configuration_audit_finding(
            $entries['telemetry_database_retention_days'], 'recommendation', $retention,
            $definitions['telemetry_database_retention_days']['default'], 'configured', 'value',
            [
                'rule' => 'sql_retention',
                'reason' => 'sql_retention',
                'severity' => 'warning',
                'recommended' => (string) $definitions['telemetry_database_retention_days']['validation']['min'],
                'state' => ['sql_mode' => $mode],
            ],
        );
    }
    if ($enabled && ($values['telemetry_media_detail_enabled'] ?? null) === '1') {
        $findings[] = configuration_audit_finding(
            $entries['telemetry_media_detail_enabled'], 'recommendation', '1',
            $definitions['telemetry_media_detail_enabled']['default'], 'configured', 'toggle',
            ['rule' => 'media_detail', 'recommended' => $definitions['telemetry_media_detail_enabled']['default']],
        );
    }
    return ['coverage' => array_keys($definitions), 'findings' => $findings];
}

/**
 * Compare stored capability configuration with the existing dependency policy.
 * @param array<string,string|null> $raw Captured app settings.
 * @return array{coverage:list<string>,findings:list<array<string,mixed>>} Capability
 *     keys and findings for explicitly configured or invalid capability inputs.
 */
function configuration_audit_features(array $raw): array
{
    $coverage = [];
    $findings = [];
    foreach (feature_capability_definitions(false) as $id => $definition) {
        if (($definition['source']['type'] ?? '') !== 'feature_flag') {
            continue;
        }
        $key = feature_flag_setting_key($id);
        $coverage[] = $key;
        if (!array_key_exists($key, $raw)) {
            continue;
        }
        $entry = [
            'id' => $id, 'key' => $key, 'group' => 'features',
            'label' => $definition['label'],
            'label_key' => 'admin.features.' . $id . '.label',
            'specialized_route' => 'admin_features',
        ];
        if ($raw[$key] === null || !in_array(trim($raw[$key]), ['0', '1'], true)) {
            $findings[] = configuration_audit_finding(
                $entry, 'invalid', 'invalid', null, 'fallback', 'status',
                ['rule' => 'feature', 'severity' => 'warning'],
            );
            continue;
        }
        $configured = feature_capability_configured_enabled($id);
        $effective = feature_capability_effective_enabled($id);
        $default = feature_capability_default_enabled($id);
        if ($configured === $default && $configured === $effective) {
            continue;
        }
        $blocked = $configured && !$effective;
        $dependencyState = [];
        foreach ($definition['dependencies'] as $dependency) {
            $dependencyState[$dependency] = feature_capability_effective_enabled($dependency);
        }
        $findings[] = configuration_audit_finding(
            $entry, $blocked ? 'conflicting' : 'customized',
            (string) (int) $effective, (string) (int) $default,
            $blocked ? 'fallback' : 'configured', 'toggle',
            [
                'rule' => 'feature',
                'reason' => $blocked ? 'feature_dependency' : 'customized',
                'severity' => $blocked ? 'warning' : 'info',
                'non_default' => $configured !== $default,
                'state' => ['configured' => $configured, ...$dependencyState],
            ],
        );
    }
    return ['coverage' => $coverage, 'findings' => $findings];
}

/**
 * Inspect known legacy storage and effective local mail/thumbnail policy.
 * @param array<string,string|null> $raw Captured app settings.
 * @return array{coverage:list<string>,findings:list<array<string,mixed>>} Existing
 *     domain keys and findings. Mail secrets and paths remain server-local.
 */
function configuration_audit_domains(array $raw): array
{
    $findings = [];
    $coverage = [...CONFIGURATION_AUDIT_DOMAIN_KEYS, 'galleries_root'];
    $scheduler = [
        'application_autoupdate_interval_seconds' => [
            'label' => 'Automatic update check interval',
            'label_key' => 'admin.configuration_audit.setting.update_interval',
            'default' => (string) APPLICATION_AUTOUPDATE_DEFAULT_INTERVAL_SECONDS,
            'current' => (string) application_autoupdate_interval_seconds(),
            'validation' => ['allowed' => array_keys(APPLICATION_AUTOUPDATE_INTERVAL_OPTIONS)],
            'specialized_route' => 'admin_update',
        ],
        'site_maintenance_window_minutes' => [
            'label' => 'Daily maintenance window',
            'label_key' => 'admin.settings.item.site_maintenance_window_minutes',
            'default' => (string) SITE_MAINTENANCE_DEFAULT_WINDOW_MINUTES,
            'current' => (string) site_maintenance_window_minutes(),
            'validation' => [
                'min' => SITE_MAINTENANCE_MIN_WINDOW_MINUTES,
                'max' => SITE_MAINTENANCE_MAX_WINDOW_MINUTES,
            ],
            'specialized_route' => 'admin_maintenance_center',
            'specialized_params' => ['tab' => 'tools', 'maintenance_tab' => 'media'],
        ],
    ];
    foreach ($scheduler as $id => $definition) {
        $finding = configuration_audit_compare([
            'id' => $id, 'key' => $id, 'group' => 'scheduler', 'input_type' => 'number',
            'source' => array_key_exists($id, $raw) ? 'configured' : 'default',
            'central_editable' => false, 'migration_required' => false,
            ...$definition,
        ], $raw);
        if ($finding !== null) {
            $findings[] = $finding;
        }
    }
    $thumbnail = [
        'id' => THUMBNAIL_COMPATIBILITY_SETTING,
        'group' => 'media',
        'label' => 'Thumbnail compatibility',
        'label_key' => 'admin.configuration_audit.setting.thumbnail_compatibility_mode',
        'specialized_route' => 'admin_upload_settings',
    ];
    $compatibility = thumbnail_compatibility_mode();
    $storedMode = $raw[THUMBNAIL_COMPATIBILITY_SETTING] ?? null;
    if ($storedMode !== null && !in_array(
        strtolower(trim($storedMode)), thumbnail_compatibility_modes(), true,
    )) {
        $findings[] = configuration_audit_finding(
            $thumbnail, 'invalid', $compatibility, THUMBNAIL_COMPATIBILITY_MODERN,
            'fallback', 'value', ['severity' => 'warning'],
        );
    } elseif ($compatibility === THUMBNAIL_COMPATIBILITY_LEGACY) {
        $findings[] = configuration_audit_finding(
            $thumbnail, 'legacy', $compatibility, THUMBNAIL_COMPATIBILITY_MODERN,
            'configured', 'value', ['reason' => 'legacy_thumbnail_jpeg', 'non_default' => true],
        );
    }
    $mail = cms_password_reset_settings();
    $smtpEnabled = $mail['transport'] === 'smtp'
        && ($mail['enabled'] || feature_capability_effective_enabled('release_email_notifications'));
    foreach (['smtp_host', 'smtp_username', 'smtp_password'] as $part) {
        $id = 'password_reset_' . $part;
        $present = $mail[$part] !== '';
        $required = $smtpEnabled && $part === 'smtp_host';
        if (!$present && !$required) {
            continue;
        }
        $entry = [
            'id' => $id, 'group' => 'mail',
            'label' => 'SMTP ' . substr($part, strlen('smtp_')),
            'label_key' => 'admin.configuration_audit.setting.' . $id,
            'specialized_route' => 'admin_account',
        ];
        $missing = $required && !$present;
        $findings[] = configuration_audit_finding(
            $entry, $missing ? 'missing_required' : ($smtpEnabled ? 'customized' : 'not_applicable'),
            $present ? 'configured' : 'missing', 'missing', 'configured', 'status',
            [
                'reason' => $missing ? 'smtp_host_required' : ($smtpEnabled ? 'customized' : 'not_applicable'),
                'severity' => $missing ? 'warning' : 'info', 'non_default' => $present,
            ],
        );
    }
    $galleryPath = cms_config()['galleries_root'] ?? null;
    if (!is_string($galleryPath) || trim($galleryPath) === '') {
        $entry = [
            'id' => 'galleries_root', 'group' => 'storage', 'label' => 'Gallery storage',
            'label_key' => 'admin.configuration_audit.setting.galleries_root',
            'specialized_route' => 'admin_storage_statistics',
        ];
        $findings[] = configuration_audit_finding(
            $entry, 'missing_required', 'missing', null, 'environment', 'status',
            ['severity' => 'critical'],
        );
    }
    $google = google_auth_config();
    $coverage = array_merge($coverage, ['google_login.enabled', 'google_login.client_id', 'google_login.client_secret']);
    if ($google['enabled'] && !google_auth_configuration_ready($google)) {
        $findings[] = configuration_audit_finding(
            [
                'id' => 'google_login', 'key' => 'google_login.enabled', 'group' => 'integrations',
                'label' => 'Google sign-in', 'label_key' => 'admin.configuration_audit.setting.google_login',
                'specialized_route' => 'admin_account',
            ],
            'missing_required', 'missing', 'disabled', 'environment', 'status',
            [
                'severity' => 'warning', 'non_default' => true,
                'state' => [
                    'client_id_configured' => $google['client_id'] !== '',
                    'client_secret_configured' => $google['client_secret'] !== '',
                ],
            ],
        );
    }
    // The 202607120001 cleanup migration is the authority for this retired namespace.
    $legacy = [
        'experimental_upload_enabled', 'experimental_upload_default_worker_count',
        'experimental_upload_max_worker_count', 'experimental_upload_hard_worker_cap',
        'experimental_upload_batch_size_policy', 'experimental_upload_zip_size_threshold_ratio',
        'experimental_upload_max_items_per_batch', 'experimental_upload_max_zip_batch_bytes',
        'experimental_thumbnail_rebuild_source_chunk_bytes',
    ];
    foreach ($legacy as $id) {
        if (!array_key_exists($id, $raw)) {
            continue;
        }
        $coverage[] = $id;
        $findings[] = configuration_audit_finding(
            [
                'id' => $id, 'group' => 'uploads',
                'label' => 'Retired browser upload setting',
                'label_key' => 'admin.configuration_audit.setting.legacy_upload',
                'specialized_route' => 'admin_upload_settings',
            ],
            'legacy', 'configured', null, 'configured', 'status',
            ['reason' => 'legacy_key'],
        );
    }
    return ['coverage' => $coverage, 'findings' => $findings];
}

/**
 * Evaluate known configuration using one fresh app-settings bulk read.
 * @param float $deadline Absolute monotonic nanosecond deadline from hrtime().
 * @return array{coverage:list<string>,findings:array<string,array<string,mixed>>}
 *     Sorted, locale-independent observations ready for atomic publication.
 */
function configuration_audit_evaluate(float $deadline): array
{
    $raw = configuration_audit_model_settings();
    $previous = $GLOBALS['cms_app_settings_cache'] ?? [];
    $wasLoaded = $GLOBALS['cms_app_settings_cache_loaded'] ?? false;
    $GLOBALS['cms_app_settings_cache'] = $raw;
    $GLOBALS['cms_app_settings_cache_loaded'] = true;
    try {
        $registry = admin_settings_registry_projection(false, onlyIds: CONFIGURATION_AUDIT_REGISTRY_IDS);
        $coverage = [];
        $findings = [];
        foreach ($registry as $entry) {
            $coverage[] = $entry['key'];
            $finding = configuration_audit_compare($entry, $raw);
            if ($finding !== null) {
                $findings[$finding['id']] = $finding;
            }
        }
        $uploads = browser_upload_settings();
        $workerOrder = ['default_worker_count', 'max_worker_count', 'hard_worker_cap'];
        $workers = [];
        foreach ($workerOrder as $worker) {
            $key = 'browser_upload_' . $worker;
            $effective = (string) $uploads[$worker];
            $workers[$worker] = $raw[$key] ?? $effective;
            if (!ctype_digit(trim($workers[$worker]))) {
                $workers[$worker] = $effective;
            }
        }
        if ((int) $workers['default_worker_count'] > (int) $workers['max_worker_count']
            || (int) $workers['max_worker_count'] > (int) $workers['hard_worker_cap']
        ) {
            $entry = $registry['browser_upload_default_worker_count'];
            $finding = configuration_audit_finding(
                $entry, 'conflicting', (string) $uploads['default_worker_count'], $entry['default'],
                'fallback', 'value',
                [
                    'rule' => 'upload_workers', 'reason' => 'upload_workers_conflict',
                    'severity' => 'warning',
                    'state' => array_map(static fn(string $value): int => (int) $value, $workers),
                ],
            );
            $findings[$finding['id']] = $finding;
        }
        foreach ([
            configuration_audit_telemetry(),
            configuration_audit_features($raw),
            configuration_audit_domains($raw),
        ] as $domain) {
            if (hrtime(true) > $deadline) {
                throw new RuntimeException('Configuration Audit deadline exceeded.');
            }
            $coverage = array_merge($coverage, $domain['coverage']);
            foreach ($domain['findings'] as $finding) {
                $findings[$finding['id']] = $finding;
            }
        }
        $coverage = array_values(array_unique($coverage));
        sort($coverage);
        ksort($findings);
        return ['coverage' => $coverage, 'findings' => $findings];
    } finally {
        $GLOBALS['cms_app_settings_cache'] = $previous;
        $GLOBALS['cms_app_settings_cache_loaded'] = $wasLoaded;
    }
}
