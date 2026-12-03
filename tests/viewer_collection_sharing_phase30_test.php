<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/viewer_collection_sharing_phase30_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Protects the Phase 3.0 unlisted read-only viewer collection sharing boundary.
 *
 * Responsibilities:
 *   - Verify one active hashed bearer share is created/replaced/revoked through owner-only POST services
 *   - Verify raw share exchange creates only a bounded collection-specific session grant and redirects cleanly
 *   - Verify every clean shared view revalidates durable share/account state and live source authorization
 *   - Verify Admin/viewer/gallery authority domains remain independent from collection-share authority
 *   - Verify suspension/deletion/master-feature/schema-failure behavior remains fail-closed and scoped
 *   - Verify runtime imports and cryptographic/session helper contracts beyond PHP syntax lint
 *
 * Author:
 *   Rudolf Klusal
 *
 * Last Updated:
 *   2026-08-19
 */

declare(strict_types=1);

require_once __DIR__ . '/support/php_source.php';

/**
 * Assert one Phase 3.0 viewer-sharing regression condition.
 * @param bool $condition Whether the expected sharing behavior holds.
 * @param string $label Failure description included in the exception.
 * @return void Returns normally when the condition is true.
 */
function viewer_phase30_assert(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

/**
 * Extract one named function body from PHP source for focused contract checks.
 *
 * @param string $source PHP source text containing the named function.
 * @param string $functionName Declared function name whose body is extracted.
 * @return string Complete function declaration text, including its body.
 */
function viewer_phase30_function_source(
    string $source,
    string $functionName,
): string {
    $startMatch = [];
    $start = preg_match(
        '/function\\s+' . preg_quote($functionName, '/') . '\\s*\\(/',
        $source,
        $startMatch,
        PREG_OFFSET_CAPTURE,
    ) === 1
        ? $startMatch[0][1]
        : false;
    if ($start === false) {
        throw new RuntimeException('Function not found: ' . $functionName);
    }
    $brace = strpos($source, '{', $start);
    if ($brace === false) {
        throw new RuntimeException('Function body not found: ' . $functionName);
    }
    $depth = 0;
    for ($i = $brace, $length = strlen($source); $i < $length; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($source, $start, $i - $start + 1);
            }
        }
    }
    throw new RuntimeException('Unterminated function body: ' . $functionName);
}

/**
 * Verify every project function import in one module resolves to a real declaration.
 *
 * @param string $root Repository root directory.
 * @param string $modulePath Module path relative to the repository root.
 * @return void Returns normally only when every imported function resolves.
 */
function viewer_phase30_assert_function_imports_resolve(
    string $root,
    string $modulePath,
): void {
    $source = (string) file_get_contents($root . '/' . $modulePath);
    preg_match_all(
        '/^use function ([A-Za-z0-9_\\]+)\\([A-Za-z0-9_]+);$/m',
        $source,
        $matches,
        PREG_SET_ORDER,
    );
    foreach ($matches as $match) {
        $namespace = (string) $match[1];
        $functionName = (string) $match[2];
        $resolved = false;
        $iterator =
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $root . '/app',
                FilesystemIterator::SKIP_DOTS,
            ));
        foreach ($iterator as $fileInfo) {
            if (
                !$fileInfo->isFile()
                || strtolower($fileInfo->getExtension()) !== 'php'
            ) {
                continue;
            }
            $candidate = (string) file_get_contents($fileInfo->getPathname());
            if (!preg_match(
                '/namespace\s+' . preg_quote($namespace, '/') . '\s*;/',
                $candidate,
            )) {
                continue;
            }
            if (preg_match(
                '/function\s+' . preg_quote($functionName, '/') . '\s*\(/',
                $candidate,
            )) {
                $resolved = true;
                break;
            }
        }
        viewer_phase30_assert(
            $resolved,
            'Imported function must resolve: '
                . $modulePath
                . ' -> '
                . $namespace
                . '\\'
                . $functionName,
        );
    }
}

$root = dirname(__DIR__);
require_once $root . '/tests/support/module_source.php';
$servicePath = 'app/services/viewer_collection_shares.php';
$controllerPath = 'app/controllers/viewer_collection_shares.php';
$service = (string) file_get_contents($root . '/' . $servicePath);
$shareModel = (string) file_get_contents($root
    . '/app/models/viewer_collection_shares.php');
$collectionModel = (string) file_get_contents($root
    . '/app/models/viewer_collections.php');
$identityAdapter = (string) file_get_contents($root
    . '/app/bootstrap/viewer_identity_context.php');
$controller = (string) file_get_contents($root . '/' . $controllerPath);
$shareView = (string) file_get_contents($root
    . '/app/views/viewer_collection_shares.php');
$httpView = (string) file_get_contents($root . '/app/views/http.php');
$collectionsService = (string) file_get_contents($root
    . '/app/services/viewer_collections.php');
$collectionsController = (string) file_get_contents($root
    . '/app/controllers/viewer_collections.php');
$contentFoundations = (string) file_get_contents($root
    . '/app/services/viewer_content_foundations.php');
