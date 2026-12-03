<?php

/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Verify bounded gallery download manifest construction.
 * Responsibilities:
 *   - Check authorized entry metadata and manifest limits on synthetic data.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/gallery_download_manifest_test.php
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

namespace Gallery\Tests {
    /**
     * Provide deterministic gallery and image query rows to the manifest model.
     *
     * Query matching is limited to the two SELECT shapes used by this fixture.
     */
    final class FakeStatement
    {
        private string $sql;
        private array $params = [];

        /** Test double for __construct().
         *
         * @param string $sql Prepared SELECT statement inspected by fetchAll().
         * @return void Store the query shape for later fixture execution.
         */
        public function __construct(string $sql)
        {
            $this->sql = $sql;
        }

        /** Test double for execute().
         *
         * @param list<int|string|null> $params Bound values in query placeholder order.
         * @return bool True because the in-memory statement executes synchronously.
         */
        public function execute(array $params = []): bool
        {
            $this->params = $params;
            return true;
        }

        /**
         * Return gallery rows or public image rows for the prepared query.
         *
         * @return list<array{id:int,folder_path:string,title:string,allowed:bool}|array{id:int,gallery_id:int,visibility:string,sort_order:int,filename:string,relative_path:string,_path:string}> Ordered rows matching the query's gallery or image result shape.
         */
        public function fetchAll(): array
        {
            if (str_contains($this->sql, 'FROM galleries WHERE folder_path')) {
                $folder = (string) ($this->params[0] ?? '');
                $prefix = rtrim((string) ($this->params[1] ?? ''), '%');
                $rows = array_values(array_filter($GLOBALS['gallery_download_test_galleries'], static function (array $row) use (
                    $folder,
                    $prefix,
                ): bool {
                    return $row['folder_path'] === $folder
                        || str_starts_with($row['folder_path'], $prefix);
                }));
                usort(
                    $rows,
                    static fn(array $a, array $b): int => (
                        [
                            strlen($a['folder_path']),
                            $a['folder_path'],
                            $a['id'],
                        ] <=> [
                            strlen($b['folder_path']),
                            $b['folder_path'],
                            $b['id'],
                        ]
                    ),
                );
                return $rows;
            }
            if (str_contains($this->sql, 'FROM images WHERE gallery_id IN')) {
                $ids = array_map('intval', $this->params);
                $rows = array_values(array_filter(
                    $GLOBALS['gallery_download_test_images'],
                    static fn(array $row): bool => (
                        in_array((int) $row['gallery_id'], $ids, true)
                        && $row['visibility'] === 'public'
                    ),
                ));
                usort(
                    $rows,
                    static fn(array $a, array $b): int => (
                        [
                            (int) $a['gallery_id'],
                            (int) $a['sort_order'],
                            $a['filename'],
                            $a['relative_path'],
                            (int) $a['id'],
                        ] <=> [
                            (int) $b['gallery_id'],
                            (int) $b['sort_order'],
                            $b['filename'],
                            $b['relative_path'],
                            (int) $b['id'],
                        ]
                    ),
                );
                return $rows;
            }
            throw new \RuntimeException('Unexpected SQL in gallery download test: '
                . $this->sql);
        }
    }

    /** Supply FakeStatement instances to the production manifest model. */
    final class FakeDb
    {
        /** Test double for prepare().
         *
         * @param string $sql SELECT query passed by the manifest model.
         * @return FakeStatement In-memory statement retaining the SQL shape.
         */
        public function prepare(string $sql): FakeStatement
        {
            return new FakeStatement($sql);
        }
    }
}

namespace Gallery\Core {
    /** Test double for db().
     *
     * @return \Gallery\Tests\FakeDb In-memory SELECT adapter for the manifest model.
     */
    function db(): \Gallery\Tests\FakeDb
    {
        return new \Gallery\Tests\FakeDb();
    }

    /** Test double for cms_config().
     *
     * @return array{zip_cache_path:string} Cache path configuration for the fixture.
     */
    function cms_config(): array
    {
        return ['zip_cache_path' => sys_get_temp_dir()];
    }

    /** Return centralized runtime limits while keeping the manifest fixture database-free.
     *
     * @param string $key Runtime limit key requested by the manifest service.
     * @return int|float Configured numeric limit; unknown keys throw.
     */
    function cms_runtime_limit(string $key): int|float
    {
        static $limits = null;
        if ($limits === null) {
            $defaults = require
                dirname(__DIR__) . '/app/configuration_defaults.php';
            $limits = is_array($defaults['runtime_limits'] ?? null)
                ? $defaults['runtime_limits']
                : [];
        }
        if (!array_key_exists($key, $limits) || !is_numeric($limits[$key])) {
            throw new \InvalidArgumentException('Unknown runtime limit in gallery download fixture: '
                . $key);
        }
        return $limits[$key] + 0;
    }

