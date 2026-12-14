<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/admin_music_render_fixture.php
 * Module Type: Test Fixture
 * Purpose: Render the production global Music Manager with disposable prepared data.
 * Responsibilities: Supply view-only helpers and a deterministic localized model.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Escape a presentation value.
     * @param string $value Untrusted fixture text.
     * @return string Safe HTML text.
     */
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Build deterministic local route URLs for the rendered form.
     * @param string $route Registered route identifier.
     * @param array<string,int|string> $params Route parameter values.
     * @return string Same-origin fixture URL.
     */
    function url_for(string $route, array $params = []): string
    {
        return '/index.php?' . http_build_query(['page' => $route] + $params);
    }

    /** Supply inert fixture page chrome.
     * @param string $title Page title.
     * @return void No output; the browser fixture owns the document shell.
     */
    function render_header(string $title): void
    {
    }

    /** Supply inert fixture page chrome.
     * @return void No output; the browser fixture owns the document shell.
     */
    function render_footer(): void
    {
    }
}

namespace Gallery\Services {
    /** Resolve explicit English fallbacks and key-only production icon labels.
     * @param string $key Translation key.
     * @param string $fallback English fixture label.
     * @param array<string,string|int> $parameters Optional interpolation values.
     * @return string Interpolated explicit fallback or actual English catalog
     * label; empty for an unknown key so accessibility assertions still fail.
     */
    function t(string $key, string $fallback = '', array $parameters = []): string
    {
        static $messages = null;
        if ($messages === null) {
            $messages = require dirname(__DIR__, 2) . '/app/lang/en.php';
        }
        $replace = [];
        foreach ($parameters as $name => $value) {
            $replace['{' . $name . '}'] = (string) $value;
        }
        return strtr($fallback !== '' ? $fallback : ($messages[$key] ?? ''),
            $replace);
    }
}

namespace {
    if (($argv[1] ?? '') === '--styles') {
        require_once dirname(__DIR__, 2) . '/app/controllers/shared_layout.php';
        echo json_encode(\Gallery\Controllers\shared_layout_admin_stylesheet_files(), JSON_THROW_ON_ERROR);
        return;
    }

    require_once dirname(__DIR__, 2) . '/app/views/admin_chrome.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_ui.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_music.php';

    $searchParameters = [];
    parse_str((string) ($argv[1] ?? ''), $searchParameters);
    $searchQuery = trim((string) ($searchParameters['q'] ?? ''));
    $albumId = (int) ($searchParameters['album_id'] ?? 8);
    $sort = (string) ($searchParameters['sort'] ?? 'files');
    $direction = (string) ($searchParameters['direction'] ?? 'desc');
    $tab = ($searchParameters['tab'] ?? 'songs') === 'albums'
        ? 'albums' : 'songs';

