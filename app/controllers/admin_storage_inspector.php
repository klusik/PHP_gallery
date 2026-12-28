<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/controllers/admin_storage_inspector.php
 * Module Type: Controller Module
 * Purpose: Authorize and deliver Storage inspector requests.
 * Responsibilities: Keep interactive Storage inspection in its explicit route closure.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use function Gallery\Core\current_user;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\verify_csrf;

/**
 * Maximum encoded request size for the inspector metadata operations.
 * Type: integer. Units: bytes. Scope: one request body.
 * Consumers: inspector endpoint. Rationale: bound form-encoded typed filters and context values.
 *
 * @var int
 */
const ADMIN_STORAGE_INSPECTOR_REQUEST_BYTES = 32768;

/**
 * Admit read-only inspector contexts independently of the overview.
 *
 * @return void Emits private JSON with a bounded context result.
 */
function cms_admin_storage_inspector(): void
{
    $startedAt = hrtime(true);
    require_admin();
    if (!empty(current_user()['support_access'])) {
        \Gallery\Core\admin_support_forbid('auth.support_restricted');
    }
    if (request_method() !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        admin_storage_statistics_json_response(['ok' => false]);
        return;
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ADMIN_STORAGE_INSPECTOR_REQUEST_BYTES) {
        http_response_code(413);
        admin_storage_statistics_json_response(['ok' => false]);
        return;
    }
    if (!is_string($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        admin_storage_statistics_json_response(['ok' => false]);
        return;
    }
    verify_csrf();
    $context = $_POST['context'] ?? null;
    $table = $_POST['table'] ?? null;
    $image = $_POST['image'] ?? null;
    $target = $_POST['target'] ?? '';
    if (!is_string($target) || strlen($target) > 64) {
        http_response_code(400);
        admin_storage_statistics_json_response(['ok' => false]);
        return;
    }
    if (in_array($context, ['source-detail', 'source-verify', 'source-master-verify', 'thumbnail-detail', 'thumbnail-verify', 'thumbnail-preview', 'source-preview', 'source-master-preview'], true)
        && (!is_string($image) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $image))
    ) {
        http_response_code(400);
        admin_storage_statistics_json_response(['ok' => false]);
        return;
    }
    $tableContext = in_array($context, ['table-statistics', 'table-count', 'table-data', 'table-export', 'table-definition', 'table-forward', 'table-reverse'], true);
    if ($context === 'table-metadata' && (!is_string($table) || $table === '' || strlen($table) > 256)) {
        http_response_code(400);
        admin_storage_statistics_json_response(['ok' => false]);
        return;
    }
    if ($tableContext ? !is_string($table)
        || !\Gallery\Services\admin_database_usage_inspector_allows_table($table)
        : !in_array($context, [
            'database', 'gallery-database', 'database-data', 'database-indexes', 'database-rows', 'gallery-database-rows', 'table-metadata', 'source-images', 'source-detail', 'source-verify', 'source-thumbnails', 'source-master-verify',
            'source-types', 'source-buckets', 'source-galleries', 'source-generated',
            'thumbnail-detail', 'thumbnail-verify', 'thumbnail-preview', 'source-preview', 'source-master-preview',
            'source-type', 'source-bucket', 'source-gallery', 'source-largest', 'source-masters',
            'source-all-media', 'source-all-pictures', 'source-pdf', 'source-music',
            'source-pdf-gallery', 'source-music-gallery', 'source-music-repository', 'attachment-detail', 'attachment-verify', 'repository-audio',
        ], true)
    ) {
        http_response_code(400);
        admin_storage_statistics_json_response(['ok' => false]);
        return;
    }
    \Gallery\Core\database_inspector_observation_start();
    try {
        if ($context === 'table-export') {
            admin_storage_inspector_send_export(\Gallery\Services\admin_database_usage_inspector_export(
                $table, array_intersect_key($_POST, array_fill_keys(['format', 'sort', 'filters', 'columns'], true)),
            ));
            return;
        }
        if (in_array($context, ['thumbnail-preview', 'source-preview', 'source-master-preview', 'repository-audio'], true)) {
            $preview = $context === 'repository-audio'
                ? \Gallery\Services\admin_storage_statistics_inspector_repository_audio($target)
                : \Gallery\Services\admin_storage_statistics_inspector_preview($image, $context, ($_POST['external'] ?? '') === '1');
            if ($preview === null) {
                http_response_code(404);
                admin_storage_statistics_json_response(['ok' => false]);
            } else {
                admin_storage_inspector_send_preview($preview);
            }
            return;
        }
        $payload = match ($context) {
            'source-detail', 'source-verify' => \Gallery\Services\admin_storage_statistics_inspector_original($image, $context === 'source-verify')
                + ['variants' => \Gallery\Services\admin_storage_statistics_inspector_thumbnails($image)],
            'thumbnail-detail', 'thumbnail-verify' => [
                'thumbnail' => \Gallery\Services\admin_storage_statistics_inspector_thumbnail_detail($image, $context === 'thumbnail-verify'),
            ],
            'source-master-verify' => \Gallery\Services\admin_storage_statistics_inspector_master($image)
                + ['variants' => \Gallery\Services\admin_storage_statistics_inspector_thumbnails($image)],
            'source-thumbnails' => [
                'rows' => \Gallery\Services\admin_storage_statistics_inspector_thumbnails(
                    format: in_array($target, ['jpg', 'webp'], true) ? $target : null,
                ),
                'source' => true, 'thumbnails' => true,
            ],
            'source-images', 'source-type', 'source-bucket', 'source-gallery', 'source-largest', 'source-masters'
                => ['rows' => \Gallery\Services\admin_storage_statistics_inspector_sources($context, $target),
                    'source' => true, 'masters' => $context === 'source-masters'],
            'source-types', 'source-buckets', 'source-galleries', 'source-generated'
                => ['links' => \Gallery\Services\admin_storage_statistics_inspector_groups($context), 'cached' => true],
            'source-all-media', 'source-all-pictures', 'source-pdf', 'source-music'
                => ['links' => \Gallery\Services\admin_storage_statistics_inspector_media_links($context),
                    'cached' => in_array($context, ['source-all-media', 'source-all-pictures'], true)],
            'attachment-detail', 'attachment-verify' => \Gallery\Services\admin_storage_statistics_inspector_attachment_detail(
                $target, $context === 'attachment-verify',
            ),
            'source-pdf-gallery', 'source-music-gallery', 'source-music-repository'
                => ['rows' => \Gallery\Services\admin_storage_statistics_inspector_attachment_files($context, $target), 'source' => true],
            'table-forward', 'table-reverse' => ['relationships' => \Gallery\Services\admin_database_usage_inspector_relationships($table, $context === 'table-reverse')],
            'table-definition' => ['definition' => \Gallery\Services\admin_database_usage_inspector_definition($table)],
            'table-metadata' => [
                'statistics' => \Gallery\Services\admin_database_usage_inspector_statistics($table),
                'metadataOnly' => !\Gallery\Services\admin_database_usage_inspector_allows_table($table),
            ],
            'table-statistics' => ['statistics' => \Gallery\Services\admin_database_usage_inspector_statistics($table)],
            'table-data' => ['grid' => \Gallery\Services\admin_database_usage_inspector_data(
                $table,
                array_intersect_key($_POST, array_fill_keys(['page', 'pageSize', 'sort', 'filters'], true)),
            )],
            'table-count' => ['count' => \Gallery\Services\admin_database_usage_inspector_count($table)],
            default => [
                'rows' => \Gallery\Services\admin_database_usage_inspector_page($context),
                'estimated' => str_ends_with($context, '-rows'),
            ],
        };
        if (isset($payload['thumbnail']['galleryId'])) {
            $payload['galleryId'] = $payload['thumbnail']['galleryId'];
            unset($payload['thumbnail']['galleryId']);
        }
        if (isset($payload['galleryId'])) {
            $params = ['id' => $payload['galleryId']];
            // The existing open-online action redirects to the canonical gallery before editor rendering.
            $payload['galleryUrl'] = \Gallery\Core\url_for('admin_edit_gallery', $params + ['open_online' => '1']);
            $payload['galleryEditUrl'] = \Gallery\Core\url_for('admin_edit_gallery', $params);
            if (isset($payload['attachmentRoute'], $payload['attachmentKey'])
                && \Gallery\Services\feature_flag_route_enabled($payload['attachmentRoute'])
            ) {
                if ($payload['attachmentRoute'] === 'gallery_music') {
                    $params['track'] = $payload['attachmentKey'];
                } elseif ($payload['attachmentKey'] !== 'ofp') {
                    $params['document'] = $payload['attachmentKey'];
                }
                $payload['attachmentUrl'] = \Gallery\Core\url_for($payload['attachmentRoute'], $params);
            }
            unset($payload['galleryId'], $payload['attachmentRoute'], $payload['attachmentKey']);
        }
        if (in_array($context, ['source-detail', 'source-verify'], true) && isset($payload['sourceDetail']['path'])) {
            $payload['sourceEditUrl'] = \Gallery\Core\url_for('admin_edit_image', ['id' => $image]);
        }
        $metrics = \Gallery\Core\database_inspector_observation_finish();
        $metrics['serverMs'] = (hrtime(true) - $startedAt) / 1000000;
        $sections = $payload['definition']['sections'] ?? [];
        $metrics['rows'] = $sections !== []
            ? array_sum(array_map('count', $sections))
            : count($payload['grid']['rows'] ?? $payload['rows'] ?? $payload['links']
                ?? $payload['relationships'] ?? $payload['variants'] ?? []);
        admin_storage_statistics_json_response(['ok' => true, 'diagnostics' => $metrics] + $payload);
    } catch (\InvalidArgumentException) {
        http_response_code(400);
        admin_storage_statistics_json_response(['ok' => false]);
    } catch (Throwable) {
        http_response_code(503);
        admin_storage_statistics_json_response(['ok' => false]);
    } finally {
        \Gallery\Core\database_inspector_observation_finish();
    }
}