    /** Test double for now_sql().
     *
     * @return string Fixed MySQL DATETIME value used in manifest metadata.
     */
    function now_sql(): string
    {
        return '2026-08-31 12:00:00';
    }

    /** Test double for normalize_relative_path().
     *
     * @param string $path Relative path to normalize.
     * @return string Slash-separated relative path, or throw when traversal occurs.
     */
    function normalize_relative_path(string $path): string
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.')
                continue;
            if ($segment === '..')
                throw new \RuntimeException('Invalid relative path.');
            $segments[] = $segment;
        }
        return implode('/', $segments);
    }

    /**
     * Check whether a resolved path is the root or one of its descendants.
     *
     * @param string $root Candidate filesystem root.
     * @param string $path Candidate filesystem path.
     * @return bool True when both paths resolve and the candidate is contained.
     */
    function path_inside(string $root, string $path): bool
    {
        $rootReal = realpath($root);
        $pathReal = realpath($path);
        return (
            $rootReal !== false
                && $pathReal !== false
                && (
                    $pathReal === $rootReal
                    || str_starts_with(
                        $pathReal,
                        rtrim($rootReal, DIRECTORY_SEPARATOR)
                            . DIRECTORY_SEPARATOR,
                    )
                )
        );
    }

    /**
     * Convert a title into the fixture's lowercase hyphenated slug.
     *
     * @param string $value Source title.
     * @return string Normalized slug without surrounding hyphens.
     */
    function slugify(string $value): string
    {
        return strtolower(trim(
            preg_replace('/[^a-z0-9]+/i', '-', $value) ?? '',
            '-',
        ));
    }

    /** Test double for image_public_asset_version().
     *
     * @param array{id:int} $image Image identity used for the deterministic version.
     * @return string Stable synthetic asset version.
     */
    function image_public_asset_version(array $image): string
    {
        return 'v' . (int) $image['id'];
    }

    /** Test double for url_for().
     *
     * @param string $page Route page name.
     * @param array<string,scalar|null> $params Query parameters appended to the URL.
     * @return string Relative query URL used by manifest entries.
     */
    function url_for(string $page, array $params = []): string
    {
        return '/index.php?' . http_build_query(['page' => $page] + $params);
    }
}

namespace Gallery\Services {
    /**
     * Keep both media capabilities available in the photo-only manifest fixture.
     *
     * @param string $key Canonical capability requested by the archive service.
     * @return bool True for PDF/music; unrelated fixture capabilities stay off.
     */
    function feature_capability_effective_enabled(string $key): bool
    {
        return in_array($key, ['gallery_pdf_documents', 'gallery_music'], true);
    }

    // No optional media preferences are saved in this database-free fixture.
    $GLOBALS['cms_app_settings_cache'] = [];
    $GLOBALS['cms_app_settings_cache_loaded'] = true;

    /** Test double for find_gallery().
     *
     * @param int $id Gallery identifier.
     * @return array{id:int,folder_path:string,title:string,allowed:bool}|null
     *     Fixture gallery row, or null when absent.
     */
    function find_gallery(int $id): ?array
    {
        foreach ($GLOBALS['gallery_download_test_galleries'] as $row)
            if ((int) $row['id'] === $id)
                return $row;
        return null;
    }

    /** Test double for find_image().
     *
     * @param int $id Image identifier.
     * @return array{id:int,gallery_id:int,visibility:string,sort_order:int,
     *     filename:string,relative_path:string,_path:string}|null Fixture image
     *     row, or null when absent.
     */
    function find_image(int $id): ?array
    {
        foreach ($GLOBALS['gallery_download_test_images'] as $row)
            if ((int) $row['id'] === $id)
                return $row;
        return null;
    }

    /** Test double for gallery_zip_signature().
     *
     * @param int $galleryId Gallery whose archive signature is requested.
     * @param bool $publicOnly Whether only public images should be considered.
     * @return string Fixed unused signature; archive caching is outside this fixture.
     */
    function gallery_zip_signature(int $galleryId, bool $publicOnly): string
    {
        return 'unused';
    }

    /** Test double for image_abs_path().
     *
     * @param array{_path?:string} $image Fixture image row with optional _path.
     * @param array<string,mixed> $gallery Owning gallery row supplied by the service.
     * @return string Fixture source path, or an empty string when absent.
     */
    function image_abs_path(array $image, array $gallery): string
    {
        return (string) ($image['_path'] ?? '');
    }