$imagesModel = (string) file_get_contents($root . '/app/models/images.php');
$accountsService = (string) file_get_contents($root
    . '/app/services/viewer_accounts.php');
$accountModel = (string) file_get_contents($root
    . '/app/models/viewer_accounts.php');
$adminAccountsService = (string) file_get_contents($root
    . '/app/services/viewer_admin_accounts.php');
$lifecycleService = (string) file_get_contents($root
    . '/app/services/viewer_lifecycle.php');
$lifecycleModel = (string) file_get_contents($root
    . '/app/models/viewer_lifecycle.php');
$rateLimits = (string) file_get_contents($root
    . '/app/services/viewer_rate_limits.php');
$featureFlags = module_source($root . '/app/services/feature_flags.php');
$dispatch = (string) file_get_contents($root . '/app/bootstrap/dispatch.php');
$routing = (string) file_get_contents($root . '/app/bootstrap/routing.php');
$urlHelpers = (string) file_get_contents($root . '/app/helpers_request.php');
$servicesBootstrap = (string) file_get_contents($root . '/app/services.php');
$controllersBootstrap = (string) file_get_contents($root
    . '/app/controllers.php');
$publicMedia = (string) file_get_contents($root
    . '/app/controllers/public_media.php');
$galleryAccess = (string) file_get_contents($root
    . '/app/services/gallery_access.php');
$migration = (string) file_get_contents($root
    . '/database/migrations/202608180001_viewer_security_foundations.php');
$css = (string) file_get_contents($root
    . '/public/assets/styles/public-shared.css');

viewer_phase30_assert(
    $service !== '' && $controller !== '' && $shareView !== '',
    'Dedicated Phase 3.0 service, controller, and view must exist.',
);
viewer_phase30_assert(
    php_source_contains(
        $servicesBootstrap,
        "'/services/viewer_collection_shares.php'",
    ),
    'Phase 3 service must load through app/services.php.',
);
viewer_phase30_assert(
    php_source_contains(
        $controllersBootstrap,
        "'/controllers/viewer_collection_shares.php'",
    ),
    'Phase 3 controller must load through app/controllers.php.',
);
viewer_phase30_assert(
    php_source_contains(
        $collectionsController,
        'render_viewer_collection_share_owner_section($viewer, $collectionId)',
    ),
    'Sharing must integrate into the existing private collection detail page.',
);
viewer_phase30_assert(
    str_contains($css, '.viewer-collection-share-url')
        && str_contains($css, '.viewer-collection-share-actions'),
    'Share management UI must use scoped existing stylesheet rules.',
);

// Runtime symbol audit for the new controller and any explicit project imports in the new service.
viewer_phase30_assert_function_imports_resolve($root, $servicePath);
viewer_phase30_assert_function_imports_resolve($root, $controllerPath);
foreach ([
    'viewer_accounts_enabled',
    'viewer_rate_limit_consume',
    'viewer_collection_lock_mutation_account',
    'viewer_collection_lock_owned',
    'security_opaque_token_generate',
    'security_authority_token_hash',
    'viewer_account_can_authenticate',
    'viewer_content_quota_config',
    'viewer_security_event_record',
] as $dependency) {
    $found = false;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $root . '/app/services',
        FilesystemIterator::SKIP_DOTS,
    ));
    foreach ($iterator as $fileInfo) {
        if (
            $fileInfo->isFile()
            && strtolower($fileInfo->getExtension()) === 'php'
        ) {
            $candidate = (string) file_get_contents($fileInfo->getPathname());
            if (preg_match(
                '/function\s+' . preg_quote($dependency, '/') . '\s*\(/',
                $candidate,
            )) {
                $found = true;
                break;
            }
        }
    }
    viewer_phase30_assert(
        $found,
        'Phase 3 service dependency must resolve: ' . $dependency,
    );
}

// Dormant schema is reused as-is. No plaintext/display-copy field is introduced.
viewer_phase30_assert(
    php_source_contains(
        $migration,
        'CREATE TABLE IF NOT EXISTS viewer_collection_share_tokens',
    ),
    'Existing dormant share-token table must be reused.',
);
foreach ([
    'viewer_collection_id',
    'created_by_viewer_account_id',
    'token_hash',
    'created_at',
    'last_used_at',
    'expires_at',
    'revoked_at',
] as $column) {
    viewer_phase30_assert(
        php_source_contains($migration, $column),
        'Dormant share schema is missing expected field: ' . $column,
    );
}
viewer_phase30_assert(
    php_source_contains($migration, 'viewer_collection_share_token_hash_unique')
        && php_source_contains(
            $migration,
            'viewer_collection_share_collection_state_index',
        ),
    'Dormant token-hash and collection/state indexes must remain available.',
);
viewer_phase30_assert(
    !preg_match(
        '/\b(plaintext_token|token_plaintext|share_url|encrypted_token|display_token)\b/i',
        $migration,
    ),
    'Share schema must not gain plaintext/reversible secret storage.',
);
$shareSchema = viewer_phase30_function_source(
    $service,
    'viewer_collection_shares_schema_status',
);
$privateSchema = viewer_phase30_function_source(
    $collectionsService,
    'viewer_collections_schema_status',
);
viewer_phase30_assert(
    php_source_contains(
        $shareSchema,
        "schema_inspection_table('viewer_collection_share_tokens')",
    ),
    'Sharing must have its own schema capability boundary.',
);
viewer_phase30_assert(
    !php_source_contains($privateSchema, 'viewer_collection_share_tokens'),
    'Private collection schema availability must not depend on share storage.',
);