    // Pair 7/8 is the selected ancestry; pair 9/10 is an unrelated branch
    // that must remain natively collapsed until the browser activates it.
    $albums = [
        ['id' => 7, 'parent_id' => null, 'title' => 'Road Trips', 'description' => '', 'sort_order' => 0, 'revision' => 1, 'song_count' => 1],
        ['id' => 8, 'parent_id' => 7, 'title' => 'Night Drives', 'description' => '', 'sort_order' => 0, 'revision' => 1, 'song_count' => 2],
        ['id' => 9, 'parent_id' => null, 'title' => 'Bonus Sessions', 'description' => '', 'sort_order' => 1, 'revision' => 1, 'song_count' => 0],
        ['id' => 10, 'parent_id' => 9, 'title' => 'Studio Notes', 'description' => '', 'sort_order' => 0, 'revision' => 1, 'song_count' => 0],
    ];
    $songs = [
        ['id' => 101, 'title' => 'Midnight Drive', 'track_count' => 2, 'album_count' => 1, 'direct_gallery_count' => 1],
        ['id' => 102, 'title' => 'Quiet Morning', 'track_count' => 1, 'album_count' => 1, 'direct_gallery_count' => 0],
        ['id' => 103, 'title' => 'Third Unselected Song', 'track_count' => 1, 'album_count' => 0, 'direct_gallery_count' => 1],
    ];
    $songs = array_values(array_filter(
        $songs,
        static fn(array $song): bool => $searchQuery === ''
            || stripos($song['title'], $searchQuery) !== false,
    ));
    $model = [
        'query' => $searchQuery,
        'tab' => $tab,
        'return_tab' => 'admin-music-tab-' . $tab,
        'tab_urls' => [
            'songs' => \Gallery\Core\url_for('admin_music', [
                'q' => $searchQuery, 'tab' => 'songs', 'album_id' => $albumId,
                'album_offset' => 0, 'offset' => 0, 'sort' => $sort,
                'direction' => $direction,
            ]) . '#admin-music-tab-songs',
            'albums' => \Gallery\Core\url_for('admin_music', [
                'q' => $searchQuery, 'tab' => 'albums', 'album_id' => $albumId,
                'album_offset' => 0, 'offset' => 0, 'sort' => $sort,
                'direction' => $direction,
            ]) . '#admin-music-tab-albums',
        ],
        'offset' => (int) ($searchParameters['offset'] ?? 0),
        'limit' => 20,
        // Two selected identities are the production merge admission boundary.
        'merge_minimum' => 2,
        'sort' => $sort,
        'direction' => $direction,
        'sort_urls' => [
            'title' => \Gallery\Core\url_for('admin_music', [
                'q' => $searchQuery, 'offset' => 0, 'album_id' => $albumId,
                'sort' => 'title', 'direction' => 'asc', 'tab' => $tab,
            ]),
            'files' => \Gallery\Core\url_for('admin_music', [
                'q' => $searchQuery, 'offset' => 0, 'album_id' => $albumId,
                'sort' => 'files', 'direction' => 'asc', 'tab' => $tab,
            ]),
            'locations' => \Gallery\Core\url_for('admin_music', [
                'q' => $searchQuery, 'offset' => 0, 'album_id' => $albumId,
                'sort' => 'locations', 'direction' => 'asc', 'tab' => $tab,
            ]),
            'tags' => \Gallery\Core\url_for('admin_music', [
                'q' => $searchQuery, 'offset' => 0, 'album_id' => $albumId,
                'sort' => 'tags', 'direction' => 'asc', 'tab' => $tab,
            ]),
        ],
        'catalog' => ['revision' => 'fixture-rev', 'songs' => $songs, 'total' => count($songs)],
        'song_details' => [
            101 => [
                'tracks' => [
                    ['gallery_id' => 41, 'track_id' => 'a1', 'filename' => 'midnight-live.mp3'],
                    ['gallery_id' => 42, 'track_id' => 'a2', 'filename' => 'midnight-studio.mp3'],
                ],
                'repository_assets' => [
                    [
                        'id' => 'asset-promoted-a1',
                        'filename' => 'midnight-live.mp3',
                        'byte_size' => 8192,
                        'sha256' => str_repeat('a', 64),
                        'origin_gallery_id' => 41,
                        'origin_track_id' => 'a1',
                    ],
                    [
                        'id' => 'asset-repository-only',
                        'filename' => 'repository-only.wav',
                        'byte_size' => 4096,
                        'sha256' => str_repeat('b', 64),
                        'origin_gallery_id' => null,
                        'origin_track_id' => null,
                    ],
                ],
                'direct_galleries' => [['gallery_id' => 41, 'title' => 'Highway Set', 'track_count' => 1]],
                'albums' => [['album_id' => 8, 'title' => 'Night Drives', 'track_count' => 1]],
                'live_albums' => [[
                    'song_id' => 101,
                    'gallery_id' => 44,
                    'gallery_title' => 'Road Mix Live',
                    'album_id' => 12,
                    'album_title' => 'Festival Set',
                    'track_count' => 1,
                ]],
                'galleries' => [
                    41 => [
                        'id' => 41,
                        'url_path' => 'highway-set',
                        'slug' => 'highway-set',
                        'folder_path' => 'Highway Set',
                        'title' => 'Highway Set',
                    ],
                    42 => [
                        'id' => 42,
                        'url_path' => 'studio-set',
                        'slug' => 'studio-set',
                        'folder_path' => 'Studio Set',
                        'title' => 'Studio Set',
                    ],
                    44 => [
                        'id' => 44,
                        'url_path' => 'road-mix-live',
                        'slug' => 'road-mix-live',
                        'folder_path' => 'Road Mix Live',
                        'title' => 'Road Mix Live',
                    ],
                ],
            ],
            102 => [
                'tracks' => [['gallery_id' => 43, 'track_id' => 'b1', 'filename' => 'quiet-morning.mp3']],
                'direct_galleries' => [],
                'albums' => [['album_id' => 8, 'title' => 'Night Drives', 'track_count' => 1]],
                'galleries' => [
                    43 => [
                        'id' => 43,
                        'url_path' => 'quiet-morning',
                        'slug' => 'quiet-morning',
                        'folder_path' => 'Quiet Morning',
                        'title' => 'Quiet Morning',
                    ],
                ],
            ],
            103 => [
                'tracks' => [[
                    'gallery_id' => 43,
                    'track_id' => 'c1',
                    'filename' => 'third-unselected.mp3',
                ]],
                'direct_galleries' => [[
                    'gallery_id' => 43,
                    'title' => 'Quiet Morning',
                    'track_count' => 1,
                ]],
                'albums' => [],
                'galleries' => [
                    43 => [
                        'id' => 43,
                        'url_path' => 'quiet-morning',
                        'slug' => 'quiet-morning',
                        'folder_path' => 'Quiet Morning',
                        'title' => 'Quiet Morning',
                    ],
                ],
            ],
        ],
        'song_tag_labels' => [101 => ['ambient', 'road']],
        'gallery_urls' => [
            41 => '/gallery/highway-set',
            42 => '/gallery/studio-set',
            43 => '/gallery/quiet-morning',
            44 => '/gallery/road-mix-live',
        ],
        'albums' => $albums, 'album_id' => $albumId, 'album_offset' => 0,
        'album_members' => [
            ['id' => 101, 'title' => 'Midnight Drive', 'custom_title' => '', 'indexed_title' => 'Midnight Drive', 'filename' => 'midnight-live.mp3'],
            ['id' => 102, 'title' => 'Quiet Morning', 'custom_title' => '', 'indexed_title' => 'Quiet Morning', 'filename' => 'quiet-morning.mp3'],
        ],
        'revision' => 'fixture-rev', 'extensions' => false,
        'song_tags' => [101 => 'ambient, road'], 'reconcile_cursor' => 0,
        'dirty_status' => ['state' => 'available', 'count' => 0],
        'csrf_html' => '<input type="hidden" name="csrf_token" value="music-fixture">'
            . '<input type="hidden" name="return_tab" value="'
            . \Gallery\Core\e('admin-music-tab-' . $tab) . '">',
        'action_url' => '/index.php?page=admin_music',
        'notice' => '', 'error' => '', 'fragment' => isset($argv[1]),
        // Prepared production limits, not independent fixture policy defaults.
        'upload' => ['max_files' => 20, 'max_bytes' => 64 * 1024 * 1024,
            'accept' => '.mp3,.m4a,.aac,.ogg,.oga,.opus,.wav,.flac,.webm,.weba'],
    ];
    $previewTracks = array_map(static fn(array $song): array => [
        'id' => 'catalog-song-' . (int) $song['id'],
        'title' => (string) $song['title'],
        'url' => '/index.php?page=admin_music&action=music_preview&song_id='
            . (int) $song['id'],
    ], $songs);
    $albumTracks = array_map(static fn(array $song): array => [
        'id' => 'catalog-song-' . (int) $song['id'],
        'title' => (string) $song['title'],
        'url' => '/index.php?page=admin_music&action=music_preview&song_id='
            . (int) $song['id'],
    ], $model['album_members']);
    $model['playback'] = [
        'allowed' => true,
        'catalog' => ['galleryId' => 0, 'enabled' => false, 'tracks' => $previewTracks],
        'album' => ['galleryId' => -$albumId, 'enabled' => false,
            'tracks' => $albumTracks, 'pagination' => [
                'url' => '/index.php?page=admin_music&action=album_playlist&album_id='
                    . $albumId,
                'offset' => 0, 'total' => count($albumTracks),
                // Mirrors MUSIC_CATALOG_PAGE_SIZE in the prepared server model.
                'pageSize' => 100, 'revision' => 'fixture-rev',
            ]],
        'error' => '',
    ];
    $model['catalog']['songs'] = $songs;
    $model['catalog']['total'] = count($songs);
    ob_start();
    \Gallery\Views\view_render_admin_music($model);
    echo (string) ob_get_clean();
}
