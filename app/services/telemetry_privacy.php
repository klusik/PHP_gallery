<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/telemetry_privacy.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides reusable application logic for gallery data, media, settings, or maintenance workflows.
 *
 * Responsibilities:
 *   - Keep domain logic reusable outside controllers
 *   - Protect existing behavior with small focused functions
 *   - Return predictable values for callers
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
 *   2026-05-04
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\cms_config;
use function Gallery\Core\now_sql;
use function Gallery\Core\request_host_name;

/**
 * Privacy normalization helpers for anonymous telemetry.
 *
 * These helpers are deliberately conservative. If a value is malformed,
 * over-specific, or unnecessary, it is reduced to a coarse bucket or dropped.
 */

/**
 * Return a short anonymous hash for a browser-generated session id.
 *
 * @param ?string $clientSessionId Client session id identifier.
 * @return ?string Text result for the caller.
 */
function telemetry_session_hash(?string $clientSessionId): ?string
{
    if ($clientSessionId === null || $clientSessionId === '') {
        return null;
    }
    if (
        strlen($clientSessionId) > 80
        || preg_match('/^[A-Za-z0-9._:-]{8,80}$/', $clientSessionId) !== 1
    ) {
        return null;
    }
    // $config stores application configuration used to derive a local hashing secret.
    $config = cms_config();
    // $secret stores a local secret. The raw browser session id is never persisted.
    $secret = (string) (
        $config['telemetry_secret']
        ?? $config['admin_session_name']
        ?? 'php-gallery'
    );
    return substr(hash_hmac('sha256', $clientSessionId, $secret, true), 0, 16);
}

/**
 * Normalize a referrer URL into a privacy-safe category.
 *
 * @param ?string $referrer Referrer value.
 * @return string Text result for the caller.
 */
function telemetry_referrer_category(?string $referrer): string
{
    if ($referrer === null || trim($referrer) === '') {
        return 'direct';
    }
    // $host stores the parsed host only long enough to classify the referrer.
    $host = parse_url($referrer, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return 'unknown';
    }
    // $currentHost stores the current request host for internal/external classification.
    $currentHost = request_host_name();
    if ($currentHost !== '' && strcasecmp($host, $currentHost) === 0) {
        return 'internal';
    }
    // $lowerHost stores a lowercase host used only for category matching.
    $lowerHost = strtolower($host);
    foreach ([
        'google.',
        'bing.',
        'duckduckgo.',
        'seznam.',
        'yahoo.',
    ] as $searchHost) {
        if (str_contains($lowerHost, $searchHost)) {
            return 'search';
        }
    }
    foreach ([
        'facebook.',
        'instagram.',
        'x.com',
        'twitter.',
        'reddit.',
        'pinterest.',
        'linkedin.',
    ] as $socialHost) {
        if (str_contains($lowerHost, $socialHost)) {
            return 'social';
        }
    }
    return 'external';
}

/**
 * Normalize viewport width into a coarse class.
 *
 * @param ?int $width Width value.
 * @return string Text result for the caller.
 */
function telemetry_viewport_class(?int $width): string
{
    if ($width === null || $width <= 0) {
        return 'unknown';
    }
    if ($width < 480) {
        return 'xs';
    }
    if ($width < 768) {
        return 'sm';
    }
    if ($width < 1024) {
        return 'md';
    }
    if ($width < 1280) {
        return 'lg';
    }
    if ($width < 1920) {
        return 'xl';
    }
    return 'xxl';
}

/**
 * Normalize locale into a primary language bucket.
 *
 * @param ?string $locale Locale value.
 * @return ?string Text result for the caller.
 */
function telemetry_locale_bucket(?string $locale): ?string
{
    if ($locale === null || $locale === '') {
        return null;
    }
    // $lowerLocale stores a temporary lowercase locale string used for parsing.
    $lowerLocale = strtolower($locale);
    if (preg_match('/^[a-z]{2,3}/', $lowerLocale, $match) !== 1) {
        return null;
    }
    return $match[0];
}

/**
 * Return a safe enum value from an allowlist.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Scalar candidates are string-cast and checked against the allowlist; arrays, objects, resources, and null produce the empty candidate and therefore use the default unless the allowlist contains an empty string.
 * @param list<string> $allowedValues Canonical enum values accepted for the
 *     normalized scalar candidate.
 * @param string $default Default value when no explicit value is available.
 * @return string Text result for the caller.
 */
