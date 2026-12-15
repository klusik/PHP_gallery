<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/gallery_lightbox_mode.php
 * Module Type: Service
 *
 * Purpose:
 *   Resolves public lightbox browsing modes and gallery presentation defaults.
 *
 * Responsibilities:
 *   - Keep the global Theme lightbox mode separate from optional per-gallery overrides
 *   - Normalize mode values before they reach public markup, Admin forms, or database writes
 *   - Keep legacy strip values compatible while storing the public picture_strip value
 *   - Provide readable labels for Theme and gallery editor controls
 *   - Keep upgraded installations safe before the newest gallery column migration is applied
 *   - Normalize versioned playback snapshots and guard explicit preference writes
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
 * Last Updated:
 *   2026-06-01
 */

declare(strict_types=1);

namespace Gallery\Services;

/**
 * Bound the public code while retaining a sufficiently large collision space.
 * Type: int. Units: hexadecimal characters. Scope: stored presentation links.
 * Consumers: presentation_link_code and presentation_link_resolve.
 * Rationale: Eight characters meet the requested maximum and provide 32 bits;
 * database uniqueness and collision retries protect existing link identities.
 */
const PRESENTATION_LINK_CODE_LENGTH = 8;

/**
 * Bound contention/collision work for one explicit share request.
 * Type: int. Units: candidate inserts. Scope: one presentation_link_create call.
 * Consumers: presentation_link_create.
 * Rationale: Thirty-two candidates tolerate collisions without an unbounded
 * public request; exhaustion fails visibly and never replaces an existing row.
 */
const PRESENTATION_LINK_INSERT_ATTEMPTS = 32;

/** Bound one overlay body to a readable desktop-to-mobile type scale.
 * Type: int. Units: CSS pixels. Scope: one description overlay.
 * Consumers: description_overlay_normalize.
 * Rationale: prevent unreadably small text and layout dominating the image.
 */
const DESCRIPTION_OVERLAY_SIZE_MIN = 16;
/** Bound one overlay body to a readable desktop-to-mobile type scale.
 * Type: int. Units: CSS pixels. Scope: one description overlay.
 * Consumers: description_overlay_normalize.
 * Rationale: prevent unbounded type from obscuring the photograph.
 */
const DESCRIPTION_OVERLAY_SIZE_MAX = 64;
/** Restrict font weight to standard 100-step system-font weights.
 * Type: int. Units: CSS font-weight. Scope: one description overlay.
 * Consumers: description_overlay_normalize.
 * Rationale: retain predictable local font rendering across supported stacks.
 */
const DESCRIPTION_OVERLAY_WEIGHT_MIN = 300;
/** Restrict font weight to standard 100-step system-font weights.
 * Type: int. Units: CSS font-weight. Scope: one description overlay.
 * Consumers: description_overlay_normalize.
 * Rationale: retain predictable local font rendering across supported stacks.
 */
const DESCRIPTION_OVERLAY_WEIGHT_MAX = 800;
/** Restrict opacity and shadow strength to percentage values.
 * Type: int. Units: percent. Scope: overlay text and shadow.
 * Consumers: description_overlay_normalize.
 * Rationale: keep transparency controls bounded and easy to understand.
 */
const DESCRIPTION_OVERLAY_PERCENT_MAX = 100;
/** Bound outline thickness around overlay glyphs.
 * Type: int. Units: CSS pixels. Scope: one description overlay.
 * Consumers: description_overlay_normalize.
 * Rationale: keep outlines as a restrained legibility aid.
 */
const DESCRIPTION_OVERLAY_OUTLINE_WIDTH_MAX = 4;
/** Bound the soft shadow blur radius.
 * Type: int. Units: CSS pixels. Scope: one description overlay.
 * Consumers: description_overlay_normalize.
 * Rationale: avoid a shadow becoming a background panel.
 */
const DESCRIPTION_OVERLAY_SHADOW_BLUR_MAX = 24;
/** Use a compact but legible default overlay size.
 * Type: int. Units: CSS pixels. Scope: new and legacy overlay documents.
 * Consumers: description_overlay_defaults.
 * Rationale: maintain photo dominance while remaining readable on mobile.
 */
const DESCRIPTION_OVERLAY_SIZE_DEFAULT = 32;
/** Use a semibold default for contrast across local font stacks.
 * Type: int. Units: CSS font-weight. Scope: new and legacy overlay documents.
 * Consumers: description_overlay_defaults.
 * Rationale: retain a restrained weight that remains readable on varied images.
 */
const DESCRIPTION_OVERLAY_WEIGHT_DEFAULT = 600;
/** Keep the default text outline visually restrained.
 * Type: int. Units: CSS pixels. Scope: new and legacy overlay documents.
 * Consumers: description_overlay_defaults.
 * Rationale: the default shadow supplies legibility, so the outline stays subtle.
 */
const DESCRIPTION_OVERLAY_OUTLINE_WIDTH_DEFAULT = 1;
/** Use a soft shadow as the default contrast aid.
 * Type: int. Units: CSS pixels. Scope: new and legacy overlay documents.
 * Consumers: description_overlay_defaults.
 * Rationale: a soft local shadow improves text contrast without a backdrop.
 */
