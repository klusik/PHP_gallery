<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/navigation_data.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides an offline-first navigation-data resolver for flight route maps.
 *
 * Responsibilities:
 *   - Resolve airports, fixes, VORs, NDBs, and future airway points through a provider chain
 *   - Keep bundled navigation data available without internet access
 *   - Optionally enhance lookups through a user-authorized Navigraph session
 *   - Cache remote results so public route rendering never depends on live API calls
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
 *   2026-05-27
 */

declare(strict_types=1);

namespace Gallery\Services;

require_once dirname(__DIR__) . '/session_context.php';

use PDOException;
use RuntimeException;
use Throwable;
use function Gallery\Core\absolute_public_url;
use function Gallery\Core\cms_config;
use function Gallery\Core\cms_current_version;
use function Gallery\Core\current_user;
use function Gallery\Core\now_sql;
use function Gallery\Core\session_context_get;
use function Gallery\Core\session_context_remove;
use function Gallery\Core\session_context_set;
use function Gallery\Core\url_for;
use function Gallery\Models\navigation_data_model_account;
use function Gallery\Models\navigation_data_model_account_delete;
use function Gallery\Models\navigation_data_model_account_exists;
use function Gallery\Models\navigation_data_model_account_upsert;
use function Gallery\Models\navigation_data_model_cache_status;
use function Gallery\Models\navigation_data_model_cache_upsert;
use function Gallery\Models\navigation_data_model_cached_point;
use function Gallery\Models\navigation_data_model_local_point;
use function Gallery\Models\navigation_data_model_local_point_count;

/**
 * Type: string. Units: source identifier. Scope: locally imported navigation points.
 * Consumers: point normalization, lookup results, and provider diagnostics.
 * Rationale: distinguish the indexed database provider from other navdata sources.
 * Value: local_db.
 */
const NAVIGATION_DATA_SOURCE_LOCAL_DB = 'local_db';

/**
 * Type: string. Units: source identifier. Scope: packaged offline navigation points.
 * Consumers: bundled-index records and lookup results.
 * Rationale: identify points read from the shipped dataset.
 * Value: bundled.
 */
const NAVIGATION_DATA_SOURCE_BUNDLED = 'bundled';

/**
 * Type: string. Units: source identifier. Scope: cached remote navigation points.
 * Consumers: cache reads/writes and resolved point metadata.
 * Rationale: distinguish cached provider data from direct Navigraph results.
 * Value: remote_cache.
 */
const NAVIGATION_DATA_SOURCE_REMOTE_CACHE = 'remote_cache';

/**
 * Type: string. Units: source identifier. Scope: direct Navigraph lookup results.
 * Consumers: remote lookup and resolved point metadata.
 * Rationale: preserve the provider identity in returned navigation records.
 * Value: navigraph.
 */
const NAVIGATION_DATA_SOURCE_NAVIGRAPH = 'navigraph';

/**
 * Type: integer. Units: seconds. Scope: default lifetime of cached remote points.
 * Consumers: navigation-data configuration and cache expiry checks.
 * Rationale: retain remote results for thirty days when no override is configured.
 * Value: 2592000.
 */
const NAVIGATION_DATA_DEFAULT_CACHE_TTL_SECONDS = 2592000;

/**
 * Type: string. Units: cycle label. Scope: bundled navigation-data records.
 * Consumers: point normalization when no dataset cycle is supplied.
 * Rationale: identify the packaged dataset as offline data without a dated cycle.
 * Value: offline.
 */
const NAVIGATION_DATA_BUNDLED_CYCLE = 'offline';

/**
 * Return the effective navigation-data configuration.
 *
 * Existing installations may not have a navigation_data section in config.php.
 * This helper supplies conservative defaults so the feature degrades cleanly.
 *
 * @return array{bundled_navdata_path:string,cache_ttl_seconds:int,navigraph:array{enabled:bool,client_id:string,client_secret:string,scope:string,redirect_uri:string,authorization_endpoint:string,token_endpoint:string,packages_endpoint:string,package_format:string,lookup_endpoint_template:string,token_encryption_key:string}} Effective bundled-data, cache and Navigraph configuration.
 */
function navigation_data_config(): array
{
    $config = function_exists('Gallery\\Core\\cms_config') ? cms_config() : [];
    $navigation = is_array($config['navigation_data'] ?? null)
        ? $config['navigation_data']
        : [];
    $navigraph = is_array($navigation['navigraph'] ?? null)
        ? $navigation['navigraph']
        : [];

    $defaultNavigraph = [
        'enabled' => false,
        'client_id' => '',
        'client_secret' => '',
        'scope' => 'openid profile offline_access',
        'redirect_uri' => '',
        'authorization_endpoint' => 'https://identity.api.navigraph.com/connect/authorize',
        'token_endpoint' => 'https://identity.api.navigraph.com/connect/token',
        'packages_endpoint' => 'https://api.navigraph.com/v1/navdata/packages',
        'package_format' => '',
        'lookup_endpoint_template' => '',
        'token_encryption_key' => '',
    ];

    return [
        'bundled_navdata_path' => (string) (
            $navigation['bundled_navdata_path'] ?? navigation_data_default_bundled_path()
        ),
        'cache_ttl_seconds' => max(
            3600,
            (int) (
                $navigation['cache_ttl_seconds']
                ?? NAVIGATION_DATA_DEFAULT_CACHE_TTL_SECONDS
            ),
        ),
        'navigraph' => $navigraph + $defaultNavigraph,
    ];
}

/**
 * Return the default bundled navigation-data CSV path.
 *
 * @return string Text result for the caller.
 */
function navigation_data_default_bundled_path(): string
{
    return dirname(__DIR__, 2) . '/data/navdata/local_nav_points.csv';
}

/**
 * Return whether the optional remote cache migration has been applied.
 *
 * @return bool True when the condition matches.
 */
function navigation_data_cache_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_navigation_cache_schema_status(),
        'navigation_cache_render',
    );
}

/**
 * Return whether per-admin Navigraph account storage is available.
 *
 * @return bool True when the condition matches.
 */
function navigation_data_account_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_navigation_account_schema_status(),
        'navigation_account_render',
    );
}

/**
 * Return whether the existing local nav point table can be used.
 *
 * @return bool True when the condition matches.
 */
function navigation_data_local_db_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_navigation_local_schema_status(),
        'navigation_local_render',
    );
}

