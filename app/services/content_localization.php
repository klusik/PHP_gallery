<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/content_localization.php
 * Module Type: Service Module
 *
 * Purpose:
 *   Resolves and persists optional multilingual gallery and image content.
 *
 * Responsibilities:
 *   - Keep supported content languages aligned with maintained UI languages
 *   - Preserve base title/description fields as source content
 *   - Batch-load translated overlays without public N+1 queries
 *   - Apply independent title and description fallback
 *   - Validate and persist Admin translation mutations
 *
 * Author:
 *   Rudolf Klusal
 */

declare(strict_types=1);

namespace Gallery\Services;

use InvalidArgumentException;
use RuntimeException;
use function Gallery\Core\now_sql;

/**
 * Type: string
 * Units: entity-type identifier
 * Scope: content localization storage and translation lookups
 * Consumers: content_localization_storage and its schema/row helpers
 * Rationale: select the gallery translation table and owner column.
 * Value: `gallery`
 */
const CONTENT_LOCALIZATION_ENTITY_GALLERY = 'gallery';

/**
 * Type: string
 * Units: entity-type identifier
 * Scope: content localization storage and translation lookups
 * Consumers: content_localization_storage and its schema/row helpers
 * Rationale: select the image translation table and owner column.
 * Value: `image`
 */
const CONTENT_LOCALIZATION_ENTITY_IMAGE = 'image';

/** @var null|callable(string,array<int>,?string):array<int,array<string,array<string,mixed>>> */
$contentLocalizationLoaderForTests = null;

/**
 * Return content languages in the canonical maintained selector order.
 *
 * @return array<int,string> Supported two-letter language codes.
 */
function content_supported_languages(): array
{
    return translation_supported_languages();
}

/**
 * Return whether translated authored gallery/photo content is globally enabled.
 *
 * Interface language remains independent and continues to use the normal UI
 * translation catalogs even when this authored-content capability is disabled.
 *
 * @return bool True when public authored-content resolution and Admin translation editing are enabled.
 */
function content_localization_enabled(): bool
{
    return (
        !function_exists(__NAMESPACE__
            . '\feature_capability_effective_enabled')
            || feature_capability_effective_enabled('multilingual_content')
    );
}

/**
 * Return the Open Graph locale for one supported content language.
 *
 * @param string $language Supported two-letter code.
 * @return string Open Graph locale identifier.
 */
function content_language_og_locale(string $language): string
{
    return match (content_language_normalize($language)) {
        'cs' => 'cs_CZ',
        'de' => 'de_DE',
        'sv' => 'sv_SE',
        default => 'en_GB',
    };
}

/**
 * Normalize an optional content language.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $language Optional value cast to a language-code string before support checking.
 * @return ?string Supported normalized code, or null for unspecified/invalid values.
 */
function content_language_normalize(mixed $language): ?string
{
    $normalized = translation_normalize_language_code((string) $language);
    return in_array($normalized, content_supported_languages(), true)
        ? $normalized
        : null;
}

/**
 * Return validated storage metadata for one localization entity type.
 *
 * @param string $entityType Gallery or image architecture identifier.
 * @return array{table:string,owner_column:string,base_table:string} Storage metadata.
 */
function content_localization_storage(string $entityType): array
{
    if ($entityType === CONTENT_LOCALIZATION_ENTITY_GALLERY) {
        return [
            'table' => 'gallery_translations',
            'owner_column' => 'gallery_id',
            'base_table' => 'galleries',
        ];
    }
    if ($entityType === CONTENT_LOCALIZATION_ENTITY_IMAGE) {
        return [
            'table' => 'image_translations',
            'owner_column' => 'image_id',
            'base_table' => 'images',
        ];
    }
    throw new InvalidArgumentException(
        'Unsupported localized content entity type.',
    );
}

/**
 * Return structured schema readiness for one localized entity type.
 *
 * @param string $entityType Gallery or image architecture identifier.
 * @return array<string,mixed> Three-state feature inspection result.
 */
function content_localization_schema_status(string $entityType): array
{
    $storage = content_localization_storage($entityType);
    return schema_inspection_feature('content_localization_' . $entityType, [
        schema_inspection_column($storage['base_table'], 'content_language'),
        schema_inspection_table($storage['table']),
        schema_inspection_column($storage['table'], $storage['owner_column']),
        schema_inspection_column($storage['table'], 'language_code'),
        schema_inspection_column($storage['table'], 'title'),
        schema_inspection_column($storage['table'], 'description'),
    ]);
}

/**
 * Return whether localized storage is conclusively available.
 *
 * @param string $entityType Gallery or image architecture identifier.
 * @return bool True for complete schema.
 */