const DESCRIPTION_OVERLAY_SHADOW_BLUR_DEFAULT = 8;
/** Keep the default shadow visible but restrained.
 * Type: int. Units: percent. Scope: new and legacy overlay documents.
 * Consumers: description_overlay_defaults.
 * Rationale: provide legibility on mixed imagery without opaque shadowing.
 */
const DESCRIPTION_OVERLAY_SHADOW_STRENGTH_DEFAULT = 45;
/** Version the nested overlay grammar independently of gallery JSON.
 * Type: int. Units: schema version. Scope: gallery, Smart Gallery and photo JSON.
 * Consumers: overlay normalizers and resolvers.
 * Rationale: future contract changes can preserve unrelated presentation fields.
 */
const DESCRIPTION_OVERLAY_VERSION = 1;

/**
 * Validate the immutable public short-code grammar before any database work.
 * @param string $code Untrusted path, query or access-gate code.
 * @return bool Whether the code is exactly eight lowercase hex characters.
 */
function presentation_link_code_valid(string $code): bool
{
    return strlen($code) === PRESENTATION_LINK_CODE_LENGTH
        && ctype_xdigit($code) && strtolower($code) === $code;
}

/**
 * Find a root short link's destination without granting any visitor access.
 * @param string $code Untrusted root path/query code.
 * @return array{gallery_kind:string,gallery_id:int|string}|null Valid routing
 *     identity, or null for malformed, unknown or invalid stored ownership.
 * @throws PresentationSchemaUnavailableException On missing/unknown storage.
 */
function presentation_link_destination(string $code): ?array
{
    if (!presentation_link_code_valid($code)) return null;
    presentation_schema_assert_write_available(
        presentation_links_schema_status(),
        'presentation_link_destination',
        t('presentation.link_unavailable'),
    );
    $destination = \Gallery\Models\presentation_link_model_destination($code);
    return $destination !== null
        && in_array($destination['gallery_kind'], ['gallery', 'smart'], true)
        && (int) $destination['gallery_id'] > 0 ? $destination : null;
}

/**
 * Validate and canonicalize a closed version-one presentation snapshot.
 * @param array{autoplay:string,music:string,fullscreen:string,exclusive:string,
 *     interval:string,transition:string,lang:string,source_gallery_id:string}
 *     $input Explicit wire values selected by the HTTP controller.
 * @return array{version:int,autoplay:bool,music:bool,fullscreen:bool,
 *     exclusive:bool,interval:string,transition:string,lang:string,
 *     source_gallery_id:int} Complete immutable snapshot in stable key order.
 * @throws \InvalidArgumentException On unsupported or malformed option values.
 */
function presentation_link_snapshot(array $input): array
{
    $snapshot = ['version' => 1]; // Immutable version-one document grammar.
    foreach (['autoplay', 'music', 'fullscreen', 'exclusive'] as $key) {
        if (!in_array($input[$key], ['0', '1'], true)) {
            throw new \InvalidArgumentException('Invalid presentation option.');
        }
        $snapshot[$key] = $input[$key] === '1';
    }
    foreach (['interval', 'transition'] as $key) {
        if (!in_array($input[$key], ['slow', 'medium', 'fast'], true)) {
            throw new \InvalidArgumentException('Invalid presentation speed.');
        }
        $snapshot[$key] = $input[$key];
    }
    $language = translation_normalize_language_code($input['lang']);
    if ($language === '' || !translation_language_allowed($language)) {
        throw new \InvalidArgumentException('Invalid presentation language.');
    }
    $source = filter_var($input['source_gallery_id'], FILTER_VALIDATE_INT);
    if ($source === false || $source < 0) {
        throw new \InvalidArgumentException('Invalid presentation source.');
    }
    $snapshot['lang'] = $language;
    $snapshot['source_gallery_id'] = $source;
    return $snapshot;
}

/**
 * Derive a deterministic candidate without truncating the deduplication key.
 * @param string $fingerprint Full canonical gallery/settings SHA-256 digest.
 * @param int $attempt Zero for the digest prefix, positive for collision retries.
 * @return string Eight lowercase hexadecimal characters.
 */
function presentation_link_code(string $fingerprint, int $attempt = 0): string
{
    return substr(
        $attempt === 0 ? $fingerprint : hash('sha256', $fingerprint . ':' . $attempt),
        0,
        PRESENTATION_LINK_CODE_LENGTH,
    );
}

/**
 * Reuse or atomically register one immutable gallery presentation snapshot.
 * @param string $kind Gallery namespace, gallery or smart.
 * @param int $galleryId Positive stable identity in that namespace.
 * @param array{version:int,autoplay:bool,music:bool,fullscreen:bool,
 *     exclusive:bool,interval:string,transition:string,lang:string,
 *     source_gallery_id:int} $snapshot Canonical version-one options.
 * @return string Existing or newly registered unique short code.
 * @throws \RuntimeException On storage failure, fingerprint mismatch or exhaustion.
 * @throws PresentationSchemaUnavailableException On missing/unknown storage.
 */