/**
 * Build an admin and diagnostics status snapshot for the hybrid navdata layer.
 *
 * @return array{cache_ready:bool,local_db_ready:bool,bundled_path:string,bundled_count:int,cache_count:int,cache_last_update:string,local_db_count:int,navigraph:array{enabled:bool,configured:bool,connected:bool,account_storage_ready:bool,persistent_connection:bool,client_id_present:bool,lookup_endpoint_configured:bool,packages_endpoint:string,redirect_uri:string,package_cycle:string,package_status:string,package_format:string,package_checked_at:string,token_expires_at:int,access_token_valid:bool,scope:string,display_name:string,subscription:scalar|array{...}|null}} Schema availability and provider counts with Navigraph connection status.
 */
function navigation_data_status(): array
{
    $bundled = navigation_data_bundled_index();
    $status = [
        'cache_ready' => navigation_data_cache_schema_ready(),
        'local_db_ready' => navigation_data_local_db_schema_ready(),
        'bundled_path' => navigation_data_config()['bundled_navdata_path'],
        'bundled_count' => count($bundled),
        'cache_count' => 0,
        'cache_last_update' => '',
        'local_db_count' => 0,
        'navigraph' => navigation_data_navigraph_status(),
    ];

    if ($status['cache_ready']) {
        try {
            $cacheStatus = navigation_data_model_cache_status();
            $status['cache_count'] = $cacheStatus['count'];
            $status['cache_last_update'] = $cacheStatus['last_update'];
        } catch (PDOException) {
            $status['cache_ready'] = false;
        }
    }

    if ($status['local_db_ready']) {
        try {
            $status['local_db_count'] =
                navigation_data_model_local_point_count();
        } catch (PDOException) {
            $status['local_db_ready'] = false;
        }
    }

    return $status;
}

/**
 * Resolve a navigation identifier through local, cached, and optional remote providers.
 *
 * The default order is intentionally offline-first. Navigraph is used only when
 * the point is not known locally or when a caller explicitly asks for remote data.
 *
 * @param string $ident Ident value.
 * @param array{force_remote?:bool,allow_remote?:bool} $options Optional lookup controls; force_remote skips the first local lookup, and allow_remote controls the Navigraph lookup (default true).
 * @return array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}|null Resolved local, cached or permitted remote navigation point.
 */
function navigation_data_resolve_ident(
    string $ident,
    array $options = [],
): ?array {
    $normalizedIdent = navigation_data_normalize_ident($ident);
    if ($normalizedIdent === '') {
        return null;
    }

    $forceRemote = !empty($options['force_remote']);
    $allowRemote =
        !array_key_exists('allow_remote', $options)
        || (bool) $options['allow_remote'];

    if (!$forceRemote) {
        $localPoint = navigation_data_local_lookup($normalizedIdent);
        if ($localPoint !== null) {
            return $localPoint;
        }
    }

    $cachedPoint = navigation_data_cache_read($normalizedIdent);
    if ($cachedPoint !== null) {
        return $cachedPoint;
    }

    if ($allowRemote && navigation_data_navigraph_connected()) {
        $remotePoint = navigation_data_navigraph_lookup($normalizedIdent);
        if ($remotePoint !== null) {
            navigation_data_cache_write(
                $normalizedIdent,
                $remotePoint,
                NAVIGATION_DATA_SOURCE_NAVIGRAPH,
                navigation_data_navigraph_cycle(),
            );
            return $remotePoint;
        }
    }

    return $forceRemote ? navigation_data_local_lookup($normalizedIdent) : null;
}

/**
 * Resolve one identifier using only local offline providers.
 *
 * @param string $ident Ident value.
 * @return array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}|null Matching bundled point, or null when the identifier is absent.
 */
function navigation_data_local_lookup(string $ident): ?array
{
    $normalizedIdent = navigation_data_normalize_ident($ident);
    if ($normalizedIdent === '') {
        return null;
    }

    $dbPoint = navigation_data_local_db_lookup($normalizedIdent);
    if ($dbPoint !== null) {
        return $dbPoint;
    }

    return navigation_data_bundled_lookup($normalizedIdent);
}

/**
 * Resolve one identifier from the admin-imported local nav point table.
 *
 * @param string $ident Ident value.
 * @return array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}|null Locally imported point, or null when absent or unavailable.
 */
function navigation_data_local_db_lookup(string $ident): ?array
{
    if (!navigation_data_local_db_schema_ready()) {
        return null;
    }

    $row = navigation_data_model_local_point($ident);
    if ($row === null) {
        return null;
    }

    return navigation_data_point_from_values(
        (string) $row['ident'],
        (float) $row['latitude'],
        (float) $row['longitude'],
        (string) ($row['kind'] ?? 'navdata'),
        NAVIGATION_DATA_SOURCE_LOCAL_DB,
        (string) ($row['cycle'] ?? ''),
        (string) ($row['region'] ?? ''),
    );
}

/**
 * Resolve one identifier from the bundled offline CSV file.
 *
 * @param string $ident Ident value.
 * @return array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}|null Matching point from local database or bundled data, or null when unavailable.
 */
function navigation_data_bundled_lookup(string $ident): ?array
{
    $index = navigation_data_bundled_index();
    $normalizedIdent = navigation_data_normalize_ident($ident);
    return $index[$normalizedIdent] ?? null;
}

/**
 * Load the compact bundled navigation-data index.
 *
 * The bundled dataset is deliberately small and safe to scan into memory. Large
 * imports belong in the database table, which supports indexed incremental lookup.
 *
 * @return array<string,array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}> Points indexed by normalized identifier.
 */
function navigation_data_bundled_index(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $cache = [];
    $path = (string) navigation_data_config()['bundled_navdata_path'];
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        return $cache;
    }

    $stream = fopen($path, 'r');
    if ($stream === false) {
        return $cache;
    }

    try {
        $headers = fgetcsv($stream);
        if (!is_array($headers)) {
            return $cache;
        }
        $headers = array_map(static fn(string|null $header): string => strtolower(trim(
            (string) $header,
        )), $headers);

        while (($values = fgetcsv($stream)) !== false) {
            if (!is_array($values)) {
                continue;
            }
            $row = [];
            foreach ($headers as $index => $name) {
                if ($name !== '') {
                    $row[$name] = $values[$index] ?? '';
                }
            }

            $ident = navigation_data_normalize_ident(
                (string) ($row['ident'] ?? ''),
            );
            $latitude = navigation_data_float_or_null(
                $row['latitude'] ?? $row['lat'] ?? null,
            );
            $longitude = navigation_data_float_or_null(
                $row['longitude'] ?? $row['lon'] ?? $row['lng'] ?? null,
            );
            if ($ident === '' || $latitude === null || $longitude === null) {
                continue;
            }

            $candidateIdents = navigation_data_bundled_ident_candidates(
                $row,
                $ident,
            );
            foreach ($candidateIdents as $candidateIdent) {
                $point = navigation_data_point_from_values(
                    $candidateIdent,
                    $latitude,
                    $longitude,
                    (string) ($row['kind'] ?? 'waypoint'),
                    (string) ($row['source'] ?? NAVIGATION_DATA_SOURCE_BUNDLED),
                    (string) ($row['cycle'] ?? NAVIGATION_DATA_BUNDLED_CYCLE),
                    (string) ($row['region'] ?? ''),
                    (string) ($row['name'] ?? ''),
                );
                if ($point !== null && !isset($cache[$candidateIdent])) {
                    $cache[$candidateIdent] = $point;
                }
            }
        }
    } finally {
        fclose($stream);
    }

    return $cache;
}

