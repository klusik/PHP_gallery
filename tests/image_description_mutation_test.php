<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/image_description_mutation_test.php
 * Module Type: Functional Regression Test
 * Purpose: Protect exact-description editing and source-scoped persistence.
 * Responsibilities:
 *   - Exercise SQLite compare-and-set, stale-write refusal, and retry behavior
 *   - Protect canonical NULL/empty, Unicode, multiline, and unrelated-field data
 *   - Keep the authenticated route's CSRF and stable-source guards explicit
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Return the isolated SQLite connection used by this regression.
     * @return \PDO Disposable in-memory database, never installation storage.
     */
    function db(): \PDO
    {
        return $GLOBALS['image_description_fixture_database'];
    }

    /**
     * Return an increasing valid SQL timestamp for independent writes.
     * @return string SQL timestamp with fixture-only second progression.
     */
    function now_sql(): string
    {
        $GLOBALS['image_description_fixture_clock']++;
        return gmdate('Y-m-d H:i:s', 1800000000 + $GLOBALS['image_description_fixture_clock']);
    }

    /**
     * Require explicit test-owned administrator authority.
     * @return void Returns only for the authorized request fixture.
     */
    function require_admin(): void
    {
        if (empty($GLOBALS['image_description_fixture_admin'])) {
            throw new \RuntimeException('Fixture administrator authorization refused.');
        }
    }

    /**
     * Reject every request without the fixture's exact CSRF token.
     * @return void Returns only for the valid mutation token.
     */
    function verify_csrf(): void
    {
        if ((string) ($_POST['csrf_token'] ?? '') !== 'fixture-valid-csrf') {
            throw new \RuntimeException('Fixture CSRF verification refused.');
        }
    }

    /** Return the method captured for the isolated route call.
     * @return string The fixture request method.
     */
    function request_method(): string
    {
        return (string) ($GLOBALS['image_description_fixture_method'] ?? 'POST');
    }

}

namespace Gallery\Services {
    /**
     * Mirror the pure production revision token for the isolated fixture.
     * @param array{id:int|string,description?:string|null} $image Source row.
     * @return string Stable image-scoped description token.
     */
    function image_description_revision(array $image): string
    {
        return \Gallery\Models\image_model_description_revision($image);
    }

    /**
     * Fetch an image through the production model for the service seam.
     * @param int $id Stable image identifier.
     * @param bool $fresh Bypass ignored fixture caching flag.
     * @return array<string,mixed>|null Current persisted row.
     */
    function find_image(int $id, bool $fresh = false): ?array
    {
        return \Gallery\Models\image_model_find_by_id($id);
    }

    /**
     * Record source membership scopes selected by the real mutation service.
     * @param array<int,int> $galleryIds Physical source gallery IDs.
     * @param array<int,int> $smartIds Smart Gallery IDs.
     * @return void Records scoped membership publication requests.
     */
    function gallery_visit_content_update(array $galleryIds, array $smartIds = []): void
    {
        $GLOBALS['image_description_fixture_visits'][] = [$galleryIds, $smartIds];
    }

    /** Return deterministic localization projection for route response testing.
     * @param string $entityType Entity architecture identifier.
     * @param array<string,mixed> $entity Persisted image row.
     * @param ?string $language Optional locale ignored by this source-only fixture.
     * @return array<string,mixed> The unchanged canonical source presentation.
     */
    function content_localize_entity(
        string $entityType,
        array $entity,
        ?string $language = null,
    ): array {
        return $entity;
    }

    /** Return the exact fixture-authored status text.
     * @param string $key Translation identifier.
     * @param string $fallback Safe fallback message.
     * @param array<string,int|string> $params Optional interpolation values.
     * @return string Prepared fallback message.
     */
    function t(string $key, string $fallback = '', array $params = []): string
    {
        return $fallback;
    }

    /** Return the fixture-selected localization feature state.
     * @return bool Whether localization controls are present in this fixture.
     */
    function content_localization_enabled(): bool
    {
        return (bool) ($GLOBALS['image_description_fixture_localization_enabled'] ?? false);
    }