function telemetry_enum(
    mixed $value,
    array $allowedValues,
    string $default,
): string {
    // $stringValue stores the scalar candidate used for allowlist matching.
    $stringValue = is_scalar($value) ? (string) $value : '';
    return in_array($stringValue, $allowedValues, true)
        ? $stringValue
        : $default;
}

/**
 * Return a nullable positive integer for id/count fields.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Numeric candidate to convert to an integer.
 * @param int $maximum Inclusive upper bound supported by the destination field.
 * @return ?int Positive integer value, or null when the value is invalid or out of range.
 */
function telemetry_nullable_positive_int(mixed $value, int $maximum = PHP_INT_MAX): ?int
{
    if (!is_numeric($value) || !is_finite((float) $value) || $value < 1 || $value > $maximum) {
        return null;
    }
    // $integerValue stores the bounded integer candidate.
    $integerValue = (int) $value;
    return $integerValue > 0 && $integerValue <= $maximum ? $integerValue : null;
}

/**
 * Return a bounded short text identifier.
 *
 * @param scalar|null $value Candidate identifier; non-scalars are rejected.
 * @param int $maxLength Max length value.
 * @return ?string Trimmed identifier normalized to allowed ASCII characters and truncated to the configured length, or null for non-scalars/empty input.
 */
function telemetry_short_identifier(mixed $value, int $maxLength = 80): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    // $stringValue stores the trimmed identifier candidate.
    $stringValue = trim((string) $value);
    if ($stringValue === '') {
        return null;
    }
    $stringValue = preg_replace('/[^a-zA-Z0-9_.:-]/', '_', $stringValue) ?? '';
    return substr($stringValue, 0, $maxLength);
}

/**
 * Return a safe metric bucket name.
 *
 * @param scalar|null $value Candidate metric bucket passed to the identifier normalizer.
 * @return ?string Identifier-like metric bucket with a 40-character maximum, or null for invalid input.
 */
function telemetry_value_bucket(mixed $value): ?string
{
    return telemetry_short_identifier($value, 40);
}

/**
 * Return a safe error kind.
 *
 * @param scalar|null $value Candidate error kind passed to the identifier normalizer.
 * @return ?string Identifier-like error kind with an 80-character maximum, or null for invalid input.
 */
function telemetry_error_kind(mixed $value): ?string
{
    return telemetry_short_identifier($value, 80);
}

/**
 * Return a bounded sampled rate value.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Candidate cast to a floating-point sampling rate.
 * @return float Sampling rate clamped to 0.0001..1.0; non-positive values use 1.0.
 */
function telemetry_sample_rate(mixed $value): float
{
    // $rate stores the normalized sampling rate in range 0.0001 to 1.0000.
    $rate = (float) $value;
    if ($rate <= 0) {
        return 1.0;
    }
    return max(0.0001, min(1.0, $rate));
}

/**
 * Return a SQL datetime derived from an event timestamp or now if invalid.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Timestamp candidate; only non-empty strings are parsed, other values use the current SQL time.
 * @return string SQL datetime for a valid event timestamp no older than 24 hours or more than 5 minutes ahead; otherwise the current SQL datetime.
 */
function telemetry_datetime_from_event(mixed $value): string
{
    if (is_string($value) && $value !== '') {
        // $timestamp stores the parsed client timestamp.
        $timestamp = strtotime($value);
        if ($timestamp !== false) {
            // $lowerBound stores the oldest accepted client timestamp.
            $lowerBound = time() - 86400;
            // $upperBound stores the newest accepted client timestamp.
            $upperBound = time() + 300;
            if ($timestamp >= $lowerBound && $timestamp <= $upperBound) {
                return date('Y-m-d H:i:s', $timestamp);
            }
        }
    }
    return now_sql();
}

/**
 * Return a privacy-safe JSON context for one event name.
 *
 * @param string $eventName Event name value.
 * @param array<string,mixed>|scalar|object|resource|null $context Context value.
 * @return ?string Text result for the caller.
 */