/**
 * Return all lookup identifiers represented by one bundled CSV row.
 *
 * @param array<string,string> $row CSV fields keyed by normalized header name.
 * @param string $fallbackIdent Fallback ident value.
 * @return list<string> Unique normalized identifiers represented by the row.
 */
function navigation_data_bundled_ident_candidates(
    array $row,
    string $fallbackIdent,
): array {
    $candidates = [$fallbackIdent];
    foreach (['icao', 'iata', 'gps_code', 'local_code'] as $field) {
        $candidate = navigation_data_normalize_ident(
            (string) ($row[$field] ?? ''),
        );
        if ($candidate !== '') {
            $candidates[] = $candidate;
        }
    }
    return array_values(array_unique($candidates));
}

/**
 * Build a normalized navigation point payload.
 *
 * @param string $ident Ident value.
 * @param float $latitude Latitude value.
 * @param float $longitude Longitude value.
 * @param string $kind Kind value.
 * @param string $source Source value.
 * @param string $cycle Cycle value.
 * @param string $region Region value.
 * @param string $name Name value.
 * @return array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}|null Normalized point, or null for invalid coordinates or identifier.
 */
function navigation_data_point_from_values(
    string $ident,
    float $latitude,
    float $longitude,
    string $kind,
    string $source,
    string $cycle = '',
    string $region = '',
    string $name = '',
): ?array {
    if (
        $latitude < -90.0
        || $latitude > 90.0
        || $longitude < -180.0
        || $longitude > 180.0
    ) {
        return null;
    }

    $normalizedIdent = navigation_data_normalize_ident($ident);
    if ($normalizedIdent === '') {
        return null;
    }

    $kind = navigation_data_normalize_kind($kind);
    $source = trim($source) !== ''
        ? substr(trim($source), 0, 64)
        : NAVIGATION_DATA_SOURCE_BUNDLED;
    $displayName = trim($name) !== '' ? trim($name) : $normalizedIdent;

    return [
        'ident' => $normalizedIdent,
        'name' => substr($displayName, 0, 128),
        'latitude' => round($latitude, 7),
        'longitude' => round($longitude, 7),
        'kind' => $kind,
        'source' => $source,
        'cycle' => substr(
            trim($cycle) !== '' ? trim($cycle) : NAVIGATION_DATA_BUNDLED_CYCLE,
            0,
            32,
        ),
        'region' => substr(strtoupper(trim($region)), 0, 32),
    ];
}

/**
 * Normalize an airport, fix, or navaid identifier for provider lookup.
 *
 * @param string $ident Ident value.
 * @return string Text result for the caller.
 */
function navigation_data_normalize_ident(string $ident): string
{
    $ident = strtoupper(trim($ident));
    $ident = preg_replace('/[^A-Z0-9_-]/', '', $ident) ?? '';
    return substr($ident, 0, 32);
}

/**
 * Normalize provider kind labels to stable UI/API values.
 *
 * @param string $kind Kind value.
 * @return string Text result for the caller.
 */
function navigation_data_normalize_kind(string $kind): string
{
    $kind = strtolower(trim($kind));
    $aliases = [
        'intersections' => 'fix',
        'intersection' => 'fix',
        'waypoint' => 'fix',
        'airport_icao' => 'airport',
        'airport_iata' => 'airport',
        'dme' => 'navaid',
        'vor/dme' => 'vor',
        'vordme' => 'vor',
    ];
    $kind = $aliases[$kind] ?? $kind;
    if (!in_array(
        $kind,
        [
            'airport',
            'fix',
            'vor',
            'ndb',
            'navaid',
            'airway',
            'manual',
            'coordinate',
        ],
        true,
    )) {
        return 'waypoint';
    }
    return $kind;
}

/**
 * Convert a scalar value to float or null.
 *
 * @param scalar|\Stringable|array{...}|resource|null $value Value converted to text before numeric validation.
 * @return ?float Finite numeric value, or null for empty, nonnumeric or nonfinite input.
 */
function navigation_data_float_or_null(mixed $value): ?float
{
    $text = trim((string) $value);
    if ($text === '' || !is_numeric($text)) {
        return null;
    }
    $float = (float) $text;
    return is_finite($float) ? $float : null;
}

/**
 * Read a cached remote point for one identifier.
 *
 * @param string $ident Ident value.
 * @return array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}|null Cached point with its remote provider identity, or null when unavailable.
 */
function navigation_data_cache_read(string $ident): ?array
{
    if (!navigation_data_cache_schema_ready()) {
        return null;
    }

    $normalizedIdent = navigation_data_normalize_ident($ident);
    if ($normalizedIdent === '') {
        return null;
    }

    $row = navigation_data_model_cached_point($normalizedIdent, now_sql());
    if ($row === null) {
        return null;
    }

    $decoded = json_decode((string) ($row['payload_json'] ?? ''), true);
    if (!is_array($decoded)) {
        return null;
    }

    $point = navigation_data_point_from_values(
        (string) ($decoded['ident'] ?? $normalizedIdent),
        (float) ($decoded['latitude'] ?? $decoded['lat'] ?? 0.0),
        (float) ($decoded['longitude'] ?? $decoded['lng'] ?? 0.0),
        (string) ($decoded['kind'] ?? 'waypoint'),
        (string) ($row['source'] ?? NAVIGATION_DATA_SOURCE_REMOTE_CACHE),
        (string) ($row['cycle'] ?? $decoded['cycle'] ?? ''),
        (string) ($decoded['region'] ?? ''),
        (string) ($decoded['name'] ?? ''),
    );
    if ($point === null) {
        return null;
    }

    $point['source'] = NAVIGATION_DATA_SOURCE_REMOTE_CACHE;
    $point['remote_source'] = (string) ($row['source'] ?? '');
    return $point;
}

/**
 * Persist a resolved remote point in the shared cache table.
 *
 * @param string $ident Ident value.
 * @param array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string} $point Validated navigation point payload.
 * @param string $source Source value.
 * @param string $cycle Provider dataset cycle.
 * @return void Persists the normalized point when cache storage is available.
 */
