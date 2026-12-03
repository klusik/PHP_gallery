<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/feature_policy_adapters_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Protects capability persistence adapters and fresh-install seeding semantics.
 *
 * Responsibilities:
 *   - Verify generic app-setting capability sources read and write canonical persisted values
 *   - Verify lazy domain adapters delegate to existing domain-owned setters
 *   - Verify thumbnail batching preserves its legacy environment fallback without shadowing saved state
 *   - Verify Gallery Trash master writes preserve subordinate Trash preferences
 *   - Verify fresh-install defaults never overwrite explicit persisted administrator state
 *   - Verify fresh-install seeding is idempotent through its lifecycle marker
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Domain functions below are focused stubs for adapter behavior, not alternate production owners.
 *   - Keep comments and docstrings intact when modifying this file.
 */

declare(strict_types=1);

namespace Gallery\Services {
    /**
     * Count translation calls while returning deterministic fixture text.
     *
     * @param string $key Translation lookup key and fallback when no string is supplied.
     * @param string|array<string,scalar|null>|null $fallback String text to return; interpolation maps and null use the key.
     * @param array<string,scalar|null> $parameters Scalar replacements keyed by placeholder name.
     * @return string The translated fallback after placeholder replacement.
     */
    function t(
        string $key,
        string|array|null $fallback = null,
        array $parameters = [],
    ): string {
        $GLOBALS['feature_policy_adapter_translation_calls'] =
            ($GLOBALS['feature_policy_adapter_translation_calls'] ?? 0) + 1;
        $text = is_string($fallback) ? $fallback : $key;
        foreach ($parameters as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }

    /**
     * Return one in-memory application setting.
     *
     * @param string $key Setting name to read.
     * @param ?string $default Value returned when the setting is absent.
     * @return ?string Stored setting value, or the supplied default.
     */
    function app_setting(string $key, ?string $default = null): ?string
    {
        return array_key_exists(
            $key,
            $GLOBALS['feature_policy_adapter_settings'] ?? [],
        )
            ? (string) $GLOBALS['feature_policy_adapter_settings'][$key]
            : $default;
    }

    /** Persist one in-memory application setting.
     *
     * @param string $key Setting identifier to update.
     * @param string $value New serialized setting value.
     * @return void Replace the value at the key in fixture state.
     */
    function set_app_setting(string $key, string $value): void
    {
        $GLOBALS['feature_policy_adapter_settings'][$key] = $value;
    }

    /** Return the isolated Gallery Trash master state.
     *
     * @return bool Whether Gallery Trash is enabled by its saved setting.
     */
    function gallery_trash_enabled(): bool
    {
        return app_setting('gallery_trash_enabled', '1') !== '0';
    }

    /** Return the isolated Gallery Trash automatic-purge preference.
     *
     * @return bool Whether the saved setting enables automatic purge.
     */
    function gallery_trash_auto_purge_enabled(): bool
    {
        return app_setting('gallery_trash_auto_purge_enabled', '0') !== '0';
    }

    /** Return the isolated Gallery Trash retention period.
     *
     * @return int Configured number of retention days.
     */
    function gallery_trash_retention_days(): int
    {
        return (int) app_setting('gallery_trash_retention_days', '30');
    }

    /** Return the isolated Gallery Trash purge batch size.
     *
     * @return int Configured maximum entries per purge batch.
     */
    function gallery_trash_purge_batch_size(): int
    {
        return (int) app_setting('gallery_trash_purge_batch', '77');
    }

    /**
     * Persist isolated compound Gallery Trash settings and record delegated values.
     *
     * @param bool $enabled Whether Gallery Trash is enabled.
     * @param bool $autoPurge Whether automatic purge is enabled.
     * @param int $retentionDays Number of days to retain trashed galleries.
     * @param int $batchSize Maximum items in one purge batch.
     * @return void
     */
    function set_gallery_trash_settings(
        bool $enabled,
        bool $autoPurge,
        int $retentionDays,
        int $batchSize,
    ): void {
        $GLOBALS['feature_policy_adapter_trash_write'] = [
            $enabled,
            $autoPurge,
            $retentionDays,
            $batchSize,
        ];
        set_app_setting('gallery_trash_enabled', $enabled ? '1' : '0');
    }

    /** Return the isolated thumbnail warmup master state.
     *
     * @return bool Whether background thumbnail warmup is enabled.
     */
    function thumbnail_warmup_enabled(): bool
    {
        return app_setting('thumbnail_background_warmup_enabled', '1') !== '0';
    }

    /**
     * Persist the isolated thumbnail warmup master state.
     *
     * @param bool $enabled Whether background thumbnail warmup is enabled.
     * @return void
     */
    function set_thumbnail_warmup_enabled(bool $enabled): void
    {
        set_app_setting(
            'thumbnail_background_warmup_enabled',
            $enabled ? '1' : '0',
        );
    }

    /** Return the isolated development diagnostics state.
     *
     * @return bool Whether development diagnostics are enabled.
     */
    function dev_mode_enabled(): bool
    {
        return app_setting('dev_mode_enabled', '0') !== '0';
    }

    /** Persist the isolated development diagnostics state.
     *
     * @param bool $enabled Whether diagnostics should be enabled.
     * @return void Store the matching '1' or '0' setting value.
     */
    function set_dev_mode_enabled(bool $enabled): void
    {
        set_app_setting('dev_mode_enabled', $enabled ? '1' : '0');
    }

    /** Return the isolated automatic-update state.
     *
     * @return bool Whether application automatic updates are enabled.
     */
    function application_autoupdate_enabled(): bool
    {
        return app_setting('application_autoupdate_enabled', '1') !== '0';
    }

    /** Persist the isolated automatic-update state.
     *
     * @param bool $enabled Whether automatic updates should be enabled.
     * @return void Store the matching '1' or '0' setting value.
     */
    function set_application_autoupdate_enabled(bool $enabled): void
    {
        set_app_setting('application_autoupdate_enabled', $enabled ? '1' : '0');
    }
}

namespace {
    use function Gallery\Services\feature_capability_configured_enabled;
    use function Gallery\Services\feature_capability_seed_fresh_install_defaults
    ;
    use function Gallery\Services\feature_capability_definitions;
    use function Gallery\Services\feature_capability_source_has_explicit_value;
    use function Gallery\Services\feature_capability_source_read;
    use function Gallery\Services\feature_capability_source_setting_key;
    use function Gallery\Services\feature_capability_source_write;
    use function Gallery\Services\save_feature_flags_from_post;

