<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/feature_policy_admin_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Protects capability-dashboard save and dependency presentation semantics.
 *
 * Responsibilities:
 *   - Verify unchanged configured state does not create persistence churn
 *   - Verify one explicit checkbox transition produces one bounded audit transition
 *   - Verify stale registry revisions reject absence-as-disabled form submissions
 *   - Verify dependency-disabled capabilities retain their configured preferences
 *   - Verify the Admin surface renders configured/effective state and registry revision metadata
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 */

declare(strict_types=1);

namespace Gallery\Services {
    /**
     * Return deterministic translated text for the isolated Admin policy test.
     *
     * @param string $key Translation lookup key and fallback when no string is supplied.
     * @param string|array|null $fallback String text to return; arrays and null use the key.
     * @param array<string,scalar|null> $parameters Scalar replacements keyed by placeholder name.
     * @return string The translated fallback after placeholder replacement.
     */
    function t(
        string $key,
        string|array|null $fallback = null,
        array $parameters = [],
    ): string {
        $text = is_string($fallback) ? $fallback : $key;
        foreach ($parameters as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }

    /**
     * Return one in-memory application setting for the isolated Admin policy test.
     *
     * @param string $key Setting name to read.
     * @param ?string $default Value returned when the setting is absent.
     * @return ?string Stored setting value, or the supplied default.
     */
    function app_setting(string $key, ?string $default = null): ?string
    {
        return array_key_exists(
            $key,
            $GLOBALS['feature_policy_admin_settings'] ?? [],
        )
            ? (string) $GLOBALS['feature_policy_admin_settings'][$key]
            : $default;
    }

    /** Persist one in-memory application setting for the isolated Admin policy test.
     *
     * @param string $key Setting identifier to update.
     * @param string $value Stored setting string.
     * @return void Subsequent fixture reads observe the stored value.
     */
    function set_app_setting(string $key, string $value): void
    {
        $GLOBALS['feature_policy_admin_settings'][$key] = $value;
    }
    /** Read the isolated thumbnail domain master. @return bool Whether thumbnail repair is configured on. */
    function thumbnail_warmup_enabled(): bool
    {
        return app_setting('thumbnail_background_warmup_enabled', '1') === '1';
    }
    /** Persist through the isolated domain adapter. @param bool $enabled Requested thumbnail master. @return void Updates the owned setting only. */
    function set_thumbnail_warmup_enabled(bool $enabled): void
    {
        set_app_setting('thumbnail_background_warmup_enabled', $enabled ? '1' : '0');
    }

}

namespace {
    use function Gallery\Services\feature_capability_configured_enabled;
    use function Gallery\Services\feature_capability_definitions;
    use function Gallery\Services\feature_capability_effective_blockers;
    use function Gallery\Services\feature_capability_effective_enabled;
    use function Gallery\Services\feature_capability_registry_revision;
    use function Gallery\Services\feature_flag_summary_counts;
    use function Gallery\Services\save_feature_flags_from_post;
    use function Gallery\Services\set_feature_flag_enabled;