    /** Test double for gallery_abs_path().
     *
     * @param string $folderPath Relative gallery folder key.
     * @return string Fixture filesystem root, or empty string when not mapped.
     */
    function gallery_abs_path(string $folderPath): string
    {
        return (string) (
            $GLOBALS['gallery_download_test_roots'][$folderPath] ?? ''
        );
    }

    /**
     * Stub public display-file lookup with no available derivative.
     *
     * @param array<string,mixed> $image Image row.
     * @param array<string,mixed> $gallery Owning gallery row.
     * @param bool $allow Whether derivative creation is allowed.
     * @return array{path:string,mime:string,filename:string,variant:string}|null No display derivative is available in this fixture.
     */
    function image_public_display_file(
        array $image,
        array $gallery,
        bool $allow = true,
    ): ?array {
        return null;
    }

    /** Test double for picture_manager_normalize_image_ids().
     *
     * @param list<int|string> $ids Requested image identifiers.
     * @return list<int|string> The unchanged identifiers supplied by the fixture.
     */
    function picture_manager_normalize_image_ids(array $ids): array
    {
        return $ids;
    }

    /**
     * Stub same-gallery image selection with no selected rows.
     *
     * @param int $id Gallery that must own the selected images.
     * @param list<int> $ids Normalized image identifiers.
     * @param list<string> $failures Mutable validation messages for rejected IDs.
     * @return list<array<string,mixed>> No images are selected by this fixture.
     */
    function picture_manager_owned_images_for_selection(
        int $id,
        array $ids,
        array &$failures,
    ): array {
        return [];
    }

    /**
     * Apply the fixture's public-visibility and gallery-access checks.
     *
     * @param array{visibility?:string|null} $image Image visibility fields.
     * @param array{allowed?:bool} $gallery Fixture gallery access state.
     * @return bool Whether the public image and its gallery are accessible.
     */
    function public_image_visible_to_current_visitor(
        array $image,
        array $gallery,
    ): bool {
        return ($image['visibility'] ?? '') === 'public'
            && visitor_can_access_gallery($gallery);
    }

    /** Test double for t().
     *
     * @param string $key Translation key requested by the manifest service.
     * @param string $fallback English fixture fallback text.
     * @param array<string,scalar|null> $replace Optional placeholder substitutions.
     * @return string The supplied fallback text.
     */
    function t(string $key, string $fallback, array $replace = []): string
    {
        return $fallback;
    }

    /** Test double for visitor_can_access_gallery().
     *
     * @param array<string,mixed> $gallery Fixture gallery row with optional allowed flag.
     * @return bool Whether the gallery row is marked as accessible.
     */
    function visitor_can_access_gallery(array $gallery): bool
    {
        return !empty($gallery['allowed']);
    }

    require_once dirname(__DIR__) . '/app/services/download_manifest_cache.php';
    require_once dirname(__DIR__) . '/app/models/downloads.php';
    require_once dirname(__DIR__) . '/app/services/downloads.php';
}

namespace Gallery\Tests {
    use Gallery\Services\GalleryDownloadManifestException;
    use function Gallery\Services\gallery_download_authorized_source;
    use function Gallery\Services\gallery_download_manifest;

    /** Test double for expect().
     *
     * @param bool $condition Whether the asserted manifest contract passed.
     * @param string $message Assertion failure explanation.
     * @return void Exit with failure when the condition is false.
     */
    function expect(bool $condition, string $message): void
    {
        if (!$condition) {
            fwrite(STDERR, $message . "\n");
            exit(1);
        }
    }

    $base =
        sys_get_temp_dir()
        . '/gallery-download-manifest-test-'
        . bin2hex(random_bytes(4));
    mkdir($base, 0777, true);
    mkdir($base . '/root', 0777, true);
    mkdir($base . '/root/child', 0777, true);
    mkdir($base . '/other', 0777, true);
    file_put_contents($base . '/root/a.jpg', 'AAAA');
    file_put_contents($base . '/root/b.jpg', 'BBBBBB');
    file_put_contents($base . '/root/dup2.jpg', 'CC');
    file_put_contents($base . '/root/child/c.jpg', 'DDD');
    file_put_contents($base . '/other/x.jpg', 'XXXX');