function presentation_link_create(
    string $kind,
    int $galleryId,
    array $snapshot,
): string {
    if (!in_array($kind, ['gallery', 'smart'], true) || $galleryId < 1) {
        throw new \InvalidArgumentException('Invalid presentation gallery.');
    }
    presentation_schema_assert_write_available(
        presentation_links_schema_status(),
        'presentation_link_create',
        t('presentation.link_unavailable'),
    );
    $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $fingerprint = hash('sha256', $kind . ':' . $galleryId . ':' . $json);
    for ($attempt = 0; $attempt < PRESENTATION_LINK_INSERT_ATTEMPTS; $attempt++) {
        $existing = \Gallery\Models\presentation_link_model_find_fingerprint(
            $fingerprint,
        );
        if ($existing !== null) {
            if ($existing['settings_json'] !== $json
                || $existing['gallery_kind'] !== $kind
                || (int) $existing['gallery_id'] !== $galleryId) {
                throw new \RuntimeException('Presentation fingerprint mismatch.');
            }
            return $existing['code'];
        }
        $code = presentation_link_code($fingerprint, $attempt);
        if (\Gallery\Models\presentation_link_model_insert(
            $code, $fingerprint, $kind, $galleryId, $json, gmdate('Y-m-d H:i:s'),
        )) {
            return $code;
        }
        // The next lookup observes an identical concurrent winner before
        // trying another code. Existing rows are immutable, including collisions.
    }
    // A winner may have committed on the last admitted insert attempt.
    $existing = \Gallery\Models\presentation_link_model_find_fingerprint($fingerprint);
    if ($existing !== null && $existing['settings_json'] === $json
        && $existing['gallery_kind'] === $kind
        && (int) $existing['gallery_id'] === $galleryId) {
        return $existing['code'];
    }
    throw new \RuntimeException('Presentation code allocation exhausted.');
}

/**
 * Resolve a stored version-one snapshot after ordinary gallery authorization.
 * @param string $code Untrusted short code from the path or query string.
 * @param string $kind Authorized gallery namespace, gallery or smart.
 * @param int $galleryId Authorized positive gallery identity.
 * @return array{version:int,autoplay:bool,music:bool,fullscreen:bool,
 *     exclusive:bool,interval:string,transition:string,lang:string,
 *     source_gallery_id:int}|null Valid canonical snapshot, or null for an
 *     invalid/unknown/cross-gallery code or unsupported/corrupt stored document.
 * @throws PresentationSchemaUnavailableException On missing/unknown storage.
 */
function presentation_link_resolve(string $code, string $kind, int $galleryId): ?array
{
    if (!presentation_link_code_valid($code)) {
        return null;
    }
    presentation_schema_assert_write_available(
        presentation_links_schema_status(),
        'presentation_link_resolve',
        t('presentation.link_unavailable'),
    );
    $row = \Gallery\Models\presentation_link_model_find($code, $kind, $galleryId);
    if ($row === null) return null;
    $snapshot = json_decode($row['settings_json'], true);
    if (!is_array($snapshot) || ($snapshot['version'] ?? null) !== 1) return null;
    $input = [];
    foreach (['autoplay', 'music', 'fullscreen', 'exclusive'] as $key) {
        if (!is_bool($snapshot[$key] ?? null)) return null;
        $input[$key] = $snapshot[$key] ? '1' : '0';
    }
    foreach (['interval', 'transition', 'lang'] as $key) {
        if (!is_string($snapshot[$key] ?? null)) return null;
        $input[$key] = $snapshot[$key];
    }
    if (!is_int($snapshot['source_gallery_id'] ?? null)) return null;
    $input['source_gallery_id'] = (string) $snapshot['source_gallery_id'];
    try {
        $canonical = presentation_link_snapshot($input);
    } catch (\InvalidArgumentException) {
        return null;
    }
    $json = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return hash_equals($row['fingerprint'], hash(
        'sha256', $kind . ':' . $galleryId . ':' . $json,
    )) && $json === $row['settings_json'] ? $canonical : null;
}

/**
 * Normalize versioned defaults without changing existing gallery behavior.
 * @param array{version?:int,enabled?:bool,autoplay?:bool,music?:bool,interval?:string,
 *     transition?:string,description_overlay?:mixed}|string|null $value Stored JSON, decoded settings,
 *     or null for the existing enabled/music/medium defaults.
 * @return array{version:int,enabled:bool,autoplay:bool,music:bool,interval:string,
 *     transition:string,description_overlay?:array<string,mixed>} Complete bounded preferences.
 */
function gallery_presentation_normalize(array|string|null $value): array
{
    $defaults = [
        'version' => 1,
        'enabled' => true,
        'autoplay' => true,
        'music' => true,
        'interval' => 'medium',
        'transition' => 'medium',
    ];
    if (is_string($value))
        $value = json_decode($value, true);
    if (!is_array($value) || ($value['version'] ?? null) !== 1) {
        // Permanent pre-settings/unknown-version compatibility. This owner
        // preserves the established launcher, music and medium timings.
        return $defaults;
    }
    foreach (['enabled', 'autoplay', 'music'] as $key) {
        if (is_bool($value[$key] ?? null))
            $defaults[$key] = $value[$key];
    }
    foreach (['interval', 'transition'] as $key) {
        if (in_array($value[$key] ?? null, ['slow', 'medium', 'fast'], true)) {
            $defaults[$key] = $value[$key];
        }
    }
    if (array_key_exists('description_overlay', $value)) {
        $defaults['description_overlay'] = description_overlay_normalize(
            $value['description_overlay'],
        );
    }
    return $defaults;
}