// Exact Phase 3 route surface. All route ids are viewer_* so the existing master feature wrapper owns them.
$phase30Routes = [
    'viewer_collection_share_replace',
    'viewer_collection_share_revoke',
    'viewer_collection_share_exchange',
    'viewer_collection_shared',
];
foreach ($phase30Routes as $route) {
    viewer_phase30_assert(
        substr_count($dispatch, "'{$route}' =>") === 1,
        'Missing or duplicated Phase 3 route: ' . $route,
    );
    viewer_phase30_assert(
        str_starts_with($route, 'viewer_'),
        'Phase 3 route must remain under the viewer master feature namespace: '
            . $route,
    );
}
viewer_phase30_assert(
    preg_match(
        "/'viewer_accounts'\s*=>\s*\[.*?'route_prefixes'\s*=>\s*\['viewer_'\]/s",
        $featureFlags,
    ) === 1,
    'All Phase 3 viewer_* routes must be owned by canonical Viewer Accounts route-prefix metadata.',
);
viewer_phase30_assert(
    php_source_contains($featureFlags, "'viewer_accounts' =>")
        && php_source_contains($featureFlags, "'default_enabled' => false"),
    'Viewer Accounts master feature must remain default OFF.',
);
$disabledRouteDecision = viewer_phase30_function_source(
    $featureFlags,
    'feature_flag_disabled_route_decision',
);
$disabledRouteTransport = viewer_phase30_function_source(
    $dispatch,
    'cms_apply_feature_disabled_route_response',
);
viewer_phase30_assert(
    php_source_contains($disabledRouteDecision, 'if (!$isAdmin)')
        && php_source_contains($disabledRouteDecision, "'status' => 404"),
    'Anonymous Viewer Accounts routes must remain generic not-found while the master feature is OFF.',
);
viewer_phase30_assert(
    php_source_contains($disabledRouteTransport, 'http_response_code('),
    'Disabled feature status emission must remain at the HTTP dispatch boundary.',
);
viewer_phase30_assert(
    php_source_contains($routing, "'viewer_collection_share_exchange'")
        && php_source_contains($routing, "'viewer_collection_shared'"),
    'Clean exchange/shared routes must be parsed by the existing router.',
);
viewer_phase30_assert(
    php_source_contains($urlHelpers, "'viewer_collection_share_exchange'")
        && php_source_contains($urlHelpers, "'viewer_collection_shared'"),
    'Phase 3 URLs must be built through url_for clean-route support.',
);
viewer_phase30_assert(
    !php_source_contains($controller, 'localhost')
        && !php_source_contains($controller, 'Galerie/index.php'),
    'Phase 3 controller must not hard-code installation paths.',
);

// Owner mutation HTTP integrity.
foreach ([
    'cms_viewer_collection_share_replace',
    'cms_viewer_collection_share_revoke',
] as $functionName) {
    $source = viewer_phase30_function_source($controller, $functionName);
    viewer_phase30_assert(
        php_source_contains($source, 'viewer_collection_require_viewer()'),
        $functionName . ' must require current viewer authority.',
    );
    viewer_phase30_assert(
        php_source_contains($source, "request_method() !== 'POST'"),
        $functionName . ' must be POST-only.',
    );
    viewer_phase30_assert(
        php_source_contains($source, 'viewer_verify_csrf_or_render_error()'),
        $functionName . ' must use Viewer CSRF.',
    );
    viewer_phase30_assert(
        php_source_contains($source, 'viewer_collection_positive_id('),
        $functionName
            . ' must reject invalid/bounded collection ids through the canonical parser.',
    );
    viewer_phase30_assert(
        !php_source_contains($source, 'admin_csrf')
            && !php_source_contains($source, 'current_user('),
        $functionName
            . ' must not accept Admin identity/CSRF as owner authority.',
    );
}
$ownerSection = viewer_phase30_function_source(
    $controller,
    'render_viewer_collection_share_owner_section',
);
$ownerSectionView = viewer_phase30_function_source(
    $shareView,
    'view_render_viewer_collection_share_owner_section',
);
viewer_phase30_assert(
    php_source_contains($ownerSection, 'viewer_csrf_token()'),
    'Owner share controller must issue Viewer CSRF for the view model.',
);
viewer_phase30_assert(
    php_source_contains(
        $ownerSection,
        'viewer_collection_share_secret_flash_key($collectionId)',
    )
        && php_source_contains(
            $ownerSection,
            "'new_secret_url' => " . '$newSecretUrl',
        ),
    'New share secret must remain collection-scoped show-once controller state.',
);
viewer_phase30_assert(
    php_source_contains($ownerSectionView, 'readonly')
        && php_source_contains($ownerSectionView, "'new_secret_url'"),
    'Owner share view must render the one-time secret as readonly output.',
);
viewer_phase30_assert(
    php_source_contains($ownerSectionView, 'Replace this share link?')
        && php_source_contains($ownerSectionView, 'Revoke this share link?'),
    'Replace/revoke owner actions must use simple confirmations in the presentation layer.',
);