    /** Throw when one Admin capability-dashboard expectation fails.
     *
     * @param bool $condition Whether the checked capability expectation holds.
     * @param string $label Failure context shown when the condition is false.
     * @return void Returns normally when the expectation holds.
     */
    function feature_policy_admin_assert(bool $condition, string $label): void
    {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    /** Return all currently configured enabled editable capability keys.
     *
     * @return list<string> Enabled capability identifiers accepted by the registry.
     */
    function feature_policy_admin_enabled_payload(): array
    {
        $enabled = [];
        foreach (feature_capability_definitions() as $key => $definition) {
            if (
                !empty($definition['editable_on_features'])
                && feature_capability_configured_enabled((string) $key)
            ) {
                $enabled[] = (string) $key;
            }
        }
        return $enabled;
    }

    $root = dirname(__DIR__);
    require_once $root . '/app/services/feature_flags.php';

    $GLOBALS['feature_policy_admin_settings'] = [];
    $priorBatchEnvironment = getenv('PHP_GALLERY_THUMBNAIL_BATCH_V1');
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1');
    $revision = feature_capability_registry_revision();
    feature_policy_admin_assert(
        strlen($revision) === 20,
        'Capability dashboard revision must remain compact and deterministic.',
    );
    feature_policy_admin_assert(
        $revision === feature_capability_registry_revision(),
        'Capability dashboard revision must be deterministic within one registry shape.',
    );
    feature_policy_admin_assert(
        feature_capability_configured_enabled('thumbnail_batch'),
        'A missing saved thumbnail-batch choice must use its ON default.',
    );
    putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=1');
    $batchOff = save_feature_flags_from_post([
        'feature_registry_revision' => $revision,
        'feature_changes' => ['thumbnail_batch' => '0'],
    ]);
    $batchHealth = \Gallery\Services\feature_capability_admin_health_snapshot()
        ['thumbnail_batch'] ?? [];
    feature_policy_admin_assert(
        ($batchOff['changed_count'] ?? -1) === 1
            && !feature_capability_configured_enabled('thumbnail_batch')
            && !feature_capability_effective_enabled('thumbnail_batch')
            && ($GLOBALS['feature_policy_admin_settings'][
                'feature_flag.thumbnail_batch.enabled'
            ] ?? null) === '0'
            && !feature_capability_configured_enabled('thumbnail_batch')
            && ($batchHealth['configured'] ?? null) === false
            && ($batchHealth['effective'] ?? null) === false,
        'Admin OFF must persist canonically and remain authoritative over the legacy environment on repeated reads.',
    );
    if ($priorBatchEnvironment === false) {
        putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1');
    } else {
        putenv('PHP_GALLERY_THUMBNAIL_BATCH_V1=' . $priorBatchEnvironment);
    }

    $unchanged = save_feature_flags_from_post([
        'feature_registry_revision' => $revision,
        'enabled_features' => feature_policy_admin_enabled_payload(),
    ]);
    feature_policy_admin_assert(
        ($unchanged['changed_count'] ?? -1) === 0,
        'Submitting unchanged configured state must not rewrite capability settings.',
    );
    feature_policy_admin_assert(
        ($unchanged['changes'] ?? null) === [],
        'Unchanged capability submission must produce an empty transition audit list.',
    );

    $withoutDownloads = array_values(array_filter(
        feature_policy_admin_enabled_payload(),
        static fn(string $key): bool => $key !== 'downloads',
    ));
    $changed = save_feature_flags_from_post([
        'feature_registry_revision' => $revision,
        'enabled_features' => $withoutDownloads,
    ]);
    feature_policy_admin_assert(
        ($changed['changed_count'] ?? 0) === 1,
        'One explicit checkbox transition must create exactly one capability change.',
    );
    feature_policy_admin_assert(
        ($changed['changes'][0] ?? null) === [
            'key' => 'downloads',
            'old_configured' => true,
            'new_configured' => false,
            'effective' => false,
            'source_surface' => 'admin_features',
        ],
        'Capability transition audit data must remain bounded to key, configured states, effective state, and source surface.',
    );

    $beforeStaleAttempt = $GLOBALS['feature_policy_admin_settings'];
    $staleRejected = false;
    try {
        save_feature_flags_from_post([
            'feature_registry_revision' => str_repeat('0', 20),
            'enabled_features' => [],
        ]);
    } catch (RuntimeException) {
        $staleRejected = true;
    }
    feature_policy_admin_assert(
        $staleRejected,
        'A stale capability-dashboard form must be rejected before absence-as-disabled processing.',
    );
    feature_policy_admin_assert(
        $GLOBALS['feature_policy_admin_settings'] === $beforeStaleAttempt,
        'Rejecting a stale form must not mutate capability state.',
    );

    $missingRevisionRejected = false;
    try {
        save_feature_flags_from_post([
            'enabled_features' => [],
        ]);
    } catch (RuntimeException) {
        $missingRevisionRejected = true;
    }
    feature_policy_admin_assert(
        $missingRevisionRejected,
        'A missing capability-dashboard revision must be rejected before absence-as-disabled processing.',
    );
    feature_policy_admin_assert(
        $GLOBALS['feature_policy_admin_settings'] === $beforeStaleAttempt,
        'Rejecting a revision-less form must not mutate capability state.',
    );

    // Dependency OFF makes Picture Game ineffective but must not rewrite its configured ON preference.
    set_feature_flag_enabled('image_voting', false);
    set_feature_flag_enabled('picture_game', true);
    $dependencyState = save_feature_flags_from_post([
        'feature_registry_revision' => $revision,
        'enabled_features' => feature_policy_admin_enabled_payload(),
    ]);
    feature_policy_admin_assert(
        ($dependencyState['changed_count'] ?? -1) === 0,
        'Dependency-only effective-state changes must not create configured-state writes.',
    );
    feature_policy_admin_assert(
        feature_capability_configured_enabled('picture_game'),
        'Picture Game configured preference must remain ON while Image Voting is OFF.',
    );
    feature_policy_admin_assert(
        !feature_capability_effective_enabled('picture_game'),
        'Picture Game effective state must remain OFF while Image Voting is OFF.',
    );
    feature_policy_admin_assert(
        feature_capability_effective_blockers('picture_game') === [
            'image_voting',
        ],
        'Capability dashboard must identify Image Voting as the direct Picture Game blocker.',
    );
    $effectiveSummary = feature_flag_summary_counts();
    feature_policy_admin_assert(
        $effectiveSummary['enabled']
            === (count(feature_policy_admin_enabled_payload()) - 1),
        'Capability summary must count dependency-blocked configured preferences as effectively disabled.',
    );

    // Scoped autosave preserves both absent flags and domain-owned subsettings.
    $patched = save_feature_flags_from_post([
        'feature_registry_revision' => $revision,
        'feature_changes' => ['downloads' => '1'],
    ]);
    feature_policy_admin_assert(
        $patched['changed_count'] === 1
            && feature_capability_configured_enabled('downloads')
            && !feature_capability_configured_enabled('image_voting')
            && feature_capability_configured_enabled('picture_game'),
        'Scoped autosave must update exactly one requested preference.',
    );
    feature_policy_admin_assert(
        save_feature_flags_from_post([
            'feature_registry_revision' => $revision,
            'feature_changes' => ['downloads' => '1'],
        ])['changed_count'] === 0,
        'Repeating the same scoped state must be idempotent.',
    );
    foreach ([
        ['feature_changes' => ['downloads' => '0', 'unknown_feature' => '1']],
        ['feature_changes' => ['downloads' => 'false']],
        ['feature_changes' => []],
        ['feature_changes' => 'downloads'],
        ['feature_action' => 'unknown_action'],
        ['feature_action' => 'factory_defaults', 'feature_changes' => ['downloads' => '0']],
        ['feature_registry_revision' => 'stale', 'feature_action' => 'factory_defaults'],
    ] as $invalidPatch) {
        $beforeInvalid = $GLOBALS['feature_policy_admin_settings'];
        $rejected = false;
        try {
            save_feature_flags_from_post($invalidPatch + [
                'feature_registry_revision' => $revision,
            ]);
        } catch (RuntimeException) {
            $rejected = true;
        }
        feature_policy_admin_assert(
            $rejected && $GLOBALS['feature_policy_admin_settings'] === $beforeInvalid,
            'Reject the whole invalid or stale patch before writing any flag.',
        );
    }
    $GLOBALS['feature_policy_admin_settings']['telemetry_enabled'] = '0';
    $GLOBALS['feature_policy_admin_settings']['fixture_subordinate'] = 'preserve';
    $factory = save_feature_flags_from_post([
        'feature_registry_revision' => $revision,
        'feature_action' => 'factory_defaults',
    ]);
    foreach (feature_capability_definitions() as $key => $definition) {
        if (empty($definition['editable_on_features'])) {
            continue;
        }
        $expectedFactory = (bool) ($definition['fresh_default_enabled']
            ?? \Gallery\Services\feature_capability_default_enabled($key));
        feature_policy_admin_assert(
            feature_capability_configured_enabled($key) === $expectedFactory,
            'Factory reset must honor each new-installation default: ' . $key,
        );
    }
    feature_policy_admin_assert(
        !feature_capability_configured_enabled('thumbnail_warmup')
            && !feature_capability_configured_enabled('remote_favicon_discovery')
            && $GLOBALS['feature_policy_admin_settings']['telemetry_enabled'] === '0'
            && $GLOBALS['feature_policy_admin_settings']['fixture_subordinate'] === 'preserve',
        'Factory reset must prefer fresh defaults and preserve subordinate data.',
    );
    feature_policy_admin_assert(
        save_feature_flags_from_post([
            'feature_registry_revision' => $revision,
            'feature_action' => 'factory_defaults',
        ])['changed_count'] === 0,
        'Factory reset must be idempotent.',
    );

    $controllerSource = (string) file_get_contents($root
        . '/app/controllers/admin_features.php');
    $viewSource = (string) file_get_contents($root
        . '/app/views/admin_features.php');
    $featurePageSource = $controllerSource . "\n" . $viewSource;
    feature_policy_admin_assert(
        str_contains($featurePageSource, 'name="feature_registry_revision"')
            && str_contains(
                $controllerSource,
                'feature_capability_admin_health_snapshot',
            )
            && str_contains($controllerSource, "health['configured']")
            && str_contains($controllerSource, "health['effective']")
            && str_contains($controllerSource, "definition['behavior_tags']")
            && str_contains($controllerSource, "health['settings_route']")
            && str_contains($controllerSource, "health['source_type']"),
        'Admin > Features must render registry revision, bounded configured/effective health, operational badges, storage source, and specialized-settings discovery.',
    );

    echo "Feature policy Admin tests passed.\n";
}