function navigation_data_cache_write(
    string $ident,
    array $point,
    string $source,
    string $cycle,
): void {
    if (!navigation_data_cache_schema_ready()) {
        return;
    }

    $normalizedIdent = navigation_data_normalize_ident($ident);
    if ($normalizedIdent === '') {
        return;
    }

    $normalizedPoint = navigation_data_point_from_values(
        (string) ($point['ident'] ?? $normalizedIdent),
        (float) ($point['latitude'] ?? $point['lat'] ?? 0.0),
        (float) ($point['longitude'] ?? $point['lng'] ?? 0.0),
        (string) ($point['kind'] ?? 'waypoint'),
        $source,
        $cycle,
        (string) ($point['region'] ?? ''),
        (string) ($point['name'] ?? ''),
    );
    if ($normalizedPoint === null) {
        return;
    }

    $now = now_sql();
    $expiresAt = gmdate(
        'Y-m-d H:i:s',
        time() + (int) navigation_data_config()['cache_ttl_seconds'],
    );
    $cacheKey = hash('sha256', implode('|', [
        $source,
        $cycle,
        $normalizedIdent,
        $normalizedPoint['kind'],
    ]));
    navigation_data_model_cache_upsert(
        $cacheKey,
        $normalizedIdent,
        (string) $normalizedPoint['kind'],
        substr(trim($source), 0, 64),
        substr(
            trim($cycle) !== '' ? trim($cycle) : NAVIGATION_DATA_BUNDLED_CYCLE,
            0,
            32,
        ),
        (string) json_encode(
            $normalizedPoint,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ),
        $expiresAt,
        $now,
    );
}

/**
 * Return whether Navigraph is configured enough to start OAuth.
 *
 * @return bool True when the condition matches.
 */
function navigation_data_navigraph_configured(): bool
{
    $config = navigation_data_config()['navigraph'];
    return (
        !empty($config['enabled'])
            && trim((string) ($config['client_id'] ?? '')) !== ''
    );
}

/**
 * Return whether the current admin session contains a Navigraph token set.
 *
 * @return bool True when the condition matches.
 */
function navigation_data_navigraph_connected(): bool
{
    $session = navigation_data_navigraph_session();
    return (
        trim((string) ($session['access_token'] ?? '')) !== ''
            || trim((string) ($session['refresh_token'] ?? '')) !== ''
    );
}

/**
 * Return the stored Navigraph session data.
 *
 * @return array<string,mixed> Current in-memory or hydrated Navigraph account state.
 */
function navigation_data_navigraph_session(): array
{
    $session = session_context_get('navigation_data_navigraph') ?? [];
    if (
        is_array($session)
        && (
            trim((string) ($session['access_token'] ?? '')) !== ''
            || trim((string) ($session['refresh_token'] ?? '')) !== ''
        )
    ) {
        return $session;
    }

    $storedSession = navigation_data_navigraph_load_account_session();
    if ($storedSession !== []) {
        session_context_set('navigation_data_navigraph', $storedSession);
        return $storedSession;
    }

    return is_array($session) ? $session : [];
}

/**
 * Store Navigraph session data after token exchange or refresh.
 *
 * @param array<string,mixed> $tokenPayload Decoded token response fields supplied by the provider.
 * @return void Does not return a value.
 */
function navigation_data_navigraph_store_tokens(array $tokenPayload): void
{
    $schemaStatus = presentation_navigation_account_schema_status();
    presentation_schema_assert_known(
        $schemaStatus,
        'navigation_account_token_store',
        'Navigation account storage could not be verified. The OAuth token exchange was not committed to the session.',
    );
    $persistentStorageAvailable = schema_inspection_is_available($schemaStatus);
    $previousSession = navigation_data_navigraph_session();
    $accessToken = (string) ($tokenPayload['access_token'] ?? '');
    $refreshToken = (string) ($tokenPayload['refresh_token'] ?? '');
    $idToken = (string) ($tokenPayload['id_token'] ?? '');
    $expiresIn = max(0, (int) ($tokenPayload['expires_in'] ?? 0));
    $claims = navigation_data_jwt_payload($accessToken);
    if ($claims === [] && $idToken !== '') {
        $claims = navigation_data_jwt_payload($idToken);
    }

    $storedSession = [
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken !== ''
            ? $refreshToken
            : (string) ($previousSession['refresh_token'] ?? ''),
        'id_token' => $idToken !== ''
            ? $idToken
            : (string) ($previousSession['id_token'] ?? ''),
        'expires_at' => $expiresIn > 0 ? time() + $expiresIn - 60 : 0,
        'scope' => (string) (
            $tokenPayload['scope']
            ?? $previousSession['scope']
            ?? ''
        ),
        'subscription' =>
            $claims['subscription'] ?? $previousSession['subscription'] ?? null,
        'claims' => $claims !== []
            ? $claims
            : (
                is_array($previousSession['claims'] ?? null)
                    ? $previousSession['claims']
                    : []
            ),
        'package_cycle' => (string) ($previousSession['package_cycle'] ?? ''),
        'package_status' => (string) ($previousSession['package_status'] ?? ''),
        'package_format' => (string) ($previousSession['package_format'] ?? ''),
        'package_checked_at' => (string) (
            $previousSession['package_checked_at'] ?? ''
        ),
        'updated_at' => now_sql(),
    ];

    session_context_set('navigation_data_navigraph', $storedSession);
    if ($persistentStorageAvailable) {
        navigation_data_navigraph_persist_session($storedSession);
    }
}

/**
 * Delete persisted Navigraph credentials and clear their two session values.
 *
 * @return void Does not return a value.
 */
function navigation_data_navigraph_disconnect(): void
{
    navigation_data_navigraph_delete_account_session();
    session_context_remove(
        'navigation_data_navigraph',
        'navigation_data_navigraph_oauth',
    );
}

/**
 * Return a status snapshot for Navigraph UI and diagnostics.
 *
 * @return array{enabled:bool,configured:bool,connected:bool,account_storage_ready:bool,persistent_connection:bool,client_id_present:bool,lookup_endpoint_configured:bool,packages_endpoint:string,redirect_uri:string,package_cycle:string,package_status:string,package_format:string,package_checked_at:string,token_expires_at:int,access_token_valid:bool,scope:string,display_name:string,subscription:scalar|array{...}|null} Navigraph configuration, connection, package, token, and account display status.
 */