// Share create/replace transaction, ownership, stale-session, must-change-password, and rate-limit boundary.
$replace = viewer_phase30_function_source(
    $service,
    'viewer_collection_share_replace',
);
viewer_phase30_assert(
    php_source_contains(
        $replace,
        "viewer_rate_limit_consume('viewer_share_create_account'",
    ),
    'Create/replace must reuse the existing viewer_share_create_account limiter.',
);
viewer_phase30_assert(
    php_source_contains($rateLimits, "'viewer_share_create_account'"),
    'Existing share-create limiter policy must remain defined.',
);
viewer_phase30_assert(
    php_source_contains($replace, 'viewer_collection_model_transaction(')
        && php_source_contains($collectionModel, 'beginTransaction()')
        && php_source_contains($collectionModel, 'commit()')
        && php_source_contains($collectionModel, 'rollBack()'),
    'Create/replace must delegate to the collection model transaction boundary.',
);
viewer_phase30_assert(
    strpos($replace, 'viewer_collection_lock_mutation_account') < strpos(
        $replace,
        'viewer_collection_lock_owned',
    )
        && strpos($replace, 'viewer_collection_lock_owned') < strpos(
            $replace,
            'viewer_collection_share_model_active_ids_lock',
        ),
    'Create/replace lock order must be account -> collection -> share rows.',
);
viewer_phase30_assert(
    php_source_contains($replace, 'viewer_collection_share_model_active_ids_lock(')
        && php_source_contains(
            $shareModel,
            'WHERE viewer_collection_id = ? AND revoked_at IS NULL ORDER BY id ASC FOR UPDATE',
        ),
    'Create/replace must lock all unrevoked share rows in the model.',
);
viewer_phase30_assert(
    strpos($replace, 'viewer_collection_share_model_revoke_active(') < strpos(
        $replace,
        'viewer_collection_share_model_insert(',
    )
        && php_source_contains(
            $shareModel,
            'UPDATE viewer_collection_share_tokens SET revoked_at = ?',
        )
        && php_source_contains(
            $shareModel,
            'INSERT INTO viewer_collection_share_tokens',
        ),
    'Replacement must revoke previous unrevoked rows before creating new authority through the model.',
);
viewer_phase30_assert(
    php_source_contains($replace, 'security_opaque_token_generate(32)')
        && php_source_contains($replace, 'security_authority_token_hash($token)'),
    'Share token must use existing 32-byte opaque token and authority hash primitives.',
);
viewer_phase30_assert(
    php_source_contains(
        $shareModel,
        '(viewer_collection_id, created_by_viewer_account_id, token_hash, created_at, expires_at)',
    ),
    'Only token_hash, not plaintext token, may be persisted.',
);
viewer_phase30_assert(
    !preg_match(
        '/INSERT INTO viewer_collection_share_tokens[^;]*(?:\btoken\b)(?!_hash)/is',
        $shareModel,
    ),
    'Share INSERT must never persist a plaintext token column.',
);
viewer_phase30_assert(
    php_source_contains($replace, 'viewer_collection_share_lifetime_seconds()'),
    'Share creation must use the fixed Phase 3 lifetime.',
);
$accountLock = viewer_phase30_function_source(
    $collectionsService,
    'viewer_collection_lock_mutation_account',
);
viewer_phase30_assert(
    php_source_contains($accountLock, 'viewer_collection_model_account_lock(')
        && php_source_contains(
            $accountLock,
            'viewer_account_can_mutate_content($account)',
        )
        && php_source_contains(
            $accountLock,
            "['security_version'] ?? 0) !== \$expectedSecurityVersion",
        )
        && php_source_contains($collectionModel, 'must_change_password'),
    'Transaction account lock must revalidate mutable-account policy and security_version against the locked model row.',
);

// Revoke remains easy, owner-scoped, transactional, and does not touch collections/media/favourites.
$revoke = viewer_phase30_function_source(
    $service,
    'viewer_collection_share_revoke',
);
viewer_phase30_assert(
    !php_source_contains($revoke, 'viewer_rate_limit_consume'),
    'Revocation must not be rate-limited.',
);
viewer_phase30_assert(
    php_source_contains($revoke, 'viewer_collection_model_transaction(')
        && php_source_contains($revoke, 'viewer_collection_lock_mutation_account')
        && php_source_contains($revoke, 'viewer_collection_lock_owned')
        && php_source_contains(
            $revoke,
            'viewer_collection_share_model_active_ids_lock(',
        ),
    'Revocation must revalidate owner/account/share state transactionally.',
);
viewer_phase30_assert(
    php_source_contains($revoke, 'viewer_collection_share_model_revoke_active(')
        && php_source_contains(
            $shareModel,
            'UPDATE viewer_collection_share_tokens SET revoked_at = ?',
        ),
    'Revocation must mark share authority revoked through the model.',
);
viewer_phase30_assert(
    !preg_match(
        '/DELETE\s+FROM\s+(viewer_collections|viewer_collection_items|viewer_favourites|images|galleries)/i',
        $shareModel,
    ),
    'Revocation persistence must not delete collection state, favourites, or source media.',
);