    $GLOBALS['gallery_download_test_galleries'] = [
        [
            'id' => 1,
            'folder_path' => 'root',
            'title' => 'Root Gallery',
            'allowed' => true,
        ],
        [
            'id' => 2,
            'folder_path' => 'root/child',
            'title' => 'Child',
            'allowed' => true,
        ],
        [
            'id' => 3,
            'folder_path' => 'other',
            'title' => 'Other',
            'allowed' => true,
        ],
        [
            'id' => 4,
            'folder_path' => 'private',
            'title' => 'Private',
            'allowed' => false,
        ],
    ];
    $GLOBALS['gallery_download_test_roots'] = [
        'root' => $base . '/root',
        'root/child' => $base . '/root/child',
        'other' => $base . '/other',
        'private' => $base . '/private',
    ];
    $GLOBALS['gallery_download_test_images'] = [
        [
            'id' => 10,
            'gallery_id' => 1,
            'visibility' => 'public',
            'sort_order' => 2,
            'filename' => 'b.jpg',
            'relative_path' => 'b.jpg',
            '_path' => $base . '/root/b.jpg',
        ],
        [
            'id' => 11,
            'gallery_id' => 1,
            'visibility' => 'public',
            'sort_order' => 1,
            'filename' => 'a.jpg',
            'relative_path' => 'a.jpg',
            '_path' => $base . '/root/a.jpg',
        ],
        [
            'id' => 12,
            'gallery_id' => 1,
            'visibility' => 'public',
            'sort_order' => 1,
            'filename' => 'zdup.jpg',
            'relative_path' => 'a.jpg',
            '_path' => $base . '/root/dup2.jpg',
        ],
        [
            'id' => 13,
            'gallery_id' => 2,
            'visibility' => 'public',
            'sort_order' => 1,
            'filename' => 'c.jpg',
            'relative_path' => 'c.jpg',
            '_path' => $base . '/root/child/c.jpg',
        ],
        [
            'id' => 14,
            'gallery_id' => 3,
            'visibility' => 'public',
            'sort_order' => 1,
            'filename' => 'x.jpg',
            'relative_path' => 'x.jpg',
            '_path' => $base . '/other/x.jpg',
        ],
        [
            'id' => 15,
            'gallery_id' => 1,
            'visibility' => 'private',
            'sort_order' => 0,
            'filename' => 'private.jpg',
            'relative_path' => 'private.jpg',
            '_path' => $base . '/root/a.jpg',
        ],
    ];

    try {
        $manifest = gallery_download_manifest(
            $GLOBALS['gallery_download_test_galleries'][0],
        );
        expect(
            $manifest['ok'] === true,
            'Public authorized manifest should succeed.',
        );
        expect(
            $manifest['total_files'] === 4,
            'Manifest should contain only public authorized subtree images.',
        );
        expect(
            $manifest['total_bytes'] === 15,
            'Manifest total bytes should equal current source sizes.',
        );
        expect(
            array_column($manifest['files'], 'name') === [
                'root/a.jpg',
                'root/a-2.jpg',
                'root/b.jpg',
                'root/child/c.jpg',
            ],
            'Manifest ordering and duplicate naming should be deterministic.',
        );
        expect(
            !str_contains(json_encode($manifest), $base),
            'Manifest must not expose absolute filesystem paths.',
        );
        expect(
            str_contains($manifest['files'][0]['url'], 'download_gallery_file'),
            'Manifest should expose only the bounded media route.',
        );

        expect(
            gallery_download_authorized_source(1, 11) !== null,
            'Authorized manifest source should resolve.',
        );
        expect(
            gallery_download_authorized_source(1, 14) === null,
            'Changing image ID must not escape the requested gallery subtree.',
        );
        expect(
            gallery_download_authorized_source(1, 15) === null,
            'Private image ID must not become downloadable.',
        );

        $denied = $GLOBALS['gallery_download_test_galleries'][3];
        $thrown = false;
        try {
            gallery_download_manifest($denied);
        } catch (GalleryDownloadManifestException) {
            $thrown = true;
        }
        expect(
            $thrown,
            'Password/private-style denied gallery must not produce a manifest.',
        );

        $GLOBALS['gallery_download_test_images'][0]['_path'] =
            $base . '/root/missing.jpg';
        $thrown = false;
        try {
            gallery_download_manifest(
                $GLOBALS['gallery_download_test_galleries'][0],
            );
        } catch (GalleryDownloadManifestException) {
            $thrown = true;
        }
        expect(
            $thrown,
            'Missing source must fail the manifest rather than silently omit the file.',
        );

        echo "gallery_download_manifest_test: ok\n";
    } finally {
        foreach ([
            $base . '/root/child/c.jpg',
            $base . '/root/a.jpg',
            $base . '/root/b.jpg',
            $base . '/root/dup2.jpg',
            $base . '/other/x.jpg',
        ] as $path)
            @unlink($path);
        @rmdir($base . '/root/child');
        @rmdir($base . '/root');
        @rmdir($base . '/other');
        @rmdir($base);
    }
}