/**
 * Return the safe default description overlay configuration.
 * @return array{version:int,slideshow:bool,fullscreen:bool,lightbox:bool,
 *     font:string,size:int,weight:int,color:string,opacity:int,position:string,
 *     align:string,outline:bool,outline_color:string,outline_width:int,
 *     shadow:bool,shadow_color:string,shadow_blur:int,shadow_strength:int}
 *     Complete bounded version-one overlay settings.
 */
function description_overlay_defaults(): array
{
    return [
        'version' => DESCRIPTION_OVERLAY_VERSION,
        'slideshow' => false, 'fullscreen' => false,
        'lightbox' => false, 'font' => 'sans',
        'size' => DESCRIPTION_OVERLAY_SIZE_DEFAULT,
        'weight' => DESCRIPTION_OVERLAY_WEIGHT_DEFAULT,
        'color' => '#ffffff', 'opacity' => DESCRIPTION_OVERLAY_PERCENT_MAX, 'position' => 'bottom-center',
        'align' => 'center', 'outline' => false, 'outline_color' => '#000000',
        'outline_width' => DESCRIPTION_OVERLAY_OUTLINE_WIDTH_DEFAULT,
        'shadow' => true, 'shadow_color' => '#000000',
        'shadow_blur' => DESCRIPTION_OVERLAY_SHADOW_BLUR_DEFAULT,
        'shadow_strength' => DESCRIPTION_OVERLAY_SHADOW_STRENGTH_DEFAULT,
    ];
}

/**
 * Normalize one version-one overlay document, using safe defaults for legacy
 * or malformed stored data. Unknown keys never reach public markup.
 * @param array{version?:mixed,slideshow?:mixed,fullscreen?:mixed,
 *     lightbox?:mixed,font?:mixed,size?:mixed,weight?:mixed,color?:mixed,
 *     opacity?:mixed,position?:mixed,align?:mixed,outline?:mixed,
 *     outline_color?:mixed,outline_width?:mixed,shadow?:mixed,
 *     shadow_color?:mixed,shadow_blur?:mixed,shadow_strength?:mixed,
 *     ...<string,mixed>}|string|int|float|bool|null $value Persisted JSON text,
 *     decoded overlay document/field map, or malformed scalar/null input.
 * @param bool $strict Whether invalid submitted fields should be rejected.
 * @return array{version:int,slideshow:bool,fullscreen:bool,lightbox:bool,
 *     font:string,size:int,weight:int,color:string,opacity:int,position:string,
 *     align:string,outline:bool,outline_color:string,outline_width:int,
 *     shadow:bool,shadow_color:string,shadow_blur:int,shadow_strength:int}
 *     Complete canonical configuration.
 */
function description_overlay_normalize(mixed $value, bool $strict = false): array
{
    if (is_string($value)) $value = json_decode($value, true);
    if (!is_array($value)) {
        if ($strict) throw new \InvalidArgumentException('Invalid overlay document.');
        return description_overlay_defaults();
    }
    if (array_key_exists('version', $value)
        && $value['version'] !== DESCRIPTION_OVERLAY_VERSION) {
        if ($strict) throw new \InvalidArgumentException('Unsupported overlay version.');
        return description_overlay_defaults();
    }
    $result = description_overlay_defaults();
    if ($strict) {
        foreach (array_keys($value) as $key) {
            if (!array_key_exists($key, $result)) {
                throw new \InvalidArgumentException('Unsupported overlay field.');
            }
        }
    }
    foreach (['slideshow', 'fullscreen', 'lightbox', 'outline', 'shadow'] as $key) {
        if (!array_key_exists($key, $value)) continue;
        $raw = $value[$key];
        if ($strict && ($raw === '1' || $raw === 1)) $raw = true;
        if ($strict && ($raw === '0' || $raw === 0)) $raw = false;
        if (is_bool($raw)) $result[$key] = $raw;
        elseif ($strict) throw new \InvalidArgumentException('Invalid overlay boolean.');
    }
    foreach (['font' => ['sans', 'serif', 'mono'],
        'position' => ['top-left', 'top-center', 'top-right', 'bottom-left',
            'bottom-center', 'bottom-right'],
        'align' => ['left', 'center', 'right']] as $key => $allowed) {
        if (is_string($value[$key] ?? null)
            && in_array($value[$key], $allowed, true)) $result[$key] = $value[$key];
        elseif ($strict && array_key_exists($key, $value))
            throw new \InvalidArgumentException('Invalid overlay option.');
    }
    foreach ([
        'size' => [DESCRIPTION_OVERLAY_SIZE_MIN, DESCRIPTION_OVERLAY_SIZE_MAX],
        'weight' => [DESCRIPTION_OVERLAY_WEIGHT_MIN, DESCRIPTION_OVERLAY_WEIGHT_MAX],
        'opacity' => [0, DESCRIPTION_OVERLAY_PERCENT_MAX],
        'outline_width' => [0, DESCRIPTION_OVERLAY_OUTLINE_WIDTH_MAX],
        'shadow_blur' => [0, DESCRIPTION_OVERLAY_SHADOW_BLUR_MAX],
        'shadow_strength' => [0, DESCRIPTION_OVERLAY_PERCENT_MAX],
    ] as $key => [$min, $max]) {
        $number = $value[$key] ?? null;
        if ($strict && is_string($number) && ctype_digit($number)) {
            $number = (int) $number;
        }
        if (is_int($number) && $number >= $min && $number <= $max
            && ($key !== 'weight' || $number % 100 === 0)) $result[$key] = $number;
        elseif ($strict && array_key_exists($key, $value))
            throw new \InvalidArgumentException('Invalid overlay number.');
    }
    foreach (['color', 'outline_color', 'shadow_color'] as $key) {
        if (is_string($value[$key] ?? null)
            && preg_match('/^#[0-9a-fA-F]{6}$/D', $value[$key])) {
            $result[$key] = strtolower($value[$key]);
        } elseif ($strict && array_key_exists($key, $value))
            throw new \InvalidArgumentException('Invalid overlay color.');
    }
    return $result;
}