// Raw token exchange is scanner-safe, strict before DB access, and establishes no identity/gallery authority.
$exchange = viewer_phase30_function_source(
    $service,
    'viewer_collection_share_exchange',
);
$syntaxValidator = viewer_phase30_function_source(
    $service,
    'viewer_collection_share_token_syntax_valid',
);
viewer_phase30_assert(
    php_source_contains($syntaxValidator, 'strlen($token) === 43')
        && php_source_contains($syntaxValidator, '[A-Za-z0-9_-]{43}'),
    'Raw token syntax must be strictly bounded to canonical 32-byte base64url encoding.',
);
viewer_phase30_assert(
    strpos(
        $exchange,
        'viewer_collection_share_token_syntax_valid($token)',
    ) < strpos($exchange, 'viewer_collection_shares_storage_available()')
        && strpos(
            $exchange,
            'viewer_collection_shares_storage_available()',
        ) < strpos($exchange, 'security_authority_token_hash($token)')
        && strpos($exchange, 'security_authority_token_hash($token)') < strpos(
            $exchange,
            'viewer_collection_share_model_candidate(',
        ),
    'Malformed tokens must be rejected before model lookup.',
);
viewer_phase30_assert(
    php_source_contains($exchange, 'viewer_collection_share_model_lock(')
        && php_source_contains($shareModel, 'token_hash = ?')
        && php_source_contains($shareModel, 'revoked_at')
        && php_source_contains($exchange, 'viewer_collection_share_expiry_active'),
    'Exchange must revalidate the exact durable share and its revoke/expiry state through the model.',
);
viewer_phase30_assert(
    php_source_contains($exchange, 'viewer_collection_model_account_lock(')
        && php_source_contains($exchange, 'viewer_account_can_authenticate($account)')
        && php_source_contains(
            $collectionModel,
            'FROM viewer_accounts WHERE id = ? LIMIT 1 FOR UPDATE',
        ),
    'Exchange must lock and reject missing/suspended/disabled owners.',
);
viewer_phase30_assert(
    php_source_contains($exchange, 'viewer_collection_model_owned_lock(')
        && php_source_contains(
            $collectionModel,
            'FROM viewer_collections WHERE id = ? AND viewer_account_id = ? LIMIT 1 FOR UPDATE',
        ),
    'Exchange must verify collection still exists under the share owner.',
);
viewer_phase30_assert(
    php_source_contains($exchange, 'viewer_identity_session_regenerate()')
        && php_source_contains($identityAdapter, 'session_regenerate_id(true)'),
    'Bearer capability exchange must rotate the PHP session id through the Core adapter.',
);
viewer_phase30_assert(
    php_source_contains($exchange, 'viewer_collection_share_session_grant_store('),
    'Exchange must mint only a narrow collection session grant.',
);
viewer_phase30_assert(
    php_source_contains($exchange, 'viewer_collection_share_model_touch_last_used(')
        && php_source_contains($exchange, 'operational telemetry')
        && php_source_contains($shareModel, 'last_used_at'),
    'last_used_at must remain best-effort operational metadata persisted by the model.',
);
foreach ([
    'viewer_session_establish',
    'viewer_user_id',
    "\$_SESSION['user_id']",
    'gallery_access_grant',
    'gallery_share',
    'session_destroy(',
] as $forbidden) {
    viewer_phase30_assert(
        !php_source_contains($exchange, $forbidden),
        'Token exchange must not establish broader authority or destroy unrelated session state: '
            . $forbidden,
    );
}
$exchangeController = viewer_phase30_function_source(
    $controller,
    'cms_viewer_collection_share_exchange',
);
viewer_phase30_assert(
    php_source_contains($exchangeController, "request_method() !== 'GET'"),
    'Raw bearer exchange must be GET.',
);
viewer_phase30_assert(
    php_source_contains($exchangeController, "url_for('viewer_collection_shared'")
        && !php_source_contains($exchangeController, "'token' =>"),
    'Successful exchange redirect target must be token-free.',
);
viewer_phase30_assert(
    !php_source_contains($exchange, 'viewer_collection_share_model_revoke_active('),
    'Scanner/human GET exchange must not consume or revoke the reusable link.',
);