/**
 * Stream an admitted existing media file without caching it.
 *
 * @param array{stream:resource,bytes:int,mime:string} $preview Confined preview handle.
 * @return void Sends the bounded image and releases the handle.
 */
function admin_storage_inspector_send_preview(array $preview): void
{
    $output = fopen('php://output', 'wb');
    try {
        header('Content-Type: ' . $preview['mime']);
        if ($preview['mime'] === 'application/octet-stream') {
            header('Content-Disposition: attachment; filename="original.dng"');
        }
        header('Cache-Control: no-store, private, max-age=0');
        header('X-Content-Type-Options: nosniff');
        if (is_resource($output)) {
            stream_copy_to_stream($preview['stream'], $output, $preview['bytes']);
        }
    } finally {
        fclose($preview['stream']);
        if (is_resource($output)) {
            fclose($output);
        }
    }
}

/**
 * Deliver an already complete bounded inspector download.
 *
 * @param array{stream:resource,bytes:int,truncated:bool,format:string} $export Prepared export.
 * @return void Sends attachment bytes and releases the temporary stream.
 */
function admin_storage_inspector_send_export(array $export): void
{
    $suffix = $export['format'] === 'json' ? 'json' : 'csv';
    $name = $export['truncated'] ? 'storage-filtered-limited.' : 'storage-filtered.';
    try {
        header('Content-Type: ' . ($suffix === 'json' ? 'application/json' : 'text/csv') . '; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . $suffix . '"');
        header('Cache-Control: no-store, private, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('X-Storage-Export-Limited: ' . ($export['truncated'] ? '1' : '0'));
        fpassthru($export['stream']);
    } finally {
        fclose($export['stream']);
    }
}