    /** Normalize the fixture's supported language values.
     * @param scalar|array<array-key,mixed>|object{}|resource|null $language Candidate form value cast to a locale string, or null when unspecified.
     * @return ?string Canonical lower-case locale or null for empty input.
     */
    function content_language_normalize(mixed $language): ?string
    {
        $language = strtolower(trim((string) ($language ?? '')));
        return $language === '' ? null : $language;
    }

    /** Return the fixture's persisted translation rows.
     * @param string $entityType Localized entity type.
     * @param array<int,int> $entityIds Owner identities.
     * @param ?string $language Optional locale filter.
     * @return array<int,array<string,array<string,mixed>>> Rows grouped by owner and locale.
     */
    function content_translation_rows(
        string $entityType,
        array $entityIds,
        ?string $language = null,
    ): array {
        return $GLOBALS['image_description_fixture_translations'] ?? [];
    }

    /** Return the single locale supported by this compact form fixture.
     * @return list<string> Supported locale identifiers.
     */
    function content_supported_languages(): array
    {
        return ['en'];
    }

    /** Return the fixture's current tag editor text.
     * @param string $type Assignment owner.
     * @param int $id Stable image identifier.
     * @return string Current comma-separated tag names.
     */
    function tag_names_for_entity(string $type, int $id): string
    {
        return (string) ($GLOBALS['image_description_fixture_tags'] ?? '');
    }

    /** Return a fixed disabled Smart Gallery capability for the form classifier fixture.
     * @param string $capability Capability identity.
     * @return bool False because this fixture has no optional settings widgets.
     */
    function feature_capability_effective_enabled(string $capability): bool
    {
        return false;
    }

    /** Expose the image thumbnail slider widgets for classifier scenarios.
     * @return bool True so both the unchanged Auto sentinel and moved bound are checked.
     */
    function thumbnail_bounds_schema_ready(): bool
    {
        return true;
    }

    /**
     * Return the exact supported widths used by the slider fixture.
     * @return list<int> Widths including the Auto sentinel.
     */
    function thumbnail_bound_slider_values(): array
    {
        return [0, 400, 800, 1200, 1600];
    }

    /**
     * Map a stored width to its form value.
     * @param scalar|array<array-key,mixed>|object{}|resource|null $value Stored width value cast to integer, or null for Auto.
     * @return int Supported fixture width, or zero for Auto.
     */
    function thumbnail_bound_form_value(mixed $value): int
    {
        return (int) ($value ?? 0);
    }

    /**
     * Normalize a submitted image thumbnail pair using the real Auto rules.
     * @param string $prefix Submitted pair prefix.
     * @param array<array-key,mixed> $input Submitted form values.
     * @return array{?int,?int} Parsed fixture bounds.
     */
    function thumbnail_bound_pair_from_post(string $prefix, array $input): array
    {
        $min = (int) ($input[$prefix . '_min_size'] ?? 0);
        $max = (int) ($input[$prefix . '_max_size'] ?? 0);
        return [$min > 0 ? $min : null, $max > 0 ? $max : null];
    }
}

namespace {
    require_once dirname(__DIR__) . '/app/models/images.php';
    require_once dirname(__DIR__) . '/app/services/image_editor_mutations.php';
    require_once dirname(__DIR__) . '/app/services/gallery_lightbox_mode.php';
    require_once dirname(__DIR__) . '/app/helpers_mutation.php';
    require_once dirname(__DIR__) . '/app/controllers/admin_galleries_edit_actions.php';
    require_once dirname(__DIR__) . '/app/controllers/admin_public_inline.php';

    /**
     * Assert one mutation invariant with a bounded fixture-authored message.
     * @param bool $condition Actual production behavior.
     * @param string $message Expected postcondition description.
     * @return void Throws on regression.
     */
    function image_description_assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    /**
     * Invoke the real Admin image route with one isolated POST.
     * @param array<string,mixed> $post Exact submitted form fields.
     * @return array{status:int,body:string} Captured HTTP status and JSON bytes.
     */
    function image_description_route_post(array $post): array
    {
        $_GET = [];
        $_POST = $post;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        http_response_code(200);
        ob_start();
        \Gallery\Controllers\cms_admin_edit_image();
        $body = (string) ob_get_clean();
        return ['status' => http_response_code(), 'body' => $body];
    }