function content_localization_schema_ready(string $entityType): bool
{
    return schema_inspection_is_available(content_localization_schema_status(
        $entityType,
    ));
}

/**
 * Install an isolated translation-row loader for standalone tests.
 *
 * @param null|callable(string,list<int>,?string):array<int,array<string,array<string,mixed>>> $loader Test loader returning entity/language keyed translation rows.
 * @return void Replaces the test loader and clears request-local translation caches.
 */
function content_localization_set_loader_for_tests(?callable $loader): void
{
    global $contentLocalizationLoaderForTests;
    $contentLocalizationLoaderForTests = $loader;
    content_localization_reset_request_cache();
}

/** Clear request-local translated-row caches.
 * @return void Resets the cache used by subsequent translation lookups.
 */
function content_localization_reset_request_cache(): void
{
    $GLOBALS['content_localization_request_cache'] = [];
}

/**
 * Load translations for entity IDs, grouped by owner and language.
 *
 * @param string $entityType Gallery or image architecture identifier.
 * @param array<int,int> $entityIds Entity identifiers.
 * @param ?string $language Optional single supported language.
 * @return array<int,array<string,array<string,mixed>>> Rows grouped by entity and language.
 */
function content_translation_rows(
    string $entityType,
    array $entityIds,
    ?string $language = null,
): array {
    global $contentLocalizationLoaderForTests;
    $storage = content_localization_storage($entityType);
    $entityIds = array_values(array_unique(array_filter(
        array_map('intval', $entityIds),
        static fn(int $id): bool => $id > 0,
    )));
    $language = $language === null
        ? null
        : content_language_normalize($language);
    if ($entityIds === []) {
        return [];
    }

    sort($entityIds);
    $cacheKey =
        $entityType . ':' . implode(',', $entityIds) . ':' . ($language ?? '*');
    $cache = $GLOBALS['content_localization_request_cache'] ?? [];
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    if (is_callable($contentLocalizationLoaderForTests)) {
        $grouped = $contentLocalizationLoaderForTests(
            $entityType,
            $entityIds,
            $language,
        );
        $GLOBALS['content_localization_request_cache'][$cacheKey] = $grouped;
        return $grouped;
    }
    if (!content_localization_schema_ready($entityType)) {
        $GLOBALS['content_localization_request_cache'][$cacheKey] = [];
        return [];
    }

    $grouped = [];
    foreach (\Gallery\Models\content_localization_model_rows(
        $entityType,
        $entityIds,
        $language,
    ) as $row) {
        $ownerId = (int) ($row['owner_id'] ?? 0);
        $rowLanguage = content_language_normalize(
            $row['language_code'] ?? null,
        );
        if ($ownerId > 0 && $rowLanguage !== null) {
            $grouped[$ownerId][$rowLanguage] = $row;
        }
    }
    $GLOBALS['content_localization_request_cache'][$cacheKey] = $grouped;
    return $grouped;
}

/**
 * Resolve one entity's title and description for a requested language.
 *
 * @param array<string,mixed> $entity Gallery or image row.
 * @param string $language Requested viewer language.
 * @param array<string,array<string,mixed>> $translations Preloaded rows keyed by language.
 * @param bool $fallbackMissingFields Whether blank translated fields fall back independently.
 * @return array{title:string,description:string,requested_language:string,source_language:?string,title_source:string,description_source:string,translation:?array<string,mixed>} Resolved authored fields with source/fallback language metadata and the selected translation row when present.
 */
function content_localized_fields(
    array $entity,
    string $language,
    array $translations = [],
    bool $fallbackMissingFields = true,
): array {
    $requested = content_language_normalize(
        $language,
    ) ?? translation_default_language();
    $sourceLanguage = content_language_normalize(
        $entity['content_language'] ?? null,
    );
    $translation = content_localization_enabled()
    && isset($translations[$requested])
    && is_array($translations[$requested])
        ? $translations[$requested]
        : null;
    $baseTitle = trim((string) ($entity['title'] ?? ''));
    $baseDescription = (string) ($entity['description'] ?? '');
    $translatedTitle = trim((string) ($translation['title'] ?? ''));
    $translatedDescription = (string) ($translation['description'] ?? '');
    $useTranslation = $translation !== null && $requested !== $sourceLanguage;
    $useTranslatedTitle =
        $useTranslation && ($translatedTitle !== '' || !$fallbackMissingFields);
    $useTranslatedDescription =
        $useTranslation
        && (trim($translatedDescription) !== '' || !$fallbackMissingFields);

    return [
        'title' => $useTranslatedTitle ? $translatedTitle : $baseTitle,
        'description' => $useTranslatedDescription
            ? $translatedDescription
            : $baseDescription,
        'requested_language' => $requested,
        'source_language' => $sourceLanguage,
        'title_source' => $useTranslatedTitle ? 'translation' : 'source',
        'description_source' => $useTranslatedDescription
            ? 'translation'
            : 'source',
        'translation' => $translation,
    ];
}

