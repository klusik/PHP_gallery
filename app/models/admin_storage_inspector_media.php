<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/models/admin_storage_inspector_media.php
 * Module Type: Model Module
 * Purpose: Bound interactive Storage inspector media queries.
 * Responsibilities: Keep interactive Storage inspection in its explicit route closure.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Models;

use function Gallery\Core\db;

/**
 * Read one bounded source page for a server-admitted storage group.
 *
 * @param string $scope All, type, size range, gallery, display-master candidate or largest source.
 * @param list<int|string> $values Bound group parameters.
 * @return list<array{image_id:int|string,filename:string,file_size:int|string|null}> Indexed source rows.
 */
function admin_storage_statistics_model_inspector_group(string $scope, array $values): array
{
    $filename = "SUBSTRING_INDEX(COALESCE(i.filename, i.relative_path, ''), '/', -1)";
    // MySQL's connection default can differ from the stored filename collation.
    $asciiWhitespace = "CONVERT(CONCAT('^[', CHAR(9,10,11,13,32), ']+|[', CHAR(9,10,11,13,32), ']+$') USING utf8mb4) COLLATE utf8mb4_bin";
    $extensionText = "CONVERT(SUBSTRING_INDEX($filename, '.', -1) USING utf8mb4) COLLATE utf8mb4_bin";
    $suffix = "LOWER(CONVERT(REGEXP_REPLACE($extensionText, $asciiWhitespace, '') USING ascii))";
    $extension = "CASE WHEN LOCATE('.', $filename) = 0 OR $suffix = '' THEN 'unknown'"
        . " WHEN $suffix = 'jpeg' THEN 'jpg' WHEN $suffix = 'tif' THEN 'tiff'"
        . " WHEN $suffix REGEXP '^[a-z0-9]{1,12}$' THEN $suffix ELSE 'other' END";
    $predicate = match ($scope) {
        'all' => '1 = 1',
        'type' => "($extension) = ?",
        'gallery' => 'g.id = CAST(? AS DECIMAL(20,0))',
        'bucket' => 'GREATEST(0, COALESCE(i.file_size, 0)) >= ? AND GREATEST(0, COALESCE(i.file_size, 0)) < ?',
        'bucket-open' => 'GREATEST(0, COALESCE(i.file_size, 0)) >= ?',
        'dng' => "LOWER(RIGHT(COALESCE(i.relative_path, i.filename, ''), 4)) = '.dng'",
        'largest' => 'i.file_size > 0',
    };
    $order = $scope === 'largest' ? 'i.file_size DESC, g.folder_path, i.relative_path, i.id' : 'i.id';
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . " i.id AS image_id, i.filename, i.file_size FROM images i
                INNER JOIN galleries g ON g.id = i.gallery_id
                WHERE $predicate ORDER BY $order LIMIT ?",
    );
    foreach ($values as $index => $value) {
        $statement->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
    }
    $statement->bindValue(count($values) + 1, $scope === 'largest' ? 1 : ADMIN_DATABASE_INSPECTOR_PAGE_SIZE, \PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Read the indexed metadata for one original and its gallery.
 *
 * @param string $id Validated unsigned image identity as decimal text.
 * @param bool $versioned Whether the source derivative version column is installed.
 * @param bool $identityVersioned Whether the derivative naming identity column is installed.
 * @return ?array{filename:string,relative_path:string,gallery_folder_path:string,gallery_title:string,mime_type:?string,file_size:int|string|null,width:int|string|null,height:int|string|null} Indexed source data.
 */
function admin_storage_statistics_model_inspector_source(
    string $id,
    bool $versioned = false,
    bool $identityVersioned = false,
): ?array {
    $version = $versioned ? 'i.thumbnail_derivative_version' : '1';
    $identity = $identityVersioned ? 'i.thumbnail_source_identity_version' : '0';
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . ' i.filename, i.relative_path, i.mime_type, i.file_size, i.width, i.height,
                g.id AS gallery_id, i.id AS image_id, ' . $version . ' AS thumbnail_derivative_version,
                ' . $identity . ' AS thumbnail_source_identity_version,
                g.folder_path AS gallery_folder_path, g.title AS gallery_title
                FROM images i INNER JOIN galleries g ON g.id = i.gallery_id
                WHERE i.id = CAST(? AS DECIMAL(20,0))',
    );
    $statement->execute([$id]);
    return $statement->fetch(\PDO::FETCH_ASSOC) ?: null;
}