function navigation_data_navigraph_status(): array
{
    $config = navigation_data_config()['navigraph'];
    $session = navigation_data_navigraph_session();
    $claims = is_array($session['claims'] ?? null) ? $session['claims'] : [];
    $displayName = navigation_data_navigraph_display_name($claims);
    $tokenExpiresAt = (int) ($session['expires_at'] ?? 0);

    return [
        'enabled' => !empty($config['enabled']),
        'configured' => navigation_data_navigraph_configured(),
        'connected' => navigation_data_navigraph_connected(),
        'account_storage_ready' => navigation_data_account_schema_ready(),
        'persistent_connection' => navigation_data_navigraph_account_exists(),
        'client_id_present' =>
            trim((string) ($config['client_id'] ?? '')) !== '',
        'lookup_endpoint_configured' =>
            trim((string) ($config['lookup_endpoint_template'] ?? '')) !== '',
        'packages_endpoint' => (string) ($config['packages_endpoint'] ?? ''),
        'redirect_uri' => navigation_data_navigraph_redirect_uri(),
        'package_cycle' => (string) ($session['package_cycle'] ?? ''),
        'package_status' => (string) ($session['package_status'] ?? ''),
        'package_format' => (string) ($session['package_format'] ?? ''),
        'package_checked_at' => (string) ($session['package_checked_at'] ?? ''),
        'token_expires_at' => $tokenExpiresAt,
        'access_token_valid' => $tokenExpiresAt > time(),
        'scope' => (string) ($session['scope'] ?? ''),
        'display_name' => $displayName,
        'subscription' => $session['subscription'] ?? null,
    ];
}

/**
 * Return the current authenticated admin user id when available.
 *
 * @return int Integer result for the caller.
 */
function navigation_data_current_user_id(): int
{
    if (!function_exists('Gallery\\Core\\current_user')) {
        return 0;
    }
    $user = current_user();
    return is_array($user) ? max(0, (int) ($user['id'] ?? 0)) : 0;
}

/**
 * Return whether a persistent Navigraph account row exists for this admin.
 *
 * @return bool True when the condition matches.
 */
function navigation_data_navigraph_account_exists(): bool
{
    if (!navigation_data_account_schema_ready()) {
        return false;
    }
    $userId = navigation_data_current_user_id();
    if ($userId <= 0) {
        return false;
    }

    try {
        return navigation_data_model_account_exists($userId);
    } catch (PDOException) {
        return false;
    }
}

/**
 * Load a persisted Navigraph session for the current admin user.
 *
 * @return array{access_token:string,refresh_token:string,id_token:string,expires_at:int,scope:string,subscription:array<string,mixed>|null,claims:array<string,mixed>,package_cycle:string,package_status:string,package_format:string,package_checked_at:string,updated_at:string} Persisted decrypted account session, or an empty array when unavailable.
 */