/**
 * Normalize sparse per-photo fields; absent/null/empty values inherit.
 * @param array{version?:mixed,fields?:array<string,mixed>,slideshow?:mixed,
 *     fullscreen?:mixed,lightbox?:mixed,font?:mixed,size?:mixed,weight?:mixed,
 *     color?:mixed,opacity?:mixed,position?:mixed,align?:mixed,
 *     outline?:mixed,outline_color?:mixed,outline_width?:mixed,shadow?:mixed,
 *     shadow_color?:mixed,shadow_blur?:mixed,shadow_strength?:mixed,
 *     ...<string,mixed>}|string|int|float|bool|null $value Persisted JSON text,
 *     decoded sparse override/field map, or malformed scalar/null input.
 * @param bool $strict Whether invalid submitted fields should be rejected.
 * @return array{version:int,fields:array{slideshow?:bool|null,
 *     fullscreen?:bool|null,lightbox?:bool|null,font?:'sans'|'serif'|'mono'|null,
 *     size?:int|null,weight?:int|null,color?:string|null,opacity?:int|null,
 *     position?:'top-left'|'top-center'|'top-right'|'bottom-left'|
 *         'bottom-center'|'bottom-right'|null,align?:'left'|'center'|'right'|null,
 *     outline?:bool|null,outline_color?:string|null,outline_width?:int|null,
 *     shadow?:bool|null,shadow_color?:string|null,shadow_blur?:int|null,
 *     shadow_strength?:int|null}} Canonical sparse override.
 * @throws InvalidArgumentException When a non-empty submitted value is invalid.
 */
function description_overlay_overrides_normalize(
    mixed $value,
    bool $strict = false,
): array
{
    if (is_string($value)) {
        $decoded = json_decode($value, true);
        if ($strict && !is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid overlay document.');
        }
        $value = $decoded;
    }
    if (!is_array($value)) {
        if ($strict) throw new \InvalidArgumentException('Invalid overlay document.');
        return ['version' => DESCRIPTION_OVERLAY_VERSION, 'fields' => []];
    }
    if (array_key_exists('version', $value)
        && $value['version'] !== DESCRIPTION_OVERLAY_VERSION) {
        if ($strict) throw new \InvalidArgumentException('Unsupported overlay version.');
        return ['version' => DESCRIPTION_OVERLAY_VERSION, 'fields' => []];
    }
    $fields = is_array($value['fields'] ?? null) ? $value['fields'] : $value;
    $defaults = description_overlay_defaults();
    $normalized = [];
    foreach ($defaults as $key => $default) {
        if ($key === 'version' || !array_key_exists($key, $fields)) continue;
        $raw = $fields[$key];
        if ($raw === null || $raw === '') { $normalized[$key] = null; continue; }
        if (is_bool($default)) {
            if ($raw === '1' || $raw === 1) $raw = true;
            elseif ($raw === '0' || $raw === 0) $raw = false;
            if (!is_bool($raw)) {
                if ($strict) throw new \InvalidArgumentException('Invalid overlay boolean.');
                continue;
            }
        } else {
            if (is_int($default) && is_string($raw) && ctype_digit($raw)) $raw = (int) $raw;
            $single = description_overlay_normalize([
                'version' => DESCRIPTION_OVERLAY_VERSION,
                $key => $raw,
            ]);
            if ($single[$key] !== $raw) {
                if ($strict) throw new \InvalidArgumentException('Invalid overlay field.');
                continue;
            }
            $raw = $single[$key];
        }
        $normalized[$key] = $raw;
    }
    foreach ($fields as $key => $_) {
        if (!array_key_exists($key, $defaults) || $key === 'version') {
            if ($strict) throw new \InvalidArgumentException('Unsupported overlay field.');
        }
    }
    return [
        'version' => DESCRIPTION_OVERLAY_VERSION,
        'fields' => $normalized,
    ];
}