// Strict secret-bearing and clean-page response headers.
$publicHeaders = viewer_phase30_function_source(
    $controller,
    'viewer_collection_share_public_headers',
);
viewer_phase30_assert(
    php_source_contains($publicHeaders, 'no-store')
        && php_source_contains($publicHeaders, 'no-referrer')
        && php_source_contains($publicHeaders, 'noindex, nofollow'),
    'Share exchange/shared pages must emit no-store, no-referrer, and noindex/nofollow headers.',
);
viewer_phase30_assert(
    php_source_contains(
        $exchangeController,
        'viewer_collection_share_public_headers()',
    ),
    'Raw exchange must emit strict secret-route headers before validation.',
);
$sharedController = viewer_phase30_function_source(
    $controller,
    'cms_viewer_collection_shared',
);
$sharedView = viewer_phase30_function_source(
    $shareView,
    'view_render_viewer_collection_shared',
);
viewer_phase30_assert(
    php_source_contains($sharedController, 'viewer_collection_share_public_headers()')
        && php_source_contains($sharedController, 'view_public_noindex_meta()')
        && php_source_contains(
            $httpView,
            '<meta name="robots" content="noindex,nofollow">',
        ),
    'Clean shared page must remain no-store/noindex defense in depth through the shared HTTP view.',
);
viewer_phase30_assert(
    !php_source_contains($exchangeController, 'render_header(')
        && !php_source_contains($exchangeController, '<script')
        && !php_source_contains($exchangeController, 'analytics'),
    'Raw token endpoint must not render content/third parties before redirect.',
);

// Session grants are isolated, token-free, bounded, deduplicated, and revalidated on every clean view.
viewer_phase30_assert(
    php_source_contains(
        $service,
        "const VIEWER_COLLECTION_SHARE_SESSION_NAMESPACE = 'viewer_collection_share_grants'",
    ),
    'Session share grant must use a dedicated namespace.',
);
viewer_phase30_assert(
    php_source_contains(
        $service,
        'const VIEWER_COLLECTION_SHARE_SESSION_MAX_GRANTS = 16',
    ),
    'Session grants must have a small hard cap.',
);
$prune = viewer_phase30_function_source(
    $service,
    'viewer_collection_share_session_grants_prune',
);
$store = viewer_phase30_function_source(
    $service,
    'viewer_collection_share_session_grant_store',
);
viewer_phase30_assert(
    php_source_contains(
        $prune,
        'array_slice($grants, -VIEWER_COLLECTION_SHARE_SESSION_MAX_GRANTS)',
    )
        && php_source_contains(
            $store,
            'array_slice($filtered, -VIEWER_COLLECTION_SHARE_SESSION_MAX_GRANTS)',
        ),
    'Attacker-controlled exchanges must not grow the PHP session without bound.',
);
viewer_phase30_assert(
    php_source_contains($store, "'share_id'")
        && php_source_contains($store, "'collection_id'")
        && php_source_contains($store, "'expires_at'")
        && !php_source_contains($store, "'token'"),
    'Long-lived collection share session grants must never store the raw bearer token.',
);
$authorize = viewer_phase30_function_source(
    $service,
    'viewer_collection_share_session_authorize',
);
viewer_phase30_assert(
    php_source_contains($authorize, 'viewer_collection_share_model_authorization_row(')
        && php_source_contains(
            $shareModel,
            'WHERE vcs.id = ? AND vcs.viewer_collection_id = ?',
        )
        && php_source_contains($shareModel, 'vcs.revoked_at')
        && php_source_contains($authorize, 'viewer_collection_share_expiry_active')
        && php_source_contains($authorize, 'viewer_account_can_authenticate($row)'),
    'Every clean shared view must revalidate durable share, expiry, collection owner, and active account state.',
);
viewer_phase30_assert(
    php_source_contains($authorize, 'viewer_collection_share_session_grant_remove('),
    'Invalid durable share state must remove the stale local grant reference.',
);
$sharedRead = viewer_phase30_function_source(
    $service,
    'viewer_collection_shared_read',
);
viewer_phase30_assert(
    strpos(
        $sharedRead,
        'viewer_collection_share_session_authorize($collectionId)',
    ) < strpos(
        $sharedRead,
        'viewer_collection_share_model_collection($collectionId)',
    ),
    'Collection metadata must not load before matching session-grant revalidation.',
);
viewer_phase30_assert(
    php_source_contains($sharedRead, 'viewer_collection_share_model_references(')
        && php_source_contains(
            $shareModel,
            'SELECT image_id, position, created_at FROM viewer_collection_items',
        )
        && !php_source_contains($shareModel, 'filename')
        && !php_source_contains($shareModel, 'relative_path'),
    'Shared read model must return references only, not source metadata or paths.',
);