    /** Throw when one persistence-adapter expectation fails.
     *
     * @param bool $condition Whether the asserted adapter contract holds.
     * @param string $label Failure explanation.
     * @return void Throw RuntimeException when the condition is false.
     */
    function feature_policy_adapter_assert(bool $condition, string $label): void
    {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    $root = dirname(__DIR__);
    require_once $root . '/app/services/feature_flags.php';

    $GLOBALS['feature_policy_adapter_settings'] = [];
    unset($GLOBALS['feature_policy_adapter_trash_write']);

    $appSettingDefinition = [
        'source' => [
            'type' => 'app_setting',
            'key' => 'isolated_feature_enabled',
        ],
        'default_enabled' => false,
    ];
    feature_policy_adapter_assert(
        feature_capability_source_setting_key(
            'isolated_feature',
            $appSettingDefinition,
        ) === 'isolated_feature_enabled',
        'App-setting sources must expose their existing persisted key.',
    );
    feature_policy_adapter_assert(
        !feature_capability_source_has_explicit_value(
            'isolated_feature',
            $appSettingDefinition,
        ),
        'Missing app-setting sources must not look explicitly configured.',
    );
    feature_policy_adapter_assert(
        !feature_capability_source_read(
            'isolated_feature',
            $appSettingDefinition,
        ),
        'App-setting sources must honor their canonical default.',
    );
    feature_policy_adapter_assert(
        feature_capability_source_write(
            'isolated_feature',
            $appSettingDefinition,
            true,
        ),
        'App-setting sources must accept writes through the generic adapter layer.',
    );
    feature_policy_adapter_assert(
        feature_capability_source_read(
            'isolated_feature',
            $appSettingDefinition,
        )
            && feature_capability_source_has_explicit_value(
                'isolated_feature',
                $appSettingDefinition,
            ),
        'Generic app-setting writes must become explicit configured state.',
    );

    $trashDefinition = [
        'source' => ['type' => 'domain_adapter', 'adapter' => 'gallery_trash'],
        'default_enabled' => true,
    ];
    $GLOBALS['feature_policy_adapter_settings']['gallery_trash_auto_purge_enabled'] = '1';
    $GLOBALS['feature_policy_adapter_settings']['gallery_trash_retention_days'] = '45';
    $GLOBALS['feature_policy_adapter_settings']['gallery_trash_purge_batch'] = '91';
    feature_policy_adapter_assert(
        feature_capability_source_setting_key('gallery_trash', $trashDefinition)
            === 'gallery_trash_enabled',
        'Gallery Trash adapter must expose the existing master setting key.',
    );
    feature_policy_adapter_assert(
        feature_capability_source_write(
            'gallery_trash',
            $trashDefinition,
            false,
        ),
        'Gallery Trash adapter must delegate master writes to the existing domain setter.',
    );
    feature_policy_adapter_assert(
        ($GLOBALS['feature_policy_adapter_trash_write'] ?? null) === [
            false,
            true,
            45,
            91,
        ],
        'Gallery Trash adapter must preserve subordinate purge, retention, and batch preferences.',
    );

    foreach ([
        'thumbnail_warmup' => [
            'setting' => 'thumbnail_background_warmup_enabled',
            'default' => true,
        ],
        'development_diagnostics' => [
            'setting' => 'dev_mode_enabled',
            'default' => false,
        ],
        'automatic_updates' => [
            'setting' => 'application_autoupdate_enabled',
            'default' => true,
        ],
    ] as $adapterId => $expectation) {
        $definition = [
            'source' => ['type' => 'domain_adapter', 'adapter' => $adapterId],
            'default_enabled' => $expectation['default'],
        ];
        feature_policy_adapter_assert(
            feature_capability_source_setting_key($adapterId, $definition)
                === $expectation['setting'],
            'Domain adapter must expose its existing persisted master key: '
                . $adapterId,
        );
        feature_policy_adapter_assert(
            feature_capability_source_write($adapterId, $definition, false),
            'Domain adapter must accept canonical OFF writes: ' . $adapterId,
        );
        feature_policy_adapter_assert(
            (
                $GLOBALS['feature_policy_adapter_settings'][$expectation['setting']]
                ?? null
            ) === '0',
            'Domain adapter must delegate to the existing domain setter: '
                . $adapterId,
        );
    }

    $legacyThumbnailBatch = [
        'source' => [
            'type' => 'domain_adapter',
            'adapter' => 'thumbnail_batch',
        ],
        'default_enabled' => true,
    ];
    feature_policy_adapter_assert(
        feature_capability_source_setting_key(
            'thumbnail_batch',
            $legacyThumbnailBatch,
        ) === 'feature_flag.thumbnail_batch.enabled',
        'Thumbnail batching must expose its one canonical persisted setting key.',
    );
    $priorEnvironment = getenv('PHP_GALLERY_THUMBNAIL_BATCH_V1');
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1');
    feature_policy_adapter_assert(
        feature_capability_source_read(
            'thumbnail_batch',
            $legacyThumbnailBatch,
        ),
        'A missing thumbnail-batch preference with no legacy override defaults ON.',
    );
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=1');
    feature_policy_adapter_assert(
        feature_capability_source_read(
            'thumbnail_batch',
            $legacyThumbnailBatch,
        ),
        'The explicit legacy environment opt-in remains honored when no setting exists.',
    );
    foreach (['0', 'true', 'invalid'] as $legacyValue) {
        putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=' . $legacyValue);
        feature_policy_adapter_assert(
            !feature_capability_source_read(
                'thumbnail_batch',
                $legacyThumbnailBatch,
            ),
            'Legacy environment OFF or malformed values must fail closed.',
        );
    }
    $GLOBALS['feature_policy_adapter_settings'][
        'feature_flag.thumbnail_batch.enabled'
    ] = '0';
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=1');
    feature_policy_adapter_assert(
        !feature_capability_source_read(
            'thumbnail_batch',
            $legacyThumbnailBatch,
        ),
        'A saved OFF preference must override the legacy environment opt-in.',
    );
    feature_policy_adapter_assert(
        feature_capability_seed_fresh_install_defaults([
            'thumbnail_batch' => feature_capability_definitions()['thumbnail_batch'],
        ]) === []
            && ($GLOBALS['feature_policy_adapter_settings'][
                'feature_flag.thumbnail_batch.enabled'
            ] ?? null) === '0',
        'Fresh seeding must retain a saved thumbnail-batch OFF choice.',
    );
    feature_policy_adapter_assert(
        feature_capability_seed_fresh_install_defaults([
            'thumbnail_batch' => feature_capability_definitions()['thumbnail_batch'],
        ]) === []
            && ($GLOBALS['feature_policy_adapter_settings'][
                'feature_flag.thumbnail_batch.enabled'
            ] ?? null) === '0',
        'Repeated fresh seeding must preserve a saved thumbnail-batch OFF choice.',
    );
    $GLOBALS['feature_policy_adapter_settings'][
        'feature_flag.thumbnail_batch.enabled'
    ] = 'malformed';
    feature_policy_adapter_assert(
        !feature_capability_source_read(
            'thumbnail_batch',
            $legacyThumbnailBatch,
        ),
        'Malformed persisted state must fail closed instead of falling back to ON.',
    );
    $GLOBALS['feature_policy_adapter_settings'][
        'feature_flag.thumbnail_batch.enabled'
    ] = '1';
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=0');
    feature_policy_adapter_assert(
        feature_capability_source_read(
            'thumbnail_batch',
            $legacyThumbnailBatch,
        ),
        'A saved ON preference must override the legacy environment opt-out.',
    );
    unset($GLOBALS['feature_policy_adapter_settings'][
        'feature_flag.thumbnail_batch.enabled'
    ]);
    unset($GLOBALS['feature_policy_adapter_settings'][
        'feature_capability.fresh_defaults_seeded'
    ]);
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=0');
    $thumbnailBatchDefinition = feature_capability_definitions()['thumbnail_batch'];
    feature_policy_adapter_assert(
        feature_capability_seed_fresh_install_defaults([
            'thumbnail_batch' => $thumbnailBatchDefinition,
        ]) === ['thumbnail_batch']
            && ($GLOBALS['feature_policy_adapter_settings'][
                'feature_flag.thumbnail_batch.enabled'
            ] ?? null) === '1',
        'Fresh-install seeding must persist thumbnail batching ON despite a legacy OFF override.',
    );
    feature_policy_adapter_assert(
        feature_capability_seed_fresh_install_defaults([
            'thumbnail_batch' => $thumbnailBatchDefinition,
        ]) === []
            && ($GLOBALS['feature_policy_adapter_settings'][
                'feature_flag.thumbnail_batch.enabled'
            ] ?? null) === '1',
        'Repeated fresh seeding must preserve the persisted thumbnail-batch choice.',
    );
    if ($priorEnvironment === false) {
        putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1');
    } else {
        putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=' . $priorEnvironment);
    }

    $GLOBALS['feature_policy_adapter_settings'] = [];
    $adminRevision = \Gallery\Services\feature_capability_registry_revision();
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=1');
    $adminOff = save_feature_flags_from_post([
        'feature_registry_revision' => $adminRevision,
        'feature_changes' => ['thumbnail_batch' => '0'],
    ]);
    feature_policy_adapter_assert(
        ($adminOff['changed_count'] ?? -1) === 1
            && ($GLOBALS['feature_policy_adapter_settings'][
                'feature_flag.thumbnail_batch.enabled'
            ] ?? null) === '0'
            && !\Gallery\Services\feature_capability_configured_enabled(
                'thumbnail_batch',
            )
            && !\Gallery\Services\feature_capability_effective_enabled(
                'thumbnail_batch',
            ),
        'The generic Admin Features save path must persist OFF and override legacy environment ON.',
    );
    feature_policy_adapter_assert(
        (save_feature_flags_from_post([
            'feature_registry_revision' => $adminRevision,
            'feature_changes' => ['thumbnail_batch' => '0'],
        ])['changed_count'] ?? -1) === 0,
        'Repeated Admin OFF saves must preserve the canonical preference without another transition.',
    );
    if ($priorEnvironment === false) {
        putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1');
    } else {
        putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=' . $priorEnvironment);
    }

    // Fresh-install seeding writes only declared defaults and then becomes idempotent.
    $GLOBALS['feature_policy_adapter_settings'] = [];
    $freshDefinitions = [
        'fresh_optional' => [
            'source' => [
                'type' => 'app_setting',
                'key' => 'fresh_optional_enabled',
            ],
            'default_enabled' => true,
            'fresh_default_enabled' => false,
        ],
    ];
    $seeded = feature_capability_seed_fresh_install_defaults($freshDefinitions);
    feature_policy_adapter_assert(
        $seeded === ['fresh_optional'],
        'Fresh-install seeding must report the settings it initialized.',
    );
    feature_policy_adapter_assert(
        (
            $GLOBALS['feature_policy_adapter_settings']['fresh_optional_enabled']
            ?? null
        ) === '0',
        'Fresh-install seeding must persist the declared fresh default through the source adapter.',
    );
    feature_policy_adapter_assert(
        (
            $GLOBALS['feature_policy_adapter_settings']['feature_capability.fresh_defaults_seeded']
            ?? null
        ) === '1',
        'Fresh-install seeding must persist its lifecycle marker.',
    );
    feature_policy_adapter_assert(
        feature_capability_seed_fresh_install_defaults($freshDefinitions)
            === [],
        'Fresh-install seeding must be idempotent after its lifecycle marker exists.',
    );

    // A failed source write must leave the lifecycle marker unset so setup can retry safely.
    $GLOBALS['feature_policy_adapter_settings'] = [];
    $incompleteDefinitions = [
        'unwritable_optional' => [
            'source' => ['type' => 'app_setting', 'key' => ''],
            'default_enabled' => true,
            'fresh_default_enabled' => false,
        ],
    ];
    feature_policy_adapter_assert(
        feature_capability_seed_fresh_install_defaults($incompleteDefinitions)
            === [],
        'Fresh-install seeding must not report an unaccepted source write.',
    );
    feature_policy_adapter_assert(
        !array_key_exists(
            'feature_capability.fresh_defaults_seeded',
            $GLOBALS['feature_policy_adapter_settings'],
        ),
        'Fresh-install seeding must not mark an incomplete write pass as finished.',
    );

    // An explicit pre-existing value wins even during the first-install lifecycle.
    $GLOBALS['feature_policy_adapter_settings'] = [
        'fresh_optional_enabled' => '1',
    ];
    $seeded = feature_capability_seed_fresh_install_defaults($freshDefinitions);
    feature_policy_adapter_assert(
        $seeded === [],
        'Fresh-install seeding must not report explicitly configured values as seeded.',
    );
    feature_policy_adapter_assert(
        (
            $GLOBALS['feature_policy_adapter_settings']['fresh_optional_enabled']
            ?? null
        ) === '1',
        'Fresh-install seeding must never overwrite explicit persisted state.',
    );

    feature_capability_definitions(false);
    $translationCalls = $GLOBALS['feature_policy_adapter_translation_calls'] ?? 0;
    foreach (['0', '1', '0'] as $enabled) {
        $GLOBALS['feature_policy_adapter_settings']['gallery_trash_enabled'] = $enabled;
        $GLOBALS['feature_policy_adapter_settings']['dev_mode_enabled'] = $enabled;
        feature_policy_adapter_assert(
            feature_capability_configured_enabled('gallery_trash')
                === ($enabled === '1')
                && \Gallery\Services\feature_capability_effective_enabled('gallery_trash')
                    === ($enabled === '1')
                && \Gallery\Services\feature_capability_effective_enabled('development_diagnostics')
                    === ($enabled === '1'),
            'Cached structural metadata must preserve immediate live domain-source changes.',
        );
    }
    feature_policy_adapter_assert(
        $translationCalls === $GLOBALS['feature_policy_adapter_translation_calls'],
        'Live domain policy evaluation must not translate registry labels.',
    );

    echo "Feature policy adapter tests passed.\n";
}