/**
 * Resolve photo overrides over the current gallery presentation and defaults.
 * @param array{description_overlay?:array<string,mixed>,...<string,mixed>}|
 *     array{version?:mixed,slideshow?:mixed,fullscreen?:mixed,lightbox?:mixed,
 *     font?:mixed,size?:mixed,weight?:mixed,color?:mixed,opacity?:mixed,
 *     position?:mixed,align?:mixed,outline?:mixed,outline_color?:mixed,
 *     outline_width?:mixed,shadow?:mixed,shadow_color?:mixed,
 *     shadow_blur?:mixed,shadow_strength?:mixed,...<string,mixed>}|
 *     string|int|float|bool|null $presentation Persisted gallery/Smart JSON,
 *     decoded context/document, or malformed scalar/null input.
 * @param array{version?:mixed,fields?:array<string,mixed>,...<string,mixed>}|
 *     array<string,mixed>|string|int|float|bool|null $photoOverrides Persisted
 *     photo override JSON, decoded sparse field map, or malformed scalar/null input.
 * @return array{config:array{version:int,slideshow:bool,fullscreen:bool,
 *     lightbox:bool,font:string,size:int,weight:int,color:string,opacity:int,
 *     position:string,align:string,outline:bool,outline_color:string,
 *     outline_width:int,shadow:bool,shadow_color:string,shadow_blur:int,
 *     shadow_strength:int},sources:array{slideshow:'photo'|'gallery'|'default',
 *     fullscreen:'photo'|'gallery'|'default',lightbox:'photo'|'gallery'|'default',
 *     font:'photo'|'gallery'|'default',size:'photo'|'gallery'|'default',
 *     weight:'photo'|'gallery'|'default',color:'photo'|'gallery'|'default',
 *     opacity:'photo'|'gallery'|'default',position:'photo'|'gallery'|'default',
 *     align:'photo'|'gallery'|'default',outline:'photo'|'gallery'|'default',
 *     outline_color:'photo'|'gallery'|'default',
 *     outline_width:'photo'|'gallery'|'default',shadow:'photo'|'gallery'|'default',
 *     shadow_color:'photo'|'gallery'|'default',
 *     shadow_blur:'photo'|'gallery'|'default',
 *     shadow_strength:'photo'|'gallery'|'default'}} Effective values and origin.
 */
function description_overlay_resolve(mixed $presentation, mixed $photoOverrides): array
{
    if (is_string($presentation)) $presentation = json_decode($presentation, true);
    $gallery = is_array($presentation['description_overlay'] ?? null)
        ? $presentation['description_overlay'] : $presentation;
    $config = description_overlay_normalize($gallery);
    $overrides = description_overlay_overrides_normalize($photoOverrides)['fields'];
    $sources = [];
    foreach ($config as $key => $value) {
        if ($key === 'version') continue;
        $photoValue = $overrides[$key] ?? null;
        if ($photoValue !== null) { $config[$key] = $photoValue; $sources[$key] = 'photo'; }
        elseif (is_array($gallery)
            && ($gallery['version'] ?? null) === 1
            && array_key_exists($key, $gallery)
            && $gallery[$key] === $config[$key]) $sources[$key] = 'gallery';
        else $sources[$key] = 'default';
    }
    return ['config' => $config, 'sources' => $sources];
}

/**
 * Project the effective gallery configuration into sparse public defaults.
 * @param array{description_overlay?:mixed,version?:mixed,...<string,mixed>}|string|int|float|bool|null $presentation Stored physical or Smart Gallery presentation document.
 * @return array{slideshow?:bool,fullscreen?:bool,lightbox?:bool,font?:string,size?:int,
 *     weight?:int,color?:string,opacity?:int,position?:string,align?:string,
 *     outline?:bool,outline_color?:string,outline_width?:int,shadow?:bool,
 *     shadow_color?:string,shadow_blur?:int,shadow_strength?:int} Sparse values
 *     differing from canonical defaults.
 */
function description_overlay_public_defaults(mixed $presentation): array
{
    $defaults = description_overlay_defaults();
    $resolved = description_overlay_resolve($presentation, null)['config'];
    $public = [];
    foreach ($resolved as $field => $value) {
        if ($field !== 'version' && $value !== $defaults[$field]) {
            $public[$field] = $value;
        }
    }
    return $public;
}

/**
 * Project normalized photo settings against inherited public gallery defaults.
 * @param array{slideshow?:bool,fullscreen?:bool,lightbox?:bool,font?:string,size?:int,
 *     weight?:int,color?:string,opacity?:int,position?:string,align?:string,
 *     outline?:bool,outline_color?:string,outline_width?:int,shadow?:bool,
 *     shadow_color?:string,shadow_blur?:int,shadow_strength?:int} $publicDefaults
 *     Sparse public gallery defaults.
 * @param array{version?:mixed,fields?:array<string,mixed>,...<string,mixed>}|string|int|float|bool|null $photoOverrides Persisted photo override document.
 * @return array{slideshow?:bool,fullscreen?:bool,lightbox?:bool,font?:string,size?:int,
 *     weight?:int,color?:string,opacity?:int,position?:string,align?:string,
 *     outline?:bool,outline_color?:string,outline_width?:int,shadow?:bool,
 *     shadow_color?:string,shadow_blur?:int,shadow_strength?:int} Sparse photo payload.
 */