function navigation_data_navigraph_load_account_session(): array
{
    if (!navigation_data_account_schema_ready()) {
        return [];
    }
    $userId = navigation_data_current_user_id();
    if ($userId <= 0) {
        return [];
    }

    try {
        $row = navigation_data_model_account($userId);
    } catch (PDOException) {
        return [];
    }

    if ($row === null) {
        return [];
    }

    $accessToken = navigation_data_decrypt_secret(
        (string) ($row['access_token_cipher'] ?? ''),
    );
    $refreshToken = navigation_data_decrypt_secret(
        (string) ($row['refresh_token_cipher'] ?? ''),
    );
    $idToken = navigation_data_decrypt_secret(
        (string) ($row['id_token_cipher'] ?? ''),
    );
    if ($accessToken === '' && $refreshToken === '') {
        return [];
    }

    $claims = json_decode((string) ($row['claims_json'] ?? ''), true);
    $subscription = json_decode(
        (string) ($row['subscription_json'] ?? ''),
        true,
    );

    return [
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken,
        'id_token' => $idToken,
        'expires_at' => (int) ($row['token_expires_at'] ?? 0),
        'scope' => (string) ($row['scope_text'] ?? ''),
        'subscription' => is_array($subscription) ? $subscription : null,
        'claims' => is_array($claims) ? $claims : [],
        'package_cycle' => (string) ($row['package_cycle'] ?? ''),
        'package_status' => (string) ($row['package_status'] ?? ''),
        'package_format' => (string) ($row['package_format'] ?? ''),
        'package_checked_at' => (string) ($row['package_checked_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

/**
 * Persist the current Navigraph session for the active admin user.
 *
 * @param array<string,mixed> $session Current Navigraph token and package session fields.
 * @return void Persists the session when account storage exists; legacy installations retain session-only state.
 */
function navigation_data_navigraph_persist_session(array $session): void
{
    $schemaStatus = presentation_navigation_account_schema_status();
    presentation_schema_assert_known(
        $schemaStatus,
        'navigation_account_save',
        'Navigation account storage could not be verified. Credentials were not persisted.',
    );
    if (!schema_inspection_is_available($schemaStatus)) {
        // Confirmed pre-migration installations retain the historical session-only
        // Navigraph connection. Unknown state is refused above and cannot silently
        // become that legacy fallback.
        return;
    }
    $userId = navigation_data_current_user_id();
    if ($userId <= 0) {
        return;
    }

    $accessTokenCipher = navigation_data_encrypt_secret(
        (string) ($session['access_token'] ?? ''),
    );
    $refreshTokenCipher = navigation_data_encrypt_secret(
        (string) ($session['refresh_token'] ?? ''),
    );
    $idTokenCipher = navigation_data_encrypt_secret(
        (string) ($session['id_token'] ?? ''),
    );
    if ($accessTokenCipher === '' && $refreshTokenCipher === '') {
        return;
    }

    $now = now_sql();
    $claims = is_array($session['claims'] ?? null) ? $session['claims'] : [];
    $subscription = is_array($session['subscription'] ?? null)
        ? $session['subscription']
        : null;

    try {
        navigation_data_model_account_upsert(
            $userId,
            [
                'access_token_cipher' => $accessTokenCipher,
                'refresh_token_cipher' => $refreshTokenCipher,
                'id_token_cipher' => $idTokenCipher,
                'token_expires_at' => max(
                    0,
                    (int) ($session['expires_at'] ?? 0),
                ),
                'scope_text' => substr(
                    (string) ($session['scope'] ?? ''),
                    0,
                    512,
                ),
                'claims_json' => json_encode(
                    $claims,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                ),
                'subscription_json' => $subscription !== null
                    ? json_encode(
                        $subscription,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                    )
                    : null,
                'package_cycle' => substr(
                    (string) ($session['package_cycle'] ?? ''),
                    0,
                    32,
                ),
                'package_status' => substr(
                    (string) ($session['package_status'] ?? ''),
                    0,
                    64,
                ),
                'package_format' => substr(
                    (string) ($session['package_format'] ?? ''),
                    0,
                    64,
                ),
                'package_checked_at' => trim(
                    (string) ($session['package_checked_at'] ?? ''),
                ) !== ''
                    ? (string) $session['package_checked_at']
                    : null,
            ],
            $now,
        );
    } catch (PDOException $exception) {
        admin_log_event(
            'warning',
            'navigation_data.navigraph_persist_failed',
            'Navigraph account session could not be persisted.',
            [
                'error_code' => schema_inspection_error_code($exception),
            ],
        );
    }
}

/**
 * Delete the persisted Navigraph session for the active admin user.
 *
 * @return void Deletes the account row when persistent storage is available.
 */
function navigation_data_navigraph_delete_account_session(): void
{
    $schemaStatus = presentation_navigation_account_delete_schema_status();
    presentation_schema_assert_known(
        $schemaStatus,
        'navigation_account_delete',
        'Navigation account revocation could not verify its database schema. No credential row was changed.',
    );
    if (!schema_inspection_is_available($schemaStatus)) {
        // No persistent account table exists on confirmed legacy installations, so
        // disconnect can safely continue by clearing only the PHP session.
        return;
    }
    $userId = navigation_data_current_user_id();
    if ($userId <= 0) {
        return;
    }

    try {
        navigation_data_model_account_delete($userId);
    } catch (PDOException $exception) {
        admin_log_event(
            'warning',
            'navigation_data.navigraph_delete_failed',
            'Navigraph account session could not be deleted.',
            [
                'error_code' => schema_inspection_error_code($exception),
            ],
        );
    }
}

/**
 * Return a display name from OAuth claims without trusting it for authorization.
 *
 * @param array{name?:mixed,preferred_username?:mixed,email?:mixed,sub?:mixed,...} $claims OAuth claims considered as display-name candidates.
 * @return string First non-empty candidate, truncated to 190 characters, or an empty string.
 */
function navigation_data_navigraph_display_name(array $claims): string
{
    foreach (['name', 'preferred_username', 'email', 'sub'] as $field) {
        $value = trim((string) ($claims[$field] ?? ''));
        if ($value !== '') {
            return substr($value, 0, 190);
        }
    }
    return '';
}

/**
 * Encrypt an OAuth token for database storage.
 *
 * @param string $secret Secret value.
 * @return string Text result for the caller.
 */
function navigation_data_encrypt_secret(string $secret): string
{
    if ($secret === '') {
        return '';
    }
    if (!function_exists('openssl_encrypt')) {
        return '';
    }

    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt(
        $secret,
        'aes-256-gcm',
        navigation_data_secret_key(),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        'navigation-data',
    );
    if ($cipher === false || $tag === '') {
        return '';
    }

    return 'v1:'
        . base64_encode(json_encode([
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'cipher' => base64_encode($cipher),
        ], JSON_UNESCAPED_SLASHES));
}

/**
 * Decrypt an OAuth token previously written by navigation_data_encrypt_secret().
 *
 * @param string $encoded Encoded value.
 * @return string Text result for the caller.
 */
function navigation_data_decrypt_secret(string $encoded): string
{
    if (
        $encoded === ''
        || !str_starts_with($encoded, 'v1:')
        || !function_exists('openssl_decrypt')
    ) {
        return '';
    }

    $json = base64_decode(substr($encoded, 3), true);
    if ($json === false) {
        return '';
    }
    $payload = json_decode($json, true);
    if (!is_array($payload)) {
        return '';
    }

    $iv = base64_decode((string) ($payload['iv'] ?? ''), true);
    $tag = base64_decode((string) ($payload['tag'] ?? ''), true);
    $cipher = base64_decode((string) ($payload['cipher'] ?? ''), true);
    if ($iv === false || $tag === false || $cipher === false) {
        return '';
    }

    $plain = openssl_decrypt(
        $cipher,
        'aes-256-gcm',
        navigation_data_secret_key(),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        'navigation-data',
    );
    return $plain === false ? '' : $plain;
}

/**
 * Return the binary encryption key used for optional OAuth token persistence.
 *
 * @return string Text result for the caller.
 */
function navigation_data_secret_key(): string
{
    $config = cms_config();
    $navigation = is_array($config['navigation_data'] ?? null)
        ? $config['navigation_data']
        : [];
    $navigraph = is_array($navigation['navigraph'] ?? null)
        ? $navigation['navigraph']
        : [];
    $configuredKey = trim((string) ($navigraph['token_encryption_key'] ?? ''));
    $keyMaterial = $configuredKey !== ''
        ? $configuredKey
        : implode('|', [
            (string) ($config['visitor_vote_secret'] ?? ''),
            (string) ($config['setup_key'] ?? ''),
            (string) ($config['base_url'] ?? ''),
            is_array($config['database'] ?? null)
                ? (string) ($config['database']['password'] ?? '')
                : '',
        ]);

    return hash('sha256', $keyMaterial !== '' ? $keyMaterial : __FILE__, true);
}

/**
 * Return the best known Navigraph AIRAC cycle for cache partitioning.
 *
 * @return string Text result for the caller.
 */
function navigation_data_navigraph_cycle(): string
{
    $session = navigation_data_navigraph_session();
    $cycle = trim((string) ($session['package_cycle'] ?? ''));
    return $cycle !== '' ? $cycle : gmdate('Ymd');
}

/**
 * Build the OAuth authorization URL and store PKCE state in the session.
 *
 * @return string Text result for the caller.
 */
function navigation_data_navigraph_authorization_url(): string
{
    if (!navigation_data_navigraph_configured()) {
        throw new RuntimeException(
            'Navigraph OAuth is not configured. Add navigation_data.navigraph.client_id to config.php first.',
        );
    }

    $config = navigation_data_config()['navigraph'];
    $state = navigation_data_random_url_token(32);
    $verifier = navigation_data_random_url_token(64);
    $challenge = rtrim(
        strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'),
        '=',
    );
    $redirectUri = navigation_data_navigraph_redirect_uri();

    session_context_set('navigation_data_navigraph_oauth', [
        'state' => $state,
        'verifier' => $verifier,
        'created_at' => time(),
    ]);

    $query = http_build_query([
        'client_id' => (string) $config['client_id'],
        'response_type' => 'code',
        'redirect_uri' => $redirectUri,
        'scope' => (string) (
            $config['scope'] ?? 'openid profile offline_access'
        ),
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ]);

    return (
        rtrim((string) $config['authorization_endpoint'], '?') . '?' . $query
    );
}

/**
 * Exchange an OAuth code for Navigraph tokens and store them in the session.
 *
 * @param string $code Authorization code returned by the provider.
 * @param string $state OAuth state value returned by the provider.
 * @param callable(string,array<string,string>,int):string|null $postForm Optional HTTP form transport; null uses the production HTTP adapter.
 * @return void Does not return a value.
 */
function navigation_data_navigraph_exchange_code(
    string $code,
    string $state,
    ?callable $postForm = null,
): void {
    $oauth = session_context_get('navigation_data_navigraph_oauth') ?? [];
    if (
        !is_array($oauth)
        || !hash_equals((string) ($oauth['state'] ?? ''), $state)
    ) {
        throw new RuntimeException(
            'Navigraph login state did not match. Start the connection again.',
        );
    }

    $createdAt = (int) ($oauth['created_at'] ?? 0);
    if ($createdAt <= 0 || (time() - $createdAt) > 900) {
        throw new RuntimeException(
            'Navigraph login state expired. Start the connection again.',
        );
    }

    $config = navigation_data_config()['navigraph'];
    $fields = [
        'grant_type' => 'authorization_code',
        'client_id' => (string) $config['client_id'],
        'code' => $code,
        'redirect_uri' => navigation_data_navigraph_redirect_uri(),
        'code_verifier' => (string) ($oauth['verifier'] ?? ''),
    ];
    if (trim((string) ($config['client_secret'] ?? '')) !== '') {
        $fields['client_secret'] = (string) $config['client_secret'];
    }

    $response = $postForm !== null
        ? $postForm((string) $config['token_endpoint'], $fields, 30)
        : navigation_data_http_post_form(
            (string) $config['token_endpoint'],
            $fields,
            30,
        );
    $payload = json_decode($response, true);
    if (
        !is_array($payload)
        || trim((string) ($payload['access_token'] ?? '')) === ''
    ) {
        throw new RuntimeException(
            'Navigraph token response did not contain an access token.',
        );
    }

    navigation_data_navigraph_store_tokens($payload);
    session_context_remove('navigation_data_navigraph_oauth');
}

/**
 * Refresh the Navigraph access token when possible.
 *
 * @return bool True when the condition matches.
 */
function navigation_data_navigraph_refresh_token_if_needed(): bool
{
    $session = navigation_data_navigraph_session();
    $expiresAt = (int) ($session['expires_at'] ?? 0);
    if (
        $expiresAt > (time() + 120)
        && trim((string) ($session['access_token'] ?? '')) !== ''
    ) {
        return true;
    }

    $refreshToken = trim((string) ($session['refresh_token'] ?? ''));
    if ($refreshToken === '' || !navigation_data_navigraph_configured()) {
        return false;
    }

    $config = navigation_data_config()['navigraph'];
    $fields = [
        'grant_type' => 'refresh_token',
        'client_id' => (string) $config['client_id'],
        'refresh_token' => $refreshToken,
    ];
    if (trim((string) ($config['client_secret'] ?? '')) !== '') {
        $fields['client_secret'] = (string) $config['client_secret'];
    }

    try {
        $response = navigation_data_http_post_form(
            (string) $config['token_endpoint'],
            $fields,
            30,
        );
        $payload = json_decode($response, true);
        if (
            !is_array($payload)
            || trim((string) ($payload['access_token'] ?? '')) === ''
        ) {
            return false;
        }
        navigation_data_navigraph_store_tokens($payload);
        return true;
    } catch (Throwable $exception) {
        admin_log_event(
            'warning',
            'navigation_data.navigraph_refresh_failed',
            'Navigraph token refresh failed.',
            [
                'error_code' => schema_inspection_error_code($exception),
            ],
        );
        return false;
    }
}

/**
 * Refresh the cached Navigraph package metadata for the current session.
 *
 * @return array{cycle:string,status:string,format:string,file_count:int} Selected package summary after its account cache has been updated and persisted.
 */
function navigation_data_navigraph_refresh_packages(): array
{
    if (!navigation_data_navigraph_refresh_token_if_needed()) {
        throw new RuntimeException(
            'Navigraph is not connected or the token could not be refreshed.',
        );
    }

    $config = navigation_data_config()['navigraph'];
    $url = (string) ($config['packages_endpoint'] ?? '');
    if ($url === '') {
        throw new RuntimeException(
            'Navigraph packages endpoint is not configured.',
        );
    }

    $format = trim((string) ($config['package_format'] ?? ''));
    if ($format !== '') {
        $url .=
            (str_contains($url, '?') ? '&' : '?')
            . http_build_query(['format' => $format]);
    }

    $session = navigation_data_navigraph_session();
    $response = navigation_data_http_get_json(
        $url,
        [
            'Authorization: Bearer '
                . (string) ($session['access_token'] ?? ''),
            'Accept: application/json',
        ],
        30,
    );
    $packages = json_decode($response, true);
    if (!is_array($packages)) {
        throw new RuntimeException(
            'Navigraph packages response was not valid JSON.',
        );
    }

    $bestPackage = navigation_data_navigraph_select_best_package($packages);
    if ($bestPackage === null) {
        throw new RuntimeException(
            'Navigraph packages response did not contain a usable package.',
        );
    }

    $session = navigation_data_navigraph_session();
    $session['package_cycle'] = (string) ($bestPackage['cycle'] ?? '');
    $session['package_status'] = (string) (
        $bestPackage['package_status'] ?? ''
    );
    $session['package_format'] = (string) ($bestPackage['format'] ?? '');
    $session['package_checked_at'] = now_sql();
    session_context_set('navigation_data_navigraph', $session);
    navigation_data_navigraph_persist_session($session);

    return [
        'cycle' => (string) ($bestPackage['cycle'] ?? ''),
        'status' => (string) ($bestPackage['package_status'] ?? ''),
        'format' => (string) ($bestPackage['format'] ?? ''),
        'file_count' => count((array) ($bestPackage['files'] ?? [])),
    ];
}

/**
 * Select the most useful package from a Navigraph packages response.
 *
 * @param list<array<string,mixed>> $packages Candidate package records from the provider response.
 * @return array<string,mixed>|null Highest-ranked current/older package, or null for no valid package.
 */
function navigation_data_navigraph_select_best_package(array $packages): ?array
{
    $flatPackages = array_values(array_filter($packages, static fn(mixed $package): bool => is_array(
        $package,
    )));
    if ($flatPackages === []) {
        return null;
    }

    usort($flatPackages, static function (array $left, array $right): int {
        $statusRank = ['current' => 0, 'outdated' => 1, 'future' => 2];
        $leftRank = $statusRank[(string) ($left['package_status'] ?? '')] ?? 9;
        $rightRank =
            $statusRank[(string) ($right['package_status'] ?? '')] ?? 9;
        if ($leftRank !== $rightRank) {
            return $leftRank <=> $rightRank;
        }
        return strcmp(
            (string) ($right['cycle'] ?? ''),
            (string) ($left['cycle'] ?? ''),
        );
    });

    return $flatPackages[0];
}

/**
 * Try a configured Navigraph-compatible point lookup endpoint.
 *
 * Navigraph's official Navigation Data API is package-based. This hook supports
 * approved custom formats or a thin private lookup endpoint without hard-coding
 * a non-existent public point-search API.
 *
 * @param string $ident Ident value.
 * @return array{ident:string,latitude:float,longitude:float,kind:string,source:string,cycle:string,region:string,name:string,remote_source?:string}|null Resolved point from the configured provider endpoint, or null when unavailable.
 */
function navigation_data_navigraph_lookup(string $ident): ?array
{
    $config = navigation_data_config()['navigraph'];
    $template = trim((string) ($config['lookup_endpoint_template'] ?? ''));
    if ($template === '') {
        return null;
    }

    if (!navigation_data_navigraph_refresh_token_if_needed()) {
        return null;
    }

    $session = navigation_data_navigraph_session();
    $url = strtr($template, [
        '{ident}' => rawurlencode($ident),
        '{cycle}' => rawurlencode(navigation_data_navigraph_cycle()),
    ]);

    try {
        $response = navigation_data_http_get_json(
            $url,
            [
                'Authorization: Bearer '
                    . (string) ($session['access_token'] ?? ''),
                'Accept: application/json',
            ],
            20,
        );
        $payload = json_decode($response, true);
        if (!is_array($payload)) {
            return null;
        }
        $pointPayload = isset($payload[0]) && is_array($payload[0])
            ? $payload[0]
            : $payload;
        return navigation_data_point_from_values(
            (string) ($pointPayload['ident'] ?? $ident),
            (float) ($pointPayload['latitude'] ?? $pointPayload['lat'] ?? 0.0),
            (float) ($pointPayload['longitude'] ?? $pointPayload['lng'] ?? 0.0),
            (string) (
                $pointPayload['kind']
                ?? $pointPayload['type']
                ?? 'waypoint'
            ),
            NAVIGATION_DATA_SOURCE_NAVIGRAPH,
            navigation_data_navigraph_cycle(),
            (string) ($pointPayload['region'] ?? ''),
            (string) ($pointPayload['name'] ?? ''),
        );
    } catch (Throwable $exception) {
        admin_log_event(
            'warning',
            'navigation_data.navigraph_lookup_failed',
            'Navigraph point lookup failed.',
            [
                'ident' => $ident,
                'error_code' => schema_inspection_error_code($exception),
            ],
        );
        return null;
    }
}

/**
 * Build the effective Navigraph OAuth callback URI.
 *
 * @return string Text result for the caller.
 */
function navigation_data_navigraph_redirect_uri(): string
{
    $configured = trim(
        (string) (navigation_data_config()['navigraph']['redirect_uri'] ?? ''),
    );
    if ($configured !== '') {
        return $configured;
    }
    return absolute_public_url(url_for('admin_navigraph_callback'));
}

/**
 * Return a random URL-safe token.
 *
 * @param int $bytes Bytes value.
 * @return string Text result for the caller.
 */
function navigation_data_random_url_token(int $bytes): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

/**
 * Decode JWT payload claims without using them as proof of identity.
 *
 * The token was received directly from the token endpoint over HTTPS. The decoded
 * payload is used only for diagnostics and UI hints, not for granting admin access.
 *
 * @param string $jwt Jwt value.
 * @return array<string,mixed> Decoded unverified JWT claims, or an empty array for malformed input.
 */
function navigation_data_jwt_payload(string $jwt): array
{
    $parts = explode('.', $jwt);
    if (count($parts) < 2) {
        return [];
    }
    $payload = strtr($parts[1], '-_', '+/');
    $payload .= str_repeat('=', (4 - (strlen($payload) % 4)) % 4);
    $decoded = base64_decode($payload, true);
    if ($decoded === false) {
        return [];
    }
    $json = json_decode($decoded, true);
    return is_array($json) ? $json : [];
}

/**
 * POST an application/x-www-form-urlencoded request.
 *
 * @param string $url URL used by this workflow.
 * @param array<string,string|int|float|bool> $fields Form fields encoded into the request body.
 * @param int $timeoutSeconds Timeout seconds value.
 * @return string Successful HTTP response body.
 */
function navigation_data_http_post_form(
    string $url,
    array $fields,
    int $timeoutSeconds,
): string {
    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Could not initialize HTTP client.');
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min($timeoutSeconds, 15),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_USERAGENT =>
                'PHP-Gallery-CMS/'
                    . (
                        function_exists('Gallery\\Core\\cms_current_version')
                            ? cms_current_version()
                            : 'dev'
                    ),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($body === false || $status >= 400) {
            throw new RuntimeException(
                $error !== ''
                    ? $error
                    : 'HTTP request failed with status ' . $status . '.',
            );
        }
        return (string) $body;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'timeout' => $timeoutSeconds,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\nUser-Agent: PHP-Gallery-CMS\r\n",
            'content' => http_build_query($fields),
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false) {
        throw new RuntimeException(
            'HTTP request failed. Enable curl or allow_url_fopen.',
        );
    }
    return (string) $body;
}

/**
 * GET a JSON endpoint with optional headers.
 *
 * @param string $url URL used by this workflow.
 * @param list<string> $headers HTTP request header lines.
 * @param int $timeoutSeconds Timeout seconds value.
 * @return string Successful HTTP response body.
 */
function navigation_data_http_get_json(
    string $url,
    array $headers,
    int $timeoutSeconds,
): string {
    if (function_exists('Gallery\\Services\\http_fetch_with_headers')) {
        return http_fetch_with_headers($url, $timeoutSeconds, $headers);
    }

    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Could not initialize HTTP client.');
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min($timeoutSeconds, 15),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_USERAGENT =>
                'PHP-Gallery-CMS/'
                    . (
                        function_exists('Gallery\\Core\\cms_current_version')
                            ? cms_current_version()
                            : 'dev'
                    ),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($body === false || $status >= 400) {
            throw new RuntimeException(
                $error !== ''
                    ? $error
                    : 'HTTP request failed with status ' . $status . '.',
            );
        }
        return (string) $body;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeoutSeconds,
            'header' =>
                implode("\r\n", array_merge($headers, [
                    'User-Agent: PHP-Gallery-CMS',
                ])) . "\r\n",
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false) {
        throw new RuntimeException(
            'HTTP request failed. Enable curl or allow_url_fopen.',
        );
    }
    return (string) $body;
}