// Live source ACL intersection is the existing no-Admin-bypass recipient policy.
viewer_phase30_assert(
    php_source_contains($sharedController, 'viewer_source_images_resolve_authorized('),
    'Shared page must resolve references through the canonical live source authorization helper.',
);
$sourceResolver = viewer_phase30_function_source(
    $contentFoundations,
    'viewer_source_images_resolve_authorized',
);
viewer_phase30_assert(
    php_source_contains(
        $sourceResolver,
        'visitor_can_access_gallery_without_admin_bypass($gallery)',
    )
        && php_source_contains(
            $sourceResolver,
            'visitor_can_access_nsfw_content_without_admin_bypass()',
        ),
    'Shared recipient rendering must explicitly exclude Admin gallery/NSFW bypass.',
);
viewer_phase30_assert(
    php_source_contains($sourceResolver, 'image_model_public_rows_by_ids(')
        && php_source_contains($imagesModel, 'AND visibility = ?')
        && php_source_contains($imagesModel, "['public']"),
    'Shared rendering must require current public image visibility before source authorization.',
);
viewer_phase30_assert(
    !php_source_contains($sourceResolver, 'current_user()'),
    'Canonical shared source resolver must not consult the Admin principal.',
);
viewer_phase30_assert(
    php_source_contains($sharedView, 'e((string) ($viewModel[\'title\'] ?? \'\'))'),
    'Malicious collection titles must be HTML-escaped by the recipient view.',
);
viewer_phase30_assert(
    !php_source_contains($sharedController, 'viewer email')
        && !php_source_contains($sharedController, "['email']")
        && !php_source_contains($sharedController, 'token_hash')
        && !php_source_contains($sharedController, 'relative_path')
        && !php_source_contains($sharedController, 'filename'),
    'Recipient controller must not expose owner identity, token hash, or hidden path/filename metadata.',
);
viewer_phase30_assert(
    php_source_contains($sharedController, '$hiddenCount')
        && php_source_contains($sharedView, 'some_unavailable'),
    'Denied items may only produce generic unavailability feedback prepared by the controller and rendered by the view.',
);
viewer_phase30_assert(
    !php_source_contains($sharedView, '<form')
        && !php_source_contains($sharedView, 'viewer_favourite')
        && !php_source_contains(
            $sharedView,
            'render_viewer_collection_add_control_html',
        ),
    'Shared collection view must remain read-only and must not expose owner/favourite mutation controls.',
);
viewer_phase30_assert(
    !php_source_contains($publicMedia, 'viewer_collection_share')
        && !php_source_contains($publicMedia, 'viewer_collection_share_grants'),
    'Direct media routes must not treat collection-share authority as source-media authorization.',
);
viewer_phase30_assert(
    !php_source_contains($galleryAccess, 'viewer_collection_share'),
    'Existing gallery access policy must not accept collection-share authority.',
);

// Lifecycle invariants: suspension revokes, restore never resurrects, sign-out-all preserves shares, deletion is scoped.
$transition = viewer_phase30_function_source(
    $accountsService,
    'viewer_account_transition_status',
);
viewer_phase30_assert(
    php_source_contains(
        $transition,
        'viewer_account_model_revoke_transition_authority(',
    )
        && php_source_contains(
            $accountModel,
            'UPDATE viewer_collection_share_tokens SET revoked_at = ?',
        ),
    'Suspension/disable transition must revoke collection-share capabilities.',
);
viewer_phase30_assert(
    !preg_match(
        '/UPDATE viewer_collection_share_tokens SET revoked_at\s*=\s*NULL/i',
        $transition . "\n" . $accountModel,
    ),
    'Restoration must never clear share revoked_at.',
);
$logoutAll = viewer_phase30_function_source(
    $accountsService,
    'viewer_session_revoke_all',
);
viewer_phase30_assert(
    !php_source_contains($logoutAll, 'viewer_collection_share_tokens'),
    'Sign out everywhere must not revoke active collection shares.',
);
$accountDelete = viewer_phase30_function_source(
    $lifecycleService,
    'viewer_account_delete',
);
viewer_phase30_assert(
    php_source_contains(
        $accountDelete,
        'viewer_lifecycle_model_revoke_created_shares(',
    )
        && php_source_contains(
            $accountDelete,
            'viewer_lifecycle_model_account_delete(',
        )
        && php_source_contains(
            $lifecycleModel,
            'UPDATE viewer_collection_share_tokens SET revoked_at = ?',
        )
        && php_source_contains($lifecycleModel, 'DELETE FROM viewer_accounts'),
    'Viewer account deletion must invalidate shares then use existing account/FK cleanup through the lifecycle model.',
);
$adminDelete = viewer_phase30_function_source(
    $adminAccountsService,
    'viewer_admin_account_delete',
);
viewer_phase30_assert(
    php_source_contains($adminDelete, 'viewer_account_model_admin_delete(')
        && php_source_contains(
            $accountModel,
            'UPDATE viewer_collection_share_tokens SET revoked_at = ?',
        )
        && php_source_contains($accountModel, 'DELETE FROM viewer_accounts'),
    'Admin viewer deletion must invalidate shares then use existing account/FK cleanup.',
);
viewer_phase30_assert(
    php_source_contains($migration, 'viewer_collection_items_collection_foreign')
        && php_source_contains($migration, 'ON DELETE CASCADE')
        && php_source_contains(
            $migration,
            'viewer_collection_share_collection_foreign',
        ),
    'Collection deletion must cascade item/share references through existing FKs.',
);
viewer_phase30_assert(
    !preg_match(
        '/FOREIGN KEY \(viewer_collection_id\)[^\n]*REFERENCES images/i',
        $migration,
    ),
    'Collection share deletion must never cascade into source images.',
);