function description_overlay_public_overrides(
    array $publicDefaults,
    mixed $photoOverrides,
): array {
    if ($photoOverrides === null || $photoOverrides === '') {
        return [];
    }
    $defaults = description_overlay_defaults();
    unset($defaults['version']);
    $baseline = $publicDefaults + $defaults;
    $photoNormalized = description_overlay_overrides_normalize($photoOverrides)['fields'];
    $photo = [];
    foreach ($photoNormalized as $field => $value) {
        if ($value !== null && $value !== $baseline[$field]) {
            $photo[$field] = $value;
        }
    }
    return $photo;
}

/**
 * Resolve physical-gallery defaults from its already fetched row.
 * @param array{presentation_json?:string|null} $gallery Authorized gallery row.
 * @return array{version:int,enabled:bool,autoplay:bool,music:bool,interval:string,
 *     transition:string,description_overlay?:array<string,mixed>} Defaults without an additional public schema probe.
 */
function gallery_presentation_settings(array $gallery): array
{
    return gallery_presentation_normalize(
        $gallery['presentation_json'] ?? null,
    );
}

/**
 * Project complete supported preferences into shareable playback intent.
 * @param array{version:int,enabled:bool,autoplay:bool,music:bool,interval:string,
 *     transition:string} $settings Normalized physical-gallery preferences.
 * @return array{presentation:string,autoplay:string,
 *     presentation_fullscreen:string,presentation_music:string,
 *     presentation_interval:string,presentation_transition:string}
 *     Bounded URL values; controllers add the destination and active language.
 */
function gallery_presentation_query(array $settings): array
{
    return [
        'presentation' => '1',
        'autoplay' => $settings['autoplay'] ? '1' : '0',
        'presentation_fullscreen' => '1',
        'presentation_music' => $settings['music'] ? '1' : '0',
        'presentation_interval' => $settings['interval'],
        'presentation_transition' => $settings['transition'],
    ];
}

/**
 * Determine whether the editor can offer persisted presentation controls.
 * @return bool True only after the shared observer verifies the new column.
 */
function gallery_presentation_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_gallery_settings_schema_status(),
        'gallery_presentation_render',
    );
}

/** Return true only when photo override storage is verified present.
 * @return bool Whether image.description_overlay_json can safely be read.
 */
function description_overlay_photo_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_image_description_overlay_schema_status(),
        'description_overlay_photo_render',
    );
}

/** Refuse an explicit photo override write unless its storage is verified.
 * @param string $operation Stable operation name for diagnostics.
 * @return void Returns only when the column is available.
 * @throws PresentationSchemaUnavailableException When storage is missing/unknown.
 */
function description_overlay_photo_assert_writable(string $operation): void
{
    presentation_schema_assert_write_available(
        presentation_image_description_overlay_schema_status(),
        $operation,
        t('presentation.migration'),
    );
}

/**
 * Refuse explicit preference writes before any database or filesystem effects.
 * @param string $operation Stable editor/import operation for safe diagnostics.
 * @return void Continue only with verified current presentation storage.
 * @throws PresentationSchemaUnavailableException On missing or unknown schema.
 */
function gallery_presentation_assert_writable(string $operation): void
{
    presentation_schema_assert_write_available(
        presentation_gallery_settings_schema_status(),
        $operation,
        t('presentation.migration'),
    );
}

/**
 * Return true when per-gallery lightbox browsing-mode overrides can be stored.
 *
 * Runtime schema checks intentionally match the existing gallery display helpers.
 * This lets the public site continue to render with the Theme default when code
 * is uploaded before the administrator runs the new database migration.
 *
 * @return bool True when the condition matches.
 */
function gallery_lightbox_browsing_mode_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_lightbox_override_schema_status(),
        'lightbox_override_render',
    );
}

/**
 * Return public lightbox modes supported by the browser renderer.
 *
 * The values are persisted and emitted as data-lightbox-browsing-mode. Keep them
 * short, stable, and independent from translated labels.
 *
 * @return list<'single'|'picture_strip'|'3d_carousel'> Supported mode identifiers; capability disablement limits the list to single.
 */
function gallery_lightbox_browsing_mode_options(): array
{
    if (
        function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        )
        && !feature_capability_effective_enabled('lightbox_modes')
    ) {
        return ['single'];
    }
    return ['single', 'picture_strip', '3d_carousel'];
}

/**
 * Normalize a submitted, stored, or sidecar lightbox browsing-mode value.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Stored, sidecar, or form value cast and lowercased; unsupported text uses the normalized fallback, and legacy 'strip' maps to 'picture_strip'.
 * @param string $fallback Fallback value.
 * @return string Normalized mode, either 'single', 'picture_strip', or '3d_carousel'; legacy 'strip' is normalized to 'picture_strip' and invalid input uses the supported fallback or 'single'.
 */