/**
 * Localize a batch of entities without per-row queries.
 *
 * @param string $entityType Gallery or image architecture identifier.
 * @param array<int,array<string,mixed>> $entities Entity rows.
 * @param ?string $language Explicit language override, or null for the effective request language.
 * @return array<int,array<string,mixed>> Rows with resolved title/description and localization metadata.
 */
function content_localize_entities(
    string $entityType,
    array $entities,
    ?string $language = null,
): array {
    $language = $language ?? translation_active_language();
    // Virtual Smart Gallery IDs belong to a separate table without authored
    // translations; they must never receive a physical gallery's overlay.
    $ids = array_map(
        static fn(array $entity): int => !empty($entity['__smart_gallery'])
            ? 0
            : (int) ($entity['id'] ?? 0),
        $entities,
    );
    $translations = content_localization_enabled()
        ? content_translation_rows($entityType, $ids, $language)
        : [];
    foreach ($entities as &$entity) {
        if (!empty($entity['__smart_gallery'])) {
            continue;
        }
        $id = (int) ($entity['id'] ?? 0);
        // Repeated presentation passes and language changes must resolve from
        // canonical source text, never from an earlier translated overlay.
        if (isset($entity['_content_localization'])) {
            $entity['title'] = (string) (
                $entity['source_title']
                ?? $entity['title']
                ?? ''
            );
            $entity['description'] = (string) (
                $entity['source_description']
                ?? $entity['description']
                ?? ''
            );
        }
        // A photo translation is one visible caption variant. Once present, its
        // blank field stays blank so source-language text is not mixed beneath
        // translated photo text. Galleries retain independent field fallback.
        $resolved = content_localized_fields(
            $entity,
            $language,
            $translations[$id] ?? [],
            $entityType !== 'image',
        );
        $entity['source_title'] = (string) ($entity['title'] ?? '');
        $entity['source_description'] = (string) ($entity['description'] ?? '');
        $entity['title'] = $resolved['title'];
        $entity['description'] = $resolved['description'];
        $entity['_content_localization'] = $resolved;
    }
    unset($entity);
    return $entities;
}

/**
 * Localize one entity using the shared batch path.
 *
 * @param string $entityType Gallery or image architecture identifier.
 * @param array<string,mixed> $entity Entity row.
 * @param ?string $language Explicit language override, or null for the effective request language.
 * @return array<string,mixed> Localized entity row.
 */
function content_localize_entity(
    string $entityType,
    array $entity,
    ?string $language = null,
): array {
    return content_localize_entities($entityType, [$entity], $language)[0];
}

/**
 * Persist one entity's source-language tag and complete submitted translations.
 *
 * @param string $entityType Gallery or image architecture identifier.
 * @param int $entityId Owning entity identifier.
 * @param scalar|array<array-key,mixed>|object{}|resource|null $sourceLanguage Optional language-code candidate normalized against supported content languages.
 * @param array<array-key,mixed>|scalar|object{}|resource|null $translations Submitted language-keyed rows shaped as array{title?:mixed,description?:mixed}; malformed rows and non-array input are treated as empty input.
 * @return void Normalizes and persists the entity's source language and complete translation set, clearing the request cache afterward; invalid storage state throws RuntimeException.
 */
function content_save_localizations(
    string $entityType,
    int $entityId,
    mixed $sourceLanguage,
    mixed $translations,
): void {
    if ($entityId < 1 || !content_localization_schema_ready($entityType)) {
        throw new RuntimeException(
            'Multilingual content storage is unavailable. Apply pending database migrations and try again.',
        );
    }
    $normalizedSource = content_language_normalize($sourceLanguage);
    $submitted = is_array($translations) ? $translations : [];
    $normalizedRows = [];
    foreach (content_supported_languages() as $language) {
        if ($language === $normalizedSource) {
            $normalizedRows[$language] = null;
            continue;
        }
        $row = is_array($submitted[$language] ?? null)
            ? $submitted[$language]
            : [];
        $title = trim((string) ($row['title'] ?? ''));
        $description = (string) ($row['description'] ?? '');
        $normalizedRows[$language] =
            $title === '' && trim($description) === ''
                ? null
                : [
                    'title' => $title !== '' ? $title : null,
                    'description' => trim($description) !== ''
                        ? $description
                        : null,
                ];
    }
    \Gallery\Models\content_localization_model_save(
        $entityType,
        $entityId,
        $normalizedSource,
        $normalizedRows,
        now_sql(),
    );
    content_localization_reset_request_cache();
}