function telemetry_context_json(string $eventName, mixed $context): ?string
{
    if (!is_array($context)) {
        return null;
    }
    // $allowedKeys stores the context allowlist by event family.
    $allowedKeys = [
        'public.photo.visible_time' => ['lightbox_mode'],
        'public.photo.opened' => ['lightbox_mode', 'trigger'],
        'client.performance.image_decode' => [
            'display_width_bucket',
            'natural_width_bucket',
        ],
        'client.performance.image_display' => [
            'display_width_bucket',
            'natural_width_bucket',
        ],
        'client.error.javascript' => ['component'],
        'cache.lightbox.hit' => ['source_kind', 'lookup_phase'],
        'cache.lightbox.miss' => ['source_kind', 'lookup_phase'],
        'cache.lightbox.evicted' => ['source_kind', 'lookup_phase'],
    ];
    // $safeContext stores only allowlisted scalar context values.
    $safeContext = [];
    foreach ($allowedKeys[$eventName] ?? [] as $key) {
        if (!array_key_exists($key, $context) || !is_scalar($context[$key])) {
            continue;
        }
        if ($key === 'source_kind') {
            $safeContext[$key] = telemetry_enum(
                $context[$key],
                ['decoded_lightbox', 'unknown'],
                'unknown',
            );
            continue;
        }
        if ($key === 'lookup_phase') {
            $safeContext[$key] = telemetry_enum(
                $context[$key],
                ['current_preview', 'current_full', 'eviction', 'unknown'],
                'unknown',
            );
            continue;
        }
        if ($key === 'trigger') {
            $safeContext[$key] = telemetry_enum(
                $context[$key],
                [
                    'click',
                    'keyboard',
                    'swipe',
                    'slideshow',
                    'history',
                    'direct',
                    'fallback',
                    'unknown',
                ],
                'unknown',
            );
            continue;
        }
        if ($key === 'lightbox_mode') {
            $safeContext[$key] = telemetry_enum(
                $context[$key],
                ['normal', 'fullscreen'],
                'normal',
            );
            continue;
        }
        $safeContext[$key] = substr((string) $context[$key], 0, 80);
    }
    return $safeContext
        ? json_encode(
            $safeContext,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        )
        : null;
}

/**
 * Classify server media requests into coarse technical buckets, not identities.
 *
 * This heuristic is not proof of human traffic. Empty/custom clients remain
 * unknown, and historical unknown rows are never retroactively guessed. The
 * bounded raw UA is consumed transiently and is never included in the result.
 * @param string $userAgent Request user-agent text, used in memory only.
 * @return array{device_type:string,browser_family:string,os_family:string} Buckets.
 */
function telemetry_user_agent_buckets(string $userAgent): array
{
    $ua = strtolower(substr($userAgent, 0, 1024));
    $browser = match (true) {
        str_contains($ua, 'edg') => 'edge',
        str_contains($ua, 'opr/') || str_contains($ua, 'opera') => 'opera',
        str_contains($ua, 'firefox') || str_contains($ua, 'fxios') => 'firefox',
        str_contains($ua, 'chrome') || str_contains($ua, 'crios') => 'chrome',
        str_contains($ua, 'safari') => 'safari',
        default => 'unknown',
    };
    $os = match (true) {
        str_contains($ua, 'android') => 'android',
        str_contains($ua, 'iphone')
            || str_contains($ua, 'ipad')
            || str_contains($ua, 'ipod')
            => 'ios',
        str_contains($ua, 'windows') => 'windows',
        str_contains($ua, 'macintosh') || str_contains($ua, 'mac os')
            => 'macos',
        str_contains($ua, 'linux') => 'linux',
        default => 'unknown',
    };
    $device = match (true) {
        preg_match('/bot|crawler|spider|slurp|headlesschrome|phantomjs/i', $ua)
            === 1
            => 'bot',
        str_contains($ua, 'ipad')
            || str_contains($ua, 'tablet')
            || (str_contains($ua, 'android') && !str_contains($ua, 'mobile'))
            => 'tablet',
        str_contains($ua, 'mobile')
            || str_contains($ua, 'iphone')
            || str_contains($ua, 'ipod')
            => 'phone',
        $browser !== 'unknown' => 'desktop',
        default => 'unknown',
    };
    return [
        'device_type' => $device,
        'browser_family' => $browser,
        'os_family' => $os,
    ];
}