function gallery_lightbox_browsing_mode_normalize(
    mixed $value,
    string $fallback = 'single',
): string {
    // $mode stores the lowercase database, sidecar, or form value before validation.
    $mode = strtolower(trim((string) $value));
    // Earlier builds stored the picture-strip mode as strip. Accept it for settings, sidecars, and existing rows.
    if ($mode === 'strip') {
        return 'picture_strip';
    }
    if (in_array($mode, gallery_lightbox_browsing_mode_options(), true)) {
        return $mode;
    }
    // $fallbackMode receives the same legacy normalization so invalid values can still fall back to picture_strip.
    $fallbackMode = strtolower(trim((string) $fallback));
    if ($fallbackMode === 'strip') {
        $fallbackMode = 'picture_strip';
    }
    return in_array(
        $fallbackMode,
        gallery_lightbox_browsing_mode_options(),
        true,
    )
        ? $fallbackMode
        : 'single';
}

/**
 * Return the global Theme fallback for galleries without a lightbox override.
 *
 * @return string Text result for the caller.
 */
function theme_lightbox_browsing_mode(): string
{
    if (
        function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        )
        && !feature_capability_effective_enabled('lightbox_modes')
    ) {
        return 'single';
    }
    return gallery_lightbox_browsing_mode_normalize(
        app_setting('theme_lightbox_browsing_mode', 'single'),
        'single',
    );
}

/**
 * Normalize a per-gallery override for database storage.
 *
 * A null return value means the gallery inherits the global Theme setting. This
 * mirrors description-layout and count-badge persistence instead of storing a
 * separate boolean flag.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Stored or submitted override cast to lowercase text.
 * @return ?string Supported browsing-mode override, or null for inherited, empty, or invalid values.
 */
function gallery_lightbox_browsing_mode_storage_value(mixed $value): ?string
{
    // $mode stores the raw form or gallery.json value before inheritance is resolved.
    $mode = strtolower(trim((string) $value));
    if ($mode === '' || $mode === 'inherit') {
        return null;
    }
    // Convert the original strip storage value to the final public value before any new write.
    if ($mode === 'strip') {
        return 'picture_strip';
    }
    return in_array($mode, gallery_lightbox_browsing_mode_options(), true)
        ? $mode
        : null;
}

/**
 * Resolve the mode that should be emitted to the public lightbox for one gallery.
 *
 * Resolution order:
 * 1. The gallery row, when the migration exists and an explicit override is set.
 * 2. The global Theme default stored in app_settings.
 * 3. The legacy single-image mode as a hard fallback.
 *
 * @param array{lightbox_browsing_mode?:string|null} $gallery Gallery row with its optional mode override.
 * @return 'single'|'picture_strip'|'3d_carousel' Effective mode, or single when the capability is disabled.
 */
function gallery_effective_lightbox_browsing_mode(array $gallery): string
{
    if (
        function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        )
        && !feature_capability_effective_enabled('lightbox_modes')
    ) {
        return 'single';
    }
    if (gallery_lightbox_browsing_mode_schema_ready()) {
        // $storedMode stores the optional gallery-level override. NULL means inherit.
        $storedMode = gallery_lightbox_browsing_mode_storage_value(
            $gallery['lightbox_browsing_mode'] ?? null,
        );
        if ($storedMode !== null) {
            return $storedMode;
        }
    }
    return theme_lightbox_browsing_mode();
}

/**
 * Return a translated label for one public lightbox browsing mode.
 *
 * @param string $mode Mode value.
 * @return string Text result for the caller.
 */
function gallery_lightbox_browsing_mode_label(string $mode): string
{
    return match (gallery_lightbox_browsing_mode_normalize($mode)) {
        'picture_strip' => t(
            'gallery.lightbox_mode.picture_strip',
            'Picture strip',
        ),
        '3d_carousel' => t('gallery.lightbox_mode.3d_carousel', '3D carousel'),
        default => t('gallery.lightbox_mode.single', 'Single image'),
    };
}

/**
 * Return a translated label for one gallery override select option.
 *
 * @param string $value Value to process.
 * @return string Text result for the caller.
 */
function gallery_lightbox_browsing_mode_override_label(string $value): string
{
    if ($value === 'inherit') {
        return t('gallery.lightbox_mode.inherit', 'Inherit from Theme');
    }
    return gallery_lightbox_browsing_mode_label($value);
}

/**
 * Return a readable summary of the current lightbox mode source for Admin forms.
 *
 * @param array{lightbox_browsing_mode?:string|null} $gallery Gallery row with its optional mode override.
 * @return string Translated label identifying the gallery override or Theme default.
 */
function gallery_lightbox_browsing_mode_source_label(array $gallery): string
{
    if (
        gallery_lightbox_browsing_mode_schema_ready()
        && gallery_lightbox_browsing_mode_storage_value(
            $gallery['lightbox_browsing_mode'] ?? null,
        ) !== null
    ) {
        return t(
            'admin.gallery_editor.lightbox_mode_source_gallery',
            'gallery override',
        );
    }
    return t(
        'admin.gallery_editor.lightbox_mode_source_theme',
        'Theme default',
    );
}