/**
 * Read the bounded current inventory of configured, indexed thumbnail variants.
 *
 * @param list<int> $sizes Configured thumbnail sizes.
 * @param bool $matchVersion Whether the indexed derivative must match its source version.
 * @param ?string $image Optional admitted source image identity.
 * @param ?string $format Optional admitted variant format.
 * @param ?string $variant Optional exact variant identity.
 * @param list<string> $pageImages Bounded displayed source identities for a batched lookup.
 * @return list<array{id:string|int,image_id:string|int,filename:string,format:string,size_px:string|int,file_size:string|int|null,width:string|int|null,height:string|int|null}> Read-only thumbnail metadata.
 */
function admin_storage_statistics_model_inspector_thumbnails(
    array $sizes,
    bool $matchVersion,
    ?string $image,
    ?string $format = null,
    ?string $variant = null,
    array $pageImages = [],
): array {
    $placeholders = implode(', ', array_fill(0, count($sizes), '?'));
    $version = $matchVersion
        ? ' AND v.derivative_version = GREATEST(1, i.thumbnail_derivative_version)' : '';
    $pageImages = array_slice($pageImages, 0, ADMIN_DATABASE_INSPECTOR_PAGE_SIZE);
    $source = $image !== null ? ' AND v.image_id = CAST(? AS DECIMAL(20,0))' : '';
    if ($pageImages !== []) {
        $source = ' AND v.image_id IN (' . implode(', ', array_fill(0, count($pageImages), 'CAST(? AS DECIMAL(20,0))')) . ')';
    }
    $order = $pageImages === [] ? 'v.id' : "v.image_id, v.size_px, v.format <> 'webp', v.id";
    // The unique image/size/format index admits at most the two selected formats at each configured size.
    $limit = $pageImages === [] ? ADMIN_DATABASE_INSPECTOR_PAGE_SIZE : count($pageImages) * count($sizes) * 2;
    $formatFilter = $format !== null ? ' AND v.format = ?' : '';
    $variantFilter = $variant !== null ? ' AND v.id = CAST(? AS DECIMAL(20,0))' : '';
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . " v.id, v.image_id, i.filename, v.format, v.size_px, v.file_size, v.width, v.height
                FROM image_thumbnail_variants v INNER JOIN images i ON i.id = v.image_id
                WHERE v.status = 'valid' AND v.format IN ('jpg', 'webp') AND v.size_px IN ($placeholders)"
            . $version . $source . $formatFilter . $variantFilter . ' ORDER BY ' . $order . ' LIMIT ?',
    );
    $parameters = $pageImages !== [] ? [...$sizes, ...$pageImages] : ($image !== null ? [...$sizes, $image] : $sizes);
    if ($format !== null) {
        $parameters[] = $format;
    }
    if ($variant !== null) {
        $parameters[] = $variant;
    }
    foreach ($parameters as $position => $value) {
        $statement->bindValue($position + 1, $value);
    }
    $statement->bindValue(count($parameters) + 1, $limit, \PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Read durable attachment accounting by gallery, without opening indexes or files.
 *
 * @param string $kind PDF or music inventory category.
 * @return list<array{id:string|int,title:string,file_bytes:string|int}> Gallery attachment estimates.
 */
function gallery_attachment_storage_model_inspector_page(string $kind): array
{
    $kinds = $kind === 'pdf' ? ['pdf', 'ofp'] : ['music', 'music'];
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . ' g.id, g.title, SUM(s.file_bytes) AS file_bytes
                FROM gallery_attachment_storage s INNER JOIN galleries g ON g.id = s.gallery_id
                WHERE s.kind IN (?, ?) AND s.file_count > 0
                GROUP BY g.id, g.title ORDER BY file_bytes DESC, g.id LIMIT ?',
    );
    $statement->bindValue(1, $kinds[0]);
    $statement->bindValue(2, $kinds[1]);
    $statement->bindValue(3, ADMIN_DATABASE_INSPECTOR_PAGE_SIZE, \PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Read registered central music originals without inspecting the filesystem.
 *
 * @param ?string $id Optional exact central asset identity.
 * @return list<array{id:string,filename:string,mime:string,byte_size:int|string,sha256:string}> Indexed names and byte counts.
 */
function gallery_attachment_storage_model_inspector_music_repository(?string $id = null): array
{
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . ' id, filename, mime, byte_size, sha256 FROM music_repository_assets'
            . ($id === null ? '' : ' WHERE id = ?') . ' ORDER BY id LIMIT ?',
    );
    if ($id !== null) {
        $statement->bindValue(1, $id);
    }
    $statement->bindValue($id === null ? 1 : 2, $id === null ? ADMIN_DATABASE_INSPECTOR_PAGE_SIZE : 1, \PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(\PDO::FETCH_ASSOC);
}