// Product scope remains narrow and unlisted.
foreach ([
    'viewer_profile',
    'viewer_public_collection_index',
    'viewer_shared_with_me',
    'viewer_signup',
    'viewer_upload',
    'viewer_comment',
    'viewer_totp',
    'viewer_oidc',
    'viewer_passkey',
    'viewer_impersonate',
] as $forbiddenRoute) {
    viewer_phase30_assert(
        !php_source_contains($dispatch, "'{$forbiddenRoute}' =>"),
        'Out-of-scope route must not be introduced: ' . $forbiddenRoute,
    );
}
foreach (['sitemap', 'public_search', 'Smart Gallery'] as $discoverySurface) {
    viewer_phase30_assert(
        !php_source_contains($controller, $discoverySurface),
        'Phase 3 controller must not add public discovery integration: '
            . $discoverySurface,
    );
}

// Pure helper behavior: 256-bit tokens, distinct values, fixed 30 days, strict syntax, and bounded token-free grants.
require_once $root . '/app/services/security_tokens.php';
require_once $root . '/app/bootstrap/viewer_identity_context.php';
require_once $root . '/' . $servicePath;
$tokenA = \Gallery\Services\security_opaque_token_generate(32);
$tokenB = \Gallery\Services\security_opaque_token_generate(32);
viewer_phase30_assert(
    strlen($tokenA) === 43 && strlen($tokenB) === 43 && $tokenA !== $tokenB,
    '32-byte share tokens must be canonical 43-char base64url values and differ across generations.',
);
viewer_phase30_assert(
    \Gallery\Services\viewer_collection_share_token_syntax_valid($tokenA),
    'Generated token must pass strict collection-share syntax validation.',
);
viewer_phase30_assert(
    !\Gallery\Services\viewer_collection_share_token_syntax_valid('short')
        && !\Gallery\Services\viewer_collection_share_token_syntax_valid(str_repeat(
            'a',
            44,
        )),
    'Malformed/wrong-length share token must fail before lookup.',
);
viewer_phase30_assert(
    strlen(\Gallery\Services\security_authority_token_hash($tokenA)) === 64,
    'Authority hash must be SHA-256 hex length.',
);
viewer_phase30_assert(
    \Gallery\Services\viewer_collection_share_lifetime_seconds()
        === (30 * 86400),
    'Phase 3.0 share lifetime must be exactly 30 days.',
);
$_SESSION = [];
$future = date('Y-m-d H:i:s', time() + 86400);
for ($i = 1; $i <= 25; $i++) {
    viewer_phase30_assert(
        \Gallery\Services\viewer_collection_share_session_grant_store(
            $i,
            1000 + $i,
            $future,
        ),
        'Valid narrow grant must store.',
    );
}
$grants =
    $_SESSION[\Gallery\Services\viewer_collection_share_session_namespace_key()]
    ?? null;
viewer_phase30_assert(
    is_array($grants) && count($grants) === 16,
    'Session share-grant namespace must enforce the hard 16-grant cap.',
);
foreach ($grants as $grant) {
    viewer_phase30_assert(
        array_keys($grant) === [
            'share_id',
            'collection_id',
            'expires_at',
            'granted_at',
        ],
        'Session share grant must contain only narrow identifiers/expiry metadata.',
    );
    viewer_phase30_assert(
        !array_key_exists('token', $grant)
            && !array_key_exists('viewer_account_id', $grant)
            && !array_key_exists('user_id', $grant),
        'Session share grant must contain no bearer secret or principal identity.',
    );
}

// Maintained language catalogs must expose the complete new visible string set with key parity.
$requiredTranslationKeys = [
    'viewer.collection_share.title',
    'viewer.collection_share.unavailable',
    'viewer.collection_share.created',
    'viewer.collection_share.shown_once',
    'viewer.collection_share.help',
    'viewer.collection_share.create',
    'viewer.collection_share.active',
    'viewer.collection_share.expires_at',
    'viewer.collection_share.replace',
    'viewer.collection_share.revoke',
    'viewer.collection_share.shared_label',
    'viewer.collection_share.some_unavailable',
];
$languageKeys = null;
foreach (['en', 'cs', 'de', 'sv'] as $language) {
    $catalog = json_decode(
        (string) file_get_contents($root . '/app/lang/' . $language . '.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    foreach ($requiredTranslationKeys as $key) {
        viewer_phase30_assert(
            isset($catalog[$key]) && trim((string) $catalog[$key]) !== '',
            'Missing Phase 3 translation ' . $key . ' in ' . $language . '.',
        );
    }
    $keys = array_keys($catalog);
    if ($languageKeys === null) {
        $languageKeys = $keys;
    } else {
        viewer_phase30_assert(
            $keys === $languageKeys,
            'Selectable language keys must remain aligned: ' . $language,
        );
    }
}

fwrite(
    STDOUT,
    "Viewer collection sharing Phase 3.0 regression checks passed\n",
);