    /**
     * Type: int. Units: fixture rows. Scope: one isolated image mutation database.
     * Consumers: image_description_mutation_test assertions. Rationale: two rows
     * provide one authorized identity and one cross-source negative control.
     */
    const IMAGE_DESCRIPTION_FIXTURE_ROW_COUNT = 2;

    /**
     * Type: int. Units: UTF-8 bytes. Scope: image description storage boundary.
     * Consumers: invalid-value regression case. Rationale: one byte above the
     * MySQL TEXT maximum must be refused before the isolated SQLite write.
     */
    const IMAGE_DESCRIPTION_TEST_TEXT_MAX_BYTES = 65535;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $GLOBALS['image_description_fixture_database'] = $pdo;
    $GLOBALS['image_description_fixture_clock'] = 0;
    $GLOBALS['image_description_fixture_visits'] = [];
    $pdo->exec(
        'CREATE TABLE images (id INTEGER PRIMARY KEY, gallery_id INTEGER NOT NULL, '
            . 'title TEXT, description TEXT COLLATE NOCASE, description_overlay_json TEXT, '
            . 'visibility TEXT, sort_order INTEGER, editorial_rating INTEGER, '
            . 'nsfw_enabled INTEGER, thumbnail_min_size INTEGER, '
            . 'thumbnail_max_size INTEGER, updated_at TEXT)',
    );
    $insert = $pdo->prepare(
        'INSERT INTO images VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    );
    $insert->execute([
        41,
        7,
        'Original title',
        null,
        '{"version":1,"fields":{"font_size":24}}',
        'public',
        3,
        null,
        0,
        null,
        null,
        '2026-01-01 00:00:00',
    ]);
    $insert->execute([
        42,
        8,
        'Other source',
        'Separate caption',
        null,
        'public',
        4,
        null,
        0,
        null,
        null,
        '2026-01-01 00:00:00',
    ]);
    image_description_assert(
        IMAGE_DESCRIPTION_FIXTURE_ROW_COUNT === (int) $pdo->query(
            'SELECT COUNT(*) FROM images',
        )->fetchColumn(),
        'The disposable SQL fixture must contain only the two named identities.',
    );

    $image = \Gallery\Models\image_model_find_by_id(41);
    $other = \Gallery\Models\image_model_find_by_id(42);
    image_description_assert(is_array($image) && is_array($other), 'Both fixture photos must load.');
    image_description_assert(
        \Gallery\Services\image_description_revision($image)
            === \Gallery\Services\image_description_revision([
                'id' => 41,
                'description' => '',
            ]),
        'SQL NULL and empty source text must share the public caption revision.',
    );
    image_description_assert(
        \Gallery\Services\image_description_revision($image)
            !== \Gallery\Services\image_description_revision($other),
        'The opaque revision must be bound to the exact physical image ID.',
    );

    $initialRevision = \Gallery\Services\image_description_revision($image);
    $emptyNoop = \Gallery\Services\image_editor_update_description(
        41,
        7,
        $initialRevision,
        '',
    );
    image_description_assert(
        $emptyNoop['description'] === null
            && $emptyNoop['updated_at'] === $image['updated_at']
            && $GLOBALS['image_description_fixture_visits'] === [],
        'An empty editor value against SQL NULL is a semantic no-op with no timestamp or membership write.',
    );
    $multiline = "Žluťoučký kůň\n第二行 — café";
    $saved = \Gallery\Services\image_editor_update_description(
        41,
        7,
        $initialRevision,
        $multiline,
    );
    $persisted = \Gallery\Models\image_model_find_by_id(41);
    image_description_assert(
        $saved['description'] === $multiline
            && $persisted['description'] === $multiline,
        'Unicode and multiline text must persist byte-for-byte, including the newline.',
    );
    image_description_assert(
        $persisted['title'] === 'Original title'
            && $persisted['description_overlay_json'] === '{"version":1,"fields":{"font_size":24}}',
        'Description-only persistence must leave title and overlay configuration untouched.',
    );
    image_description_assert(
        count($GLOBALS['image_description_fixture_visits']) === 1
            && $GLOBALS['image_description_fixture_visits'][0][0] === [7],
        'A changed source caption must request scoped physical and Smart membership recovery.',
    );

    $retry = \Gallery\Services\image_editor_update_description(
        41,
        7,
        $initialRevision,
        $multiline,
    );
    image_description_assert(
        $retry['description'] === $multiline
            && count($GLOBALS['image_description_fixture_visits']) === 2,
        'A repeated stale-token request for its already-saved exact value is idempotent and recovers membership publication.',
    );

    $latestRevision = \Gallery\Services\image_description_revision($retry);
    \Gallery\Services\image_editor_update_description(
        41,
        7,
        $latestRevision,
        'Case-sensitive caption',
    );
    $caseRow = \Gallery\Models\image_model_find_by_id(41);
    image_description_assert(
        !\Gallery\Models\image_model_update_fields_guarded_by_description(
            41,
            7,
            ['description' => 'rejected stale text'],
            'case-sensitive Caption',
            '2026-01-01 00:00:01',
        )
            && $caseRow['description'] === 'Case-sensitive caption',
        'The SQLite NOCASE column must not make compare-and-set accept a differently cased stale source.',
    );
    image_description_assert(
        !\Gallery\Models\image_model_update_fields_guarded_by_description(
            41,
            8,
            ['description' => 'wrong source'],
            'Case-sensitive caption',
            '2026-01-01 00:00:02',
        ),
        'The conditional writer must reject a mismatched physical source gallery.',
    );

    $fullRevision = \Gallery\Services\image_description_revision($caseRow);
    image_description_assert(
        \Gallery\Models\image_model_update_fields_guarded_by_description(
            41,
            7,
            ['title' => 'Changed title', 'description' => 'Full form caption'],
            $caseRow['description'],
            '2026-01-01 00:00:03',
        ),
        'The full editor must update its submitted fields under the same exact description guard.',
    );
    $fullSaved = \Gallery\Models\image_model_find_by_id(41);
    image_description_assert(
        $fullSaved['title'] === 'Changed title'
            && $fullSaved['description'] === 'Full form caption'
            && $fullSaved['description_overlay_json'] === '{"version":1,"fields":{"font_size":24}}',
        'A guarded full form may update its requested fields while preserving untouched overlay settings.',
    );
    $clearRevision = \Gallery\Services\image_description_revision($fullSaved);
    $cleared = \Gallery\Services\image_editor_update_description(
        41,
        7,
        $clearRevision,
        '',
    );
    image_description_assert(
        $cleared['description'] === ''
            && \Gallery\Services\image_description_revision($cleared)
                !== $clearRevision
            && $cleared['description_overlay_json'] === '{"version":1,"fields":{"font_size":24}}',
        'Clearing a nonempty caption must persist canonical empty text, change its token and preserve overlay settings.',
    );
    $invalidBaseline = \Gallery\Models\image_model_find_by_id(41);
    foreach ([
        "\xFF",
        str_repeat('x', IMAGE_DESCRIPTION_TEST_TEXT_MAX_BYTES + 1),
    ] as $invalidDescription) {
        try {
            \Gallery\Services\image_editor_update_description(
                41,
                7,
                \Gallery\Services\image_description_revision($invalidBaseline),
                $invalidDescription,
            );
            throw new \RuntimeException('An invalid image description was accepted.');
        } catch (\InvalidArgumentException | \LengthException) {
            $afterInvalid = \Gallery\Models\image_model_find_by_id(41);
            image_description_assert(
                $afterInvalid['description'] === $invalidBaseline['description']
                    && $afterInvalid['updated_at'] === $invalidBaseline['updated_at'],
                'Invalid UTF-8 and a value beyond the named TEXT byte ceiling must not mutate the photo.',
            );
        }
    }
    try {
        \Gallery\Services\image_editor_update_fields_guarded(
            41,
            7,
            ['title' => 'Stale title', 'description' => 'Stale description'],
            $fullRevision,
        );
        throw new \RuntimeException('A stale full-form description revision was accepted.');
    } catch (\Gallery\Services\ImageEditorDescriptionConflict $conflict) {
        image_description_assert(
            is_array($conflict->image)
                && $conflict->image['title'] === 'Changed title'
                && $conflict->image['description'] === '',
            'Full-form conflicts must expose the authoritative current row to the authorized controller.',
        );
    }

    $controller = file_get_contents(
        dirname(__DIR__) . '/app/controllers/admin_public_inline.php',
    );
    image_description_assert(
        is_string($controller)
            && str_contains($controller, 'function cms_admin_edit_image(): void')
            && str_contains($controller, 'require_admin();')
            && str_contains($controller, 'verify_csrf();')
            && str_contains($controller, "\$_POST['source_gallery_id']")
            && str_contains($controller, "\$_POST['description_revision']")
            && str_contains($controller, "\$_POST['image_id']"),
        'The existing Admin editor route must retain admin authorization, CSRF, revision and source/image identity checks.',
    );
    $descriptionAction = strpos($controller, "if (\$action === 'description_only')");
    $imageMutationService = file_get_contents(
        dirname(__DIR__) . '/app/services/image_editor_mutations.php',
    );
    $descriptionMutationStart = is_string($imageMutationService)
        ? strpos($imageMutationService, 'function image_editor_update_description(')
        : false;
    $fullMutationStart = is_string($imageMutationService)
        ? strpos($imageMutationService, 'function image_editor_update_fields_guarded(')
        : false;
    image_description_assert(
        $descriptionAction !== false
            && $descriptionMutationStart !== false
            && $fullMutationStart !== false
            && !str_contains(
                substr(
                    $imageMutationService,
                    $descriptionMutationStart,
                    $fullMutationStart - $descriptionMutationStart,
                ),
                'regenerate_public_paths',
            )
            && str_contains($controller, 'image_editor_update_fields_guarded('),
        'The narrow path must avoid public path regeneration and the full form must use the optimistic source guard.',
    );

    $classifierImage = [
        'id' => 51,
        'gallery_id' => 7,
        'title' => 'Original title',
        'description' => 'Previous caption',
        'visibility' => 'public',
        'sort_order' => 3,
        'thumbnail_min_size' => null,
        'thumbnail_max_size' => null,
        'description_overlay_json' => null,
        'content_language' => 'en',
    ];
    $GLOBALS['image_description_fixture_localization_enabled'] = false;
    $GLOBALS['image_description_fixture_tags'] = '';
    $_POST = [
        'title' => 'Original title',
        'description' => 'New caption',
        'visibility' => 'public',
        'sort_order' => '3',
        'tags' => '',
        'image_thumbnail_min_size' => '0',
        'image_thumbnail_max_size' => '1600',
    ];
    image_description_assert(
        \Gallery\Controllers\admin_image_post_is_description_only(
            $classifierImage,
        ),
        'The unchanged rendered Auto max slider value must classify as description-only despite persisted NULL.',
    );
    $_POST['image_thumbnail_max_size'] = '1200';
    image_description_assert(
        !\Gallery\Controllers\admin_image_post_is_description_only(
            $classifierImage,
        ),
        'A genuinely moved image thumbnail bound must force the full editor persistence path.',
    );
    $_POST['image_thumbnail_max_size'] = '1600';
    $GLOBALS['image_description_fixture_localization_enabled'] = true;
    $_POST['content_language'] = 'en';
    $_POST['translations'] = ['en' => ['title' => '', 'description' => '']];
    $GLOBALS['image_description_fixture_translations'] = [];
    image_description_assert(
        \Gallery\Controllers\admin_image_post_is_description_only(
            $classifierImage,
        ),
        'Semantically unchanged translation controls must not defeat the description-only optimization.',
    );
    $_POST['translations']['en']['description'] = 'Localized edit';
    image_description_assert(
        !\Gallery\Controllers\admin_image_post_is_description_only(
            $classifierImage,
        ),
        'A changed localization must use the full editor persistence path.',
    );
    $GLOBALS['image_description_fixture_localization_enabled'] = false;
    $overlayDefaults = \Gallery\Services\description_overlay_defaults();
    unset($overlayDefaults['version']);
    foreach ($overlayDefaults as &$overlayValue) {
        $overlayValue = null;
    }
    unset($overlayValue);
    $_POST['description_overlay_overrides'] = [
        'version' => \Gallery\Services\DESCRIPTION_OVERLAY_VERSION,
        'fields' => $overlayDefaults,
    ];
    image_description_assert(
        \Gallery\Controllers\admin_image_post_is_description_only(
            $classifierImage,
        ),
        'An all-null inherited overlay form must match an absent sparse overlay document.',
    );
    $_POST['description_overlay_overrides'] = [
        'version' => \Gallery\Services\DESCRIPTION_OVERLAY_VERSION,
        'fields' => ['lightbox' => false],
    ];
    image_description_assert(
        !\Gallery\Controllers\admin_image_post_is_description_only(
            $classifierImage,
        ),
        'An explicit false overlay override must remain a full editor change against an absent sparse document.',
    );

    $currentRouteImage = \Gallery\Models\image_model_find_by_id(41);
    $validRouteFields = [
        'ajax' => '1',
        'action' => 'description_only',
        'image_id' => '41',
        'source_gallery_id' => '7',
        'description_revision' => \Gallery\Services\image_description_revision($currentRouteImage),
        'description' => 'Authorized route caption',
        'csrf_token' => 'fixture-valid-csrf',
    ];
    $GLOBALS['image_description_fixture_admin'] = false;
    try {
        image_description_route_post($validRouteFields);
        throw new \RuntimeException('An unauthorized image description request was accepted.');
    } catch (\RuntimeException $authorizationFailure) {
        image_description_assert(
            $authorizationFailure->getMessage() === 'Fixture administrator authorization refused.'
                && \Gallery\Models\image_model_find_by_id(41)['description']
                    === $currentRouteImage['description'],
            'The real Admin route must reject a missing authorization before mutating the photo.',
        );
    }
    $GLOBALS['image_description_fixture_admin'] = true;
    $invalidCsrfFields = $validRouteFields;
    $invalidCsrfFields['csrf_token'] = 'fixture-invalid-csrf';
    try {
        image_description_route_post($invalidCsrfFields);
        throw new \RuntimeException('An invalid image description CSRF token was accepted.');
    } catch (\RuntimeException $csrfFailure) {
        image_description_assert(
            $csrfFailure->getMessage() === 'Fixture CSRF verification refused.'
                && \Gallery\Models\image_model_find_by_id(41)['description']
                    === $currentRouteImage['description'],
            'The real Admin route must reject invalid CSRF before mutating the photo.',
        );
    }
    $invalidTokenFields = $validRouteFields;
    $invalidTokenFields['description_revision'] = 'invalid';
    $invalidTokenResponse = image_description_route_post($invalidTokenFields);
    image_description_assert(
        $invalidTokenResponse['status'] === 422
            && (json_decode($invalidTokenResponse['body'], true)['ok'] ?? true) === false
            && \Gallery\Models\image_model_find_by_id(41)['description']
                === $currentRouteImage['description'],
        'Malformed description revision tokens must receive a negative response with no persisted change.',
    );
    $authorizedResponse = image_description_route_post($validRouteFields);
    $authorizedPayload = json_decode($authorizedResponse['body'], true);
    image_description_assert(
        $authorizedResponse['status'] === 200
            && is_array($authorizedPayload)
            && ($authorizedPayload['ok'] ?? false) === true
            && ($authorizedPayload['image']['id'] ?? 0) === 41
            && ($authorizedPayload['image']['gallery_id'] ?? 0) === 7
            && ($authorizedPayload['image']['source_description'] ?? '')
                === 'Authorized route caption'
            && !array_key_exists('image_description', $authorizedPayload)
            && !array_key_exists('display_description', $authorizedPayload['image'])
            && (\Gallery\Models\image_model_find_by_id(41)['description'] ?? null)
                === 'Authorized route caption',
        'An authorized, CSRF-valid route must update only its exact physical photo and return canonical source text.',
    );

    echo "image_description_mutation_test: PASS\n";
}
