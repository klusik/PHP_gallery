<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/uploads.php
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
 *   2026-09-29
 */

declare(strict_types=1);

namespace Gallery\Services;

use Imagick;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use function Gallery\Core\is_dng_image_path;
use function Gallery\Core\is_supported_image_path;
use function Gallery\Core\normalize_relative_path;
use function Gallery\Core\now_sql;
use function Gallery\Core\path_inside;
use function Gallery\Core\slugify;
use function Gallery\Models\image_model_existing_ids_for_gallery;
use function Gallery\Models\image_model_find_by_path_hash;
use function Gallery\Models\image_model_relative_paths_for_gallery_ids;
use function Gallery\Models\image_model_set_checksums_for_gallery_ids;
use function Gallery\Models\photo_upload_operation_assert_independent;
use function Gallery\Models\photo_upload_operation_commit;
use function Gallery\Models\photo_upload_operation_find;
use function Gallery\Models\photo_upload_operation_registration_transaction;
use function Gallery\Models\photo_upload_operation_stage;

require_once __DIR__ . '/gallery_edit_concurrency.php';

/**
 * Upload service model.
 *
 * This module validates uploaded files, chooses safe target names, stores gallery images, and records the uploaded image IDs. It deliberately keeps thumbnail generation as a separate service concern.
 *
 * @param ?array{name?:list<string>,error?:list<int>,tmp_name?:list<string>,size?:list<int>} $files PHP multi-file upload descriptor.
 * @return list<array{tmp_name:string,name:string,size:int}> Validated image uploads in request order.
 */
function gallery_upload_entries(?array $files): array
{
    if (!$files || empty($files['name']) || !is_array($files['name'])) {
        throw new RuntimeException(t(
            'upload.error.choose_image',
            'Choose at least one image to upload.',
        ));
    }
    // $entries stores an intermediate value used by the surrounding gallery workflow.
    $entries = [];
    foreach ($files['name'] as $index => $name) {
        // $error stores an intermediate value used by the surrounding gallery workflow.
        $error = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(upload_error_message($error));
        }
        // $tmpName stores an intermediate value used by the surrounding gallery workflow.
        $tmpName = (string) ($files['tmp_name'][$index] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            throw new RuntimeException(t(
                'upload.error.file_unavailable',
                'Uploaded file is not available.',
            ));
        }
        // $originalName stores an intermediate value used by the surrounding gallery workflow.
        $originalName = (string) $name;
        gallery_upload_validate_original($tmpName, $originalName);
        $entries[] = [
            'tmp_name' => $tmpName,
            'name' => $originalName,
            'size' => (int) ($files['size'][$index] ?? 0),
        ];
    }
    if (!$entries) {
        throw new RuntimeException(t(
            'upload.error.choose_image',
            'Choose at least one image to upload.',
        ));
    }
    usort($entries, static function (array $left, array $right): int {
        return gallery_upload_entry_order_compare(
            (string) ($left['name'] ?? ''),
            (string) ($right['name'] ?? ''),
        );
    });
    return $entries;
}

/**
 * Check admitted image extensions and media contents for a confined local source.
 * @param string $tmpName Trusted local source after upload or staging admission.
 * @param string $originalName Original display filename used for format selection.
 * @return void Returns after the canonical upload media checks succeed.
 * @throws RuntimeException When the extension or original contents cannot be accepted.
 */
function gallery_upload_validate_original(string $tmpName, string $originalName): void
{
    if (!is_supported_image_path($originalName)) {
        // $message stores an intermediate value used by the surrounding gallery workflow.
        $message = t(
            'upload.error.supported_images_basic',
            'Only JPG, PNG, GIF, and WebP images can be uploaded.',
        );
        if (heic_conversion_supported() && raw_conversion_supported()) {
            // $message stores an intermediate value used by the surrounding gallery workflow.
            $message = t(
                'upload.error.supported_images_heic_dng',
                'Only JPG, PNG, GIF, WebP, HEIC, HEIF, and DNG images can be uploaded.',
            );
        } elseif (heic_conversion_supported()) {
            // $message stores an intermediate value used by the surrounding gallery workflow.
            $message = t(
                'upload.error.supported_images_heic',
                'Only JPG, PNG, GIF, WebP, HEIC, and HEIF images can be uploaded.',
            );
        } elseif (raw_conversion_supported()) {
            // $message stores an intermediate value used by the surrounding gallery workflow.
            $message = t(
                'upload.error.supported_images_dng',
                'Only JPG, PNG, GIF, WebP, and DNG images can be uploaded.',
            );
        }
        throw new RuntimeException(t(
            'upload.error.offending_file',
            '{message} Offending file: {filename}.',
            ['message' => $message, 'filename' => $originalName],
        ));
    }
    if (is_dng_image_path($originalName)) {
        // $dngMetadata stores the readable DNG dimensions reported by Imagick.
        $dngMetadata = dng_image_metadata($tmpName);
        if ($dngMetadata === null) {
            throw new RuntimeException(t(
                'upload.error.dng_decode_failed',
                'One uploaded DNG file could not be decoded by the server.',
            ));
        }
    } else {
        // $info stores an intermediate value used by the surrounding gallery workflow.
        $info = @getimagesize($tmpName);
        if (
            $info === false
            || empty($info['mime'])
            || !str_starts_with((string) $info['mime'], 'image/')
        ) {
            throw new RuntimeException(t(
                'upload.error.invalid_image',
                'One uploaded file is not a valid image.',
            ));
        }
    }
}

/**
 * Compare two uploaded filenames using the same natural order used by the browser.
 *
 * @param string $left Left uploaded filename.
 * @param string $right Right uploaded filename.
 * @return int Sort comparison result.
 */
function gallery_upload_entry_order_compare(string $left, string $right): int
{
    $left = str_replace('\\', '/', trim($left));
    $right = str_replace('\\', '/', trim($right));
    $comparison = strnatcasecmp($left, $right);
    if ($comparison !== 0) {
        return $comparison;
    }
    return strcmp($left, $right);
}

/**
 * Return upload entries when files were provided, or an empty list when the file picker was left empty.
 *
 * @param ?array{name?:list<string>,error?:list<int>,tmp_name?:list<string>,size?:list<int>} $files PHP multi-file upload descriptor.
 * @return list<array{tmp_name:string,name:string,size:int}> Validated image uploads in request order, or an empty list when no files were selected.
 */
function gallery_upload_entries_or_empty(?array $files): array
{
    if (!$files || empty($files['name']) || !is_array($files['name'])) {
        return [];
    }
    foreach ($files['name'] as $index => $name) {
        $error = (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_NO_FILE || (string) $name !== '') {
            return gallery_upload_entries($files);
        }
    }
    return [];
}

/**
 * Return whether this server can decode HEIC or HEIF uploads with Imagick.
 *
 * @return bool True when an Imagick HEIC or HEIF decoder is available.
 */
function heic_conversion_supported(): bool
{
    if (!extension_loaded('imagick') || !class_exists(Imagick::class)) {
        return false;
    }
    try {
        // $formats stores an intermediate value used by the surrounding gallery workflow.
        $formats = Imagick::queryFormats('HEIC');
        if ($formats) {
            return true;
        }
        // $formats stores an intermediate value used by the surrounding gallery workflow.
        $formats = Imagick::queryFormats('HEIF');
        return (bool) $formats;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Return whether this server can decode DNG uploads and write their display masters.
 *
 * @return bool True when the required DNG, WebP, and JPEG delegates are available.
 */
function raw_conversion_supported(): bool
{
    return dng_conversion_supported();
}

/**
 * Return whether one Imagick format delegate is available.
 *
 * @param string $format Format value.
 * @return bool True when the condition matches.
 */
function imagick_format_supported(string $format): bool
{
    if (!extension_loaded('imagick') || !class_exists(Imagick::class)) {
        return false;
    }
    try {
        // $formats stores the formats reported by the installed ImageMagick delegates.
        $formats = Imagick::queryFormats(strtoupper($format));
        return (
            is_array($formats)
                && in_array(
                    strtoupper($format),
                    array_map('strtoupper', $formats),
                    true,
                )
        );
    } catch (Throwable) {
        return false;
    }
}

/**
 * Return whether this server can decode DNG originals and write WebP display masters.
 *
 * @return bool True when the condition matches.
 */
function dng_conversion_supported(): bool
{
    return (
        imagick_format_supported('DNG')
            && imagick_format_supported('WEBP')
            && imagick_format_supported('JPEG')
    );
}

/**
 * Normalize the browser-side upload format preference.
 *
 * @param scalar|array<array-key,mixed>|Stringable|resource|null $value Browser or stored value cast to text before normalization; unsupported cast text uses the historic default.
 * @return 'server_supported'|'phone_jpeg' Canonical picker preference.
 */
function admin_upload_client_format_mode_normalize(mixed $value): string
{
    // $mode stores the submitted or configured upload picker preference.
    $mode = strtolower(trim((string) $value));
    return in_array($mode, ['server_supported', 'phone_jpeg'], true)
        ? $mode
        : 'server_supported';
}

/**
 * Strictly validate one Admin upload source-format preference for reusable setting adapters.
 *
 * Unlike the compatibility normalizer above, this boundary rejects unknown values so a
 * staged settings workflow cannot silently replace malformed input with a default.
 *
 * @param scalar $value Source-format candidate; only server_supported
 *     and phone_jpeg are accepted after trimming and lowercasing.
 * @return string Canonical supported mode.
 */
function admin_upload_client_format_mode_validate(mixed $value): string
{
    if (!is_scalar($value)) {
        throw new InvalidArgumentException(
            'Invalid upload source format mode.',
        );
    }
    $mode = strtolower(trim((string) $value));
    if (!in_array($mode, ['server_supported', 'phone_jpeg'], true)) {
        throw new InvalidArgumentException(
            'Invalid upload source format mode.',
        );
    }
    return $mode;
}

/**
 * Persist one strictly validated Admin upload source-format preference.
 *
 * @param scalar $value Candidate source-format mode; validation accepts only scalar values whose trimmed lowercase text is supported.
 * @return 'server_supported'|'phone_jpeg' Persisted canonical mode.
 */
function save_admin_upload_client_format_mode(mixed $value): string
{
    $mode = admin_upload_client_format_mode_validate($value);
    set_app_setting('admin_upload_client_format_mode', $mode);
    return $mode;
}

/**
 * Strictly normalize the upload-time automatic rename preference.
 *
 * @param bool|int|string $value Boolean, integer 0 or 1, or string 0 or 1 checkbox
 *     value; all other values are rejected.
 * @return string Canonical 1 or 0 value.
 */
function admin_upload_auto_rename_setting_normalize(mixed $value): string
{
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_int($value) && ($value === 0 || $value === 1)) {
        return (string) $value;
    }
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '0' || $value === '1') {
            return $value;
        }
    }
    throw new InvalidArgumentException(
        'Invalid automatic upload rename value.',
    );
}

/**
 * Persist one strictly normalized upload-time automatic rename preference.
 *
 * @param bool|int|string $value Checkbox value; only booleans and exact 0/1 integer or string forms are accepted.
 * @return '0'|'1' Persisted canonical checkbox value.
 */
function save_admin_upload_auto_rename_setting(mixed $value): string
{
    $normalized = admin_upload_auto_rename_setting_normalize($value);
    set_admin_upload_auto_rename_enabled($normalized === '1');
    return $normalized;
}

/**
 * Return the browser-side upload format preference.
 *
 * server_supported keeps the historic picker behavior. phone_jpeg asks mobile
 * browsers for browser-ready image formats and intentionally avoids RAW/DNG.
 *
 * @return string Text result for the caller.
 */
function admin_upload_client_format_mode(): string
{
    return admin_upload_client_format_mode_normalize(app_setting(
        'admin_upload_client_format_mode',
        'server_supported',
    ));
}

/**
 * Return whether newly uploaded gallery images should be renamed immediately after scan.
 *
 * The default is intentionally enabled so fresh uploads follow the same deterministic
 * filename policy as the manual media renamer without requiring extra admin action.
 *
 * @return bool True when the condition matches.
 */
function admin_upload_auto_rename_enabled(): bool
{
    return app_setting('admin_upload_auto_rename_enabled', '1') !== '0';
}

/**
 * Persist the upload-time auto-rename preference.
 *
 * @param bool $enabled Enabled flag.
 * @return void
 */
function set_admin_upload_auto_rename_enabled(bool $enabled): void
{
    set_app_setting('admin_upload_auto_rename_enabled', $enabled ? '1' : '0');
}

/**
 * Build the upload accept attribute for the selected browser-side format policy.
 *
 * @param string $mode Mode value.
 * @param bool $heicSupported Heic supported value.
 * @param bool $rawSupported Raw supported value.
 * @return string Text result for the caller.
 */
function admin_upload_accept_value_for_mode(
    string $mode,
    bool $heicSupported,
    bool $rawSupported,
): string {
    // $normalizedMode stores the safe policy value used for the accept list.
    $normalizedMode = admin_upload_client_format_mode_normalize($mode);
    if ($normalizedMode === 'phone_jpeg') {
        return implode(',', [
            'image/jpeg',
            '.jpg',
            '.jpeg',
            'image/png',
            '.png',
            'image/webp',
            '.webp',
            'image/gif',
            '.gif',
        ]);
    }

    // $acceptTypes stores the historic upload picker capability list.
    $acceptTypes = ['.jpg', '.jpeg', '.png', '.gif', '.webp'];
    if ($heicSupported) {
        $acceptTypes[] = '.heic';
        $acceptTypes[] = '.heif';
    }
    if ($rawSupported) {
        $acceptTypes[] = '.dng';
    }
    $acceptTypes[] = 'image/*';
    return implode(',', $acceptTypes);
}

/**
 * Return whether this server can use an embedded DNG JPEG preview as a derivative source.
 *
 * @return bool True when the condition matches.
 */
function dng_embedded_preview_supported(): bool
{
    // $imagickPreviewSupported stores whether Imagick can decode JPEG previews and write WebP derivatives.
    $imagickPreviewSupported =
        imagick_format_supported('JPEG') && imagick_format_supported('WEBP');
    // $gdPreviewSupported stores whether GD can decode JPEG previews and write WebP derivatives.
    $gdPreviewSupported =
        extension_loaded('gd')
        && function_exists('imagecreatefromjpeg')
        && function_exists('imagewebp');
    return $imagickPreviewSupported || $gdPreviewSupported;
}

/**
 * Read one unsigned 16-bit TIFF value from a binary string.
 *
 * @param string $data Input data.
 * @param int $offset Starting offset.
 * @param string $endian Endian value.
 * @return ?int Integer result for the caller.
 */
function dng_tiff_uint16(string $data, int $offset, string $endian): ?int
{
    if ($offset < 0 || ($offset + 2) > strlen($data)) {
        return null;
    }
    // $format stores the unpack format for this file byte order.
    $format = $endian === 'II' ? 'v' : 'n';
    // $value stores the decoded integer value.
    $value = unpack($format, substr($data, $offset, 2));
    return is_array($value) ? (int) $value[1] : null;
}

/**
 * Read one unsigned 32-bit TIFF value from a binary string.
 *
 * @param string $data Input data.
 * @param int $offset Starting offset.
 * @param string $endian Endian value.
 * @return ?int Integer result for the caller.
 */
function dng_tiff_uint32(string $data, int $offset, string $endian): ?int
{
    if ($offset < 0 || ($offset + 4) > strlen($data)) {
        return null;
    }
    // $format stores the unpack format for this file byte order.
    $format = $endian === 'II' ? 'V' : 'N';
    // $value stores the decoded integer value.
    $value = unpack($format, substr($data, $offset, 4));
    return is_array($value) ? (int) $value[1] : null;
}

/**
 * Return the byte width for a TIFF field type.
 *
 * @param int $type Type value.
 * @return int Integer result for the caller.
 */
function dng_tiff_type_size(int $type): int
{
    return match ($type) {
        1, 2, 6, 7 => 1,
        3, 8 => 2,
        4, 9, 11 => 4,
        5, 10, 12 => 8,
        default => 0,
    };
}

/**
 * Read unsigned SHORT or LONG values from a TIFF IFD entry.
 *
 * @param string $data Input data.
 * @param int $entryOffset Entry offset value.
 * @param string $endian Endian value.
 * @param int $type Type value.
 * @param int $count Count value.
 * @param int $valueOffset Value offset value.
 * @return list<int> Decoded unsigned SHORT or LONG values in TIFF entry order.
 */
function dng_tiff_entry_values(
    string $data,
    int $entryOffset,
    string $endian,
    int $type,
    int $count,
    int $valueOffset,
): array {
    // $typeSize stores the byte length of one TIFF value for this entry.
    $typeSize = dng_tiff_type_size($type);
    if ($typeSize <= 0 || $count <= 0 || $count > 64) {
        return [];
    }
    // $totalSize stores the combined byte length of all values in this entry.
    $totalSize = $typeSize * $count;
    // $dataOffset stores the in-entry value area or an external value offset.
    $dataOffset = $totalSize <= 4 ? $entryOffset + 8 : $valueOffset;
    // $values stores the decoded values.
    $values = [];
    for ($index = 0; $index < $count; $index++) {
        // $offset stores the byte position for the current value.
        $offset = $dataOffset + ($index * $typeSize);
        if ($type === 3) {
            $value = dng_tiff_uint16($data, $offset, $endian);
        } elseif ($type === 4) {
            $value = dng_tiff_uint32($data, $offset, $endian);
        } else {
            continue;
        }
        if ($value !== null) {
            $values[] = $value;
        }
    }
    return $values;
}

/**
 * Find embedded JPEG preview byte ranges inside a DNG/TIFF container.
 *
 * @param string $data Input data.
 * @return list<array{offset:int,length:int,source:string}> Candidate JPEG
 *     byte ranges in the DNG/TIFF container.
 */
function dng_embedded_jpeg_candidates(string $data): array
{
    if (strlen($data) < 8) {
        return [];
    }
    // $endian stores the TIFF byte order marker.
    $endian = substr($data, 0, 2);
    if (!in_array($endian, ['II', 'MM'], true)) {
        return [];
    }
    // $magic stores the TIFF magic value.
    $magic = dng_tiff_uint16($data, 2, $endian);
    if ($magic !== 42) {
        return [];
    }
    // $firstIfdOffset stores the byte offset of the first image file directory.
    $firstIfdOffset = dng_tiff_uint32($data, 4, $endian);
    if ($firstIfdOffset === null || $firstIfdOffset <= 0) {
        return [];
    }

    // $queue stores IFD offsets waiting to be inspected.
    $queue = [$firstIfdOffset];
    // $visited stores IFD offsets already inspected.
    $visited = [];
    // $candidates stores validated JPEG preview ranges.
    $candidates = [];
    // $fileLength stores the total byte length for range validation.
    $fileLength = strlen($data);

    while ($queue) {
        // $ifdOffset stores the current IFD byte offset.
        $ifdOffset = array_shift($queue);
        if (
            !is_int($ifdOffset)
            || $ifdOffset <= 0
            || isset($visited[$ifdOffset])
            || ($ifdOffset + 2) > $fileLength
        ) {
            continue;
        }
        $visited[$ifdOffset] = true;
        // $entryCount stores the number of entries in this IFD.
        $entryCount = dng_tiff_uint16($data, $ifdOffset, $endian);
        if ($entryCount === null || $entryCount <= 0 || $entryCount > 2048) {
            continue;
        }
        // $jpegOffset stores the JPEGInterchangeFormat offset, when present.
        $jpegOffset = null;
        // $jpegLength stores the JPEGInterchangeFormatLength value, when present.
        $jpegLength = null;

        for ($index = 0; $index < $entryCount; $index++) {
            // $entryOffset stores the byte offset of this 12-byte IFD entry.
            $entryOffset = $ifdOffset + 2 + ($index * 12);
            if (($entryOffset + 12) > $fileLength) {
                break;
            }
            // $tag stores the TIFF tag identifier.
            $tag = dng_tiff_uint16($data, $entryOffset, $endian);
            // $type stores the TIFF entry type.
            $type = dng_tiff_uint16($data, $entryOffset + 2, $endian);
            // $count stores the TIFF entry item count.
            $count = dng_tiff_uint32($data, $entryOffset + 4, $endian);
            // $valueOffset stores either the inline value or an offset to the value array.
            $valueOffset = dng_tiff_uint32($data, $entryOffset + 8, $endian);
            if (
                $tag === null
                || $type === null
                || $count === null
                || $valueOffset === null
            ) {
                continue;
            }
            if ($tag === 0x0201) {
                $values = dng_tiff_entry_values(
                    $data,
                    $entryOffset,
                    $endian,
                    $type,
                    $count,
                    $valueOffset,
                );
                $jpegOffset = $values[0] ?? null;
            } elseif ($tag === 0x0202) {
                $values = dng_tiff_entry_values(
                    $data,
                    $entryOffset,
                    $endian,
                    $type,
                    $count,
                    $valueOffset,
                );
                $jpegLength = $values[0] ?? null;
            } elseif ($tag === 0x014A) {
                $values = dng_tiff_entry_values(
                    $data,
                    $entryOffset,
                    $endian,
                    $type,
                    $count,
                    $valueOffset,
                );
                foreach ($values as $subIfdOffset) {
                    if ($subIfdOffset > 0 && !isset($visited[$subIfdOffset])) {
                        $queue[] = $subIfdOffset;
                    }
                }
            }
        }

        if (
            is_int($jpegOffset)
            && is_int($jpegLength)
            && $jpegOffset > 0
            && $jpegLength > 32
            && ($jpegOffset + $jpegLength) <= $fileLength
        ) {
            if (substr($data, $jpegOffset, 2) === "\xFF\xD8") {
                $candidates[] = [
                    'offset' => $jpegOffset,
                    'length' => $jpegLength,
                    'source' => 'tiff_ifd',
                ];
            }
        }

        // $nextOffsetPosition stores the 4-byte pointer after the current IFD entries.
        $nextOffsetPosition = $ifdOffset + 2 + ($entryCount * 12);
        $nextIfdOffset = dng_tiff_uint32($data, $nextOffsetPosition, $endian);
        if (
            is_int($nextIfdOffset)
            && $nextIfdOffset > 0
            && !isset($visited[$nextIfdOffset])
        ) {
            $queue[] = $nextIfdOffset;
        }
    }

    usort(
        $candidates,
        static fn(array $left, array $right): int => (
            $right['length'] <=> $left['length']
        ),
    );
    return $candidates;
}

/**
 * Return the first JPEG start-of-frame marker that determines decoder compatibility.
 *
 * @param string $jpeg Jpeg value.
 * @return ?int Integer result for the caller.
 */
function dng_jpeg_sof_marker(string $jpeg): ?int
{
    // $length stores the JPEG byte length used for marker bounds checks.
    $length = strlen($jpeg);
    if ($length < 4 || substr($jpeg, 0, 2) !== "\xFF\xD8") {
        return null;
    }
    // $offset stores the current marker search position after SOI.
    $offset = 2;
    while (($offset + 3) < $length) {
        if ($jpeg[$offset] !== "\xFF") {
            $offset++;
            continue;
        }
        while ($offset < $length && $jpeg[$offset] === "\xFF") {
            $offset++;
        }
        if ($offset >= $length) {
            return null;
        }
        // $marker stores the marker byte after one or more marker prefixes.
        $marker = ord($jpeg[$offset]);
        $offset++;
        if ($marker === 0xD9 || $marker === 0xDA) {
            return null;
        }
        if ($marker >= 0xD0 && $marker <= 0xD7) {
            continue;
        }
        if ($marker === 0x01) {
            continue;
        }
        if (($offset + 2) > $length) {
            return null;
        }
        // $segmentLength stores the marker segment length including the two length bytes.
        $segmentLength = unpack('n', substr($jpeg, $offset, 2))[1] ?? 0;
        if ($segmentLength < 2 || ($offset + $segmentLength) > $length) {
            return null;
        }
        if (in_array(
            $marker,
            [
                0xC0,
                0xC1,
                0xC2,
                0xC3,
                0xC5,
                0xC6,
                0xC7,
                0xC9,
                0xCA,
                0xCB,
                0xCD,
                0xCE,
                0xCF,
            ],
            true,
        )) {
            return $marker;
        }
        $offset += $segmentLength;
    }
    return null;
}

/**
 * Return whether a JPEG candidate is suitable for browser display derivative generation.
 *
 * @param string $jpeg Jpeg value.
 * @return bool True when the condition matches.
 */
function dng_jpeg_preview_candidate_is_safe(string $jpeg): bool
{
    // $sofMarker stores the JPEG coding process marker.
    $sofMarker = dng_jpeg_sof_marker($jpeg);
    if ($sofMarker === null) {
        return false;
    }
    // GD and most browser-facing pipelines reliably handle baseline, extended sequential, and progressive JPEG.
    // Apple ProRAW may also contain lossless JPEG-coded raw strips using SOF3, which must not be treated as previews.
    if (!in_array($sofMarker, [0xC0, 0xC1, 0xC2], true)) {
        return false;
    }
    return @getimagesizefromstring($jpeg) !== false;
}

/**
 * Find JPEG preview byte ranges by scanning for JPEG markers.
 *
 * @param string $data Input data.
 * @return list<array{offset:int,length:int,source:string}> Candidate JPEG
 *     byte ranges found by marker scanning.
 */
function dng_jpeg_signature_candidates(string $data): array
{
    // $candidates stores marker-derived JPEG ranges.
    $candidates = [];
    // $offset stores the current search position.
    $offset = 0;
    while (($start = strpos($data, "\xFF\xD8", $offset)) !== false) {
        // $end stores the first JPEG end marker after the start marker.
        $end = strpos($data, "\xFF\xD9", $start + 2);
        if ($end === false) {
            break;
        }
        // $length stores the candidate byte length including the end marker.
        $length = $end + 2 - $start;
        if ($length > 1024) {
            $candidates[] = [
                'offset' => $start,
                'length' => $length,
                'source' => 'marker_scan',
            ];
        }
        $offset = $end + 2;
    }
    usort(
        $candidates,
        static fn(array $left, array $right): int => (
            $right['length'] <=> $left['length']
        ),
    );
    return $candidates;
}

/**
 * Extract the largest readable embedded JPEG preview from a DNG file.
 *
 * @param string $sourcePath Source filesystem path.
 * @param string $targetPath Target filesystem path.
 * @return bool True when the condition matches.
 */
function dng_extract_embedded_jpeg_preview(
    string $sourcePath,
    string $targetPath,
): bool {
    if (!is_file($sourcePath)) {
        return false;
    }
    // $fileSize stores the source size so the fallback does not load extreme files into memory.
    $fileSize = filesize($sourcePath) ?: 0;
    if ($fileSize <= 0 || $fileSize > (220 * 1024 * 1024)) {
        return false;
    }
    // $data stores the DNG/TIFF bytes for preview extraction.
    $data = @file_get_contents($sourcePath);
    if (!is_string($data) || $data === '') {
        return false;
    }
    // $candidates stores TIFF-declared previews first, then marker-derived fallbacks.
    $candidates = array_merge(
        dng_embedded_jpeg_candidates($data),
        dng_jpeg_signature_candidates($data),
    );
    foreach ($candidates as $candidate) {
        // $jpeg stores one candidate preview image.
        $jpeg = substr(
            $data,
            (int) $candidate['offset'],
            (int) $candidate['length'],
        );
        if (substr($jpeg, 0, 2) !== "\xFF\xD8") {
            continue;
        }
        if (!dng_jpeg_preview_candidate_is_safe($jpeg)) {
            continue;
        }
        if (
            @file_put_contents($targetPath, $jpeg) !== false
            && is_file($targetPath)
        ) {
            return true;
        }
    }
    return false;
}

/**
 * Read dimensions from an embedded DNG preview if RAW decoding is unavailable.
 *
 * @param string $path Filesystem path.
 * @return array{width:int,height:int,mime:string}|null Structured result data for the caller.
 */
function dng_embedded_preview_metadata(string $path): ?array
{
    // $temporaryPath stores the extracted preview while its dimensions are read.
    $temporaryPath = tempnam(sys_get_temp_dir(), 'php_gallery_dng_preview_');
    if ($temporaryPath === false) {
        return null;
    }
    try {
        if (!dng_extract_embedded_jpeg_preview($path, $temporaryPath)) {
            @unlink($temporaryPath);
            return null;
        }
        // $info stores the embedded preview dimensions.
        $info = @getimagesize($temporaryPath);
        @unlink($temporaryPath);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return null;
        }
        return [
            'width' => (int) $info[0],
            'height' => (int) $info[1],
            'mime' => 'image/x-adobe-dng',
        ];
    } catch (Throwable) {
        @unlink($temporaryPath);
        return null;
    }
}

/**
 * Read basic dimensions for a DNG file without treating browser display support as available.
 *
 * @param string $path Filesystem path.
 * @return array{width:int,height:int,mime:string}|null Structured result data for the caller.
 */
function dng_image_metadata(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }

    if (dng_conversion_supported()) {
        // $image stores the Imagick probe so it can be cleared after reading dimensions.
        $image = null;
        try {
            $image = new Imagick();
            $image->pingImage($path);
            // $width stores the DNG pixel width reported by ImageMagick.
            $width = (int) $image->getImageWidth();
            // $height stores the DNG pixel height reported by ImageMagick.
            $height = (int) $image->getImageHeight();
            $image->clear();
            $image->destroy();
            if ($width > 0 && $height > 0) {
                return [
                    'width' => $width,
                    'height' => $height,
                    'mime' => 'image/x-adobe-dng',
                ];
            }
        } catch (Throwable) {
            if ($image instanceof Imagick) {
                $image->clear();
                $image->destroy();
            }
        }
    }

    return dng_embedded_preview_supported()
        ? dng_embedded_preview_metadata($path)
        : null;
}

/**
 * Return the localized message for a PHP upload error code.
 *
 * @param int $error PHP upload error code.
 * @return string Localized human-readable upload error message.
 */
function upload_error_message(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => t(
            'upload.error.too_large_server',
            'An uploaded file is larger than the server allows.',
        ),
        UPLOAD_ERR_PARTIAL => t(
            'upload.error.partial',
            'An uploaded file was only partially received.',
        ),
        UPLOAD_ERR_NO_TMP_DIR => t(
            'upload.error.no_temp_dir',
            'The server has no temporary upload directory.',
        ),
        UPLOAD_ERR_CANT_WRITE => t(
            'upload.error.cannot_write',
            'The server could not write an uploaded file.',
        ),
        UPLOAD_ERR_EXTENSION => t(
            'upload.error.extension_stopped',
            'A PHP extension stopped the upload.',
        ),
        default => t('upload.error.generic', 'Upload failed.'),
    };
}

/**
 * Convert an uploaded filename to a safe slug while retaining its extension.
 *
 * @param string $name Original uploaded filename.
 * @return string Slugified basename with the original extension, lowercased.
 */
function safe_uploaded_image_filename(string $name): string
{
    // $extension stores an intermediate value used by the surrounding gallery workflow.
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    // $base stores an intermediate value used by the surrounding gallery workflow.
    $base = pathinfo($name, PATHINFO_FILENAME);
    return slugify($base) . '.' . $extension;
}

/**
 * Choose an unused safe filename and absolute target path inside a gallery.
 *
 * @param array<string,mixed> $gallery Gallery row containing its folder_path and id.
 * @param string $filename Original or prepared upload filename.
 * @return array{0:string,1:string} Unique stored filename and its absolute gallery target path.
 */
function unique_gallery_upload_target(array $gallery, string $filename): array
{
    // $galleryRoot stores an intermediate value used by the surrounding gallery workflow.
    $galleryRoot = gallery_abs_path((string) $gallery['folder_path']);
    // $safeName stores an intermediate value used by the surrounding gallery workflow.
    $safeName = safe_uploaded_image_filename($filename);
    // $base stores an intermediate value used by the surrounding gallery workflow.
    $base = pathinfo($safeName, PATHINFO_FILENAME);
    // $extension stores an intermediate value used by the surrounding gallery workflow.
    $extension = pathinfo($safeName, PATHINFO_EXTENSION);
    // $candidate stores an intermediate value used by the surrounding gallery workflow.
    $candidate = $safeName;
    // $counter stores an intermediate value used by the surrounding gallery workflow.
    $counter = 2;
    while (
        file_exists($galleryRoot . DIRECTORY_SEPARATOR . $candidate)
        || find_image_by_path((int) $gallery['id'], $candidate)
    ) {
        // $candidate stores an intermediate value used by the surrounding gallery workflow.
        $candidate = $base . '-' . $counter . '.' . $extension;
        $counter++;
    }
    return [$candidate, $galleryRoot . DIRECTORY_SEPARATOR . $candidate];
}

/**
 * Return a readable byte count for server-side upload progress events.
 *
 * @param int $bytes Byte count value.
 * @return string Text result for the caller.
 */
function gallery_upload_format_bytes(int $bytes): string
{
    $bytes = max(0, $bytes);
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    $unitIndex = 0;
    while ($value >= 1024 && $unitIndex < (count($units) - 1)) {
        $value /= 1024;
        $unitIndex++;
    }
    $decimals = $value >= 100 || $unitIndex === 0 ? 0 : 1;
    return number_format($value, $decimals, '.', '') . ' ' . $units[$unitIndex];
}

/**
 * Create one upload progress event for the browser mini log.
 *
 * @param float $startedAt Request start timestamp.
 * @param string $message Event message.
 * @param array<string,mixed> $context Optional event details for the browser
 *     mini log.
 * @return array{time:string,elapsed_ms:int,message:string,context:array<string,mixed>} Timestamped progress event for the browser mini log.
 */
function gallery_upload_progress_event(
    float $startedAt,
    string $message,
    array $context = [],
): array {
    return [
        'time' => date('H:i:s'),
        'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        'message' => $message,
        'context' => $context,
    ];
}

/**
 * Store and register classic upload originals under reentrant global writer ownership.
 *
 * @param int $galleryId Destination gallery reloaded after writer acquisition.
 * @param list<array{name:string,tmp_name:string,size?:int,type?:string,error?:int}> $entries Validated temporary upload entries in original request order.
 * @param bool|null $renameOnUpload Explicit rename preference, or null for the stored domain policy.
 * @param callable():bool|null $authorizeBeforeStore Optional delegated authority
 *     and target check run after acquiring the writer lease; null preserves the
 *     established caller's existing authorization behavior.
 * @param callable(array{uploaded:int,filenames:list<string>,image_ids:list<int>,scanned:int,scan_failed_filenames:list<string>,renamed:int,rename_warnings:list<string>,rename_failures:list<string>,upload_events:list<array{time:string,elapsed_ms:int,message:string,context:array<string,mixed>}>,delegated_receipts?:array<int,array{root:string,root_dev:int,root_ino:int,directory:string,directory_dev:int,directory_ino:int,dev:int,ino:int,size:int,mtime:int}>}):void|null $afterStore
 *     Optional post-store work held under the same writer lease; null retains
 *     established caller behavior. A failure occurs after a possible write.
 * @param bool $requireFreshRegistration Require internal delegated registration evidence; false preserves the legacy upload path.
 * @param callable(string):bool|null $verifyWriterOwnership Verify both delegated leases using the actual global lock name; null is valid only for legacy.
 * @return array{uploaded:int,filenames:list<string>,image_ids:list<int>,scanned:int,scan_failed_filenames:list<string>,renamed:int,rename_warnings:list<string>,rename_failures:list<string>,upload_events:list<array{time:string,elapsed_ms:int,message:string,context:array<string,mixed>}>,delegated_receipts?:array<int,array{root:string,root_dev:int,root_ino:int,directory:string,directory_dev:int,directory_ino:int,dev:int,ino:int,size:int,mtime:int}>} Stored/scanned identities and internal delegated evidence.
 * @throws RuntimeException When the delegated check refuses the write.
 */
function store_uploaded_gallery_images(
    int $galleryId,
    array $entries,
    ?bool $renameOnUpload = null,
    ?callable $authorizeBeforeStore = null,
    ?callable $afterStore = null,
    bool $requireFreshRegistration = false,
    ?callable $verifyWriterOwnership = null,
): array {
    $writerLock = gallery_edit_writer_begin();
    try {
        // The target may have changed while waiting for the writer lease.
        if ($authorizeBeforeStore !== null && !$authorizeBeforeStore()) {
            throw new RuntimeException('Upload authority is unavailable.');
        }
        if ($requireFreshRegistration && ($verifyWriterOwnership === null
            || !$verifyWriterOwnership($writerLock))) {
            throw new RuntimeException('Upload ownership is unavailable.');
        }
        $stored = store_uploaded_gallery_images_owned(
            $galleryId,
            $entries,
            $renameOnUpload,
            $requireFreshRegistration,
        );
        if ($afterStore !== null) {
            $afterStore($stored);
        }
        if ($requireFreshRegistration && ($verifyWriterOwnership === null
            || !$verifyWriterOwnership($writerLock))) {
            throw new RuntimeException('Upload ownership is unavailable.');
        }
        return $stored;
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Observe the canonical root and target directory without redirected components.
 *
 * @param string $galleryPath Normalized gallery-root-relative directory.
 * @return array{root:string,root_dev:int,root_ino:int,directory:string,directory_dev:int,directory_ino:int} Observed root and target directory identity.
 * @throws RuntimeException When the directory identity is uncertain.
 */
function gallery_upload_delegated_directory_identity(string $galleryPath): array
{
    $root = realpath(galleries_root());
    if (!is_string($root) || !is_dir($root)
        || $galleryPath === ''
        || normalize_relative_path($galleryPath) !== $galleryPath) {
        throw new RuntimeException('Uploaded image identity is unavailable.');
    }
    $rootStat = @lstat($root);
    if (!is_array($rootStat) || ($rootStat['ino'] ?? 0) <= 0
        || !isset($rootStat['dev'])) {
        throw new RuntimeException('Uploaded image root is unavailable.');
    }
    $directory = $root;
    foreach (explode('/', $galleryPath) as $segment) {
        $directory .= DIRECTORY_SEPARATOR . $segment;
        clearstatcache(true, $directory);
        if (is_link($directory) || !is_dir($directory)
            || realpath($directory) !== $directory) {
            throw new RuntimeException('Uploaded image directory is unavailable.');
        }
    }
    $directoryStat = @lstat($directory);
    if (!is_array($directoryStat) || ($directoryStat['ino'] ?? 0) <= 0
        || !isset($directoryStat['dev'])) {
        throw new RuntimeException('Uploaded image directory is unavailable.');
    }
    clearstatcache(true, $root);
    clearstatcache(true, $directory);
    $rootAfter = @lstat($root);
    $directoryAfter = @lstat($directory);
    if (!is_array($rootAfter) || !is_array($directoryAfter)
        || realpath(galleries_root()) !== $root || is_link($directory)
        || realpath($directory) !== $directory
        || $rootAfter['dev'] !== $rootStat['dev'] || $rootAfter['ino'] !== $rootStat['ino']
        || $directoryAfter['dev'] !== $directoryStat['dev']
        || $directoryAfter['ino'] !== $directoryStat['ino']) {
        throw new RuntimeException('Uploaded image directory changed.');
    }
    return [
        'root' => $root, 'root_dev' => $rootStat['dev'], 'root_ino' => $rootStat['ino'],
        'directory' => $directory, 'directory_dev' => $directoryStat['dev'],
        'directory_ino' => $directoryStat['ino'],
    ];
}

/**
 * Observe one direct uploaded file without following a redirected leaf.
 *
 * @param string $galleryPath Normalized gallery-root-relative directory.
 * @param string $relativePath Exact direct normalized original filename.
 * @return array{root:string,root_dev:int,root_ino:int,directory:string,directory_dev:int,directory_ino:int,dev:int,ino:int,size:int,mtime:int} Observed root, directory and regular single-link file identity.
 * @throws RuntimeException When the path or its file identity is uncertain.
 */
function gallery_upload_delegated_file_identity(
    string $galleryPath,
    string $relativePath,
): array {
    if ($relativePath === ''
        || normalize_relative_path($relativePath) !== $relativePath
        || str_contains($relativePath, '/')) {
        throw new RuntimeException('Uploaded image identity is unavailable.');
    }
    $directory = gallery_upload_delegated_directory_identity($galleryPath);
    $path = $directory['directory'] . DIRECTORY_SEPARATOR . $relativePath;
    clearstatcache(true, $path);
    $stat = @lstat($path);
    // POSIX mode type bits identify a regular file, independently of permissions.
    if (!is_array($stat) || is_link($path) || realpath($path) !== $path
        || ($stat['mode'] & 0170000) !== 0100000
        || ($stat['ino'] ?? 0) <= 0 || ($stat['nlink'] ?? 0) !== 1
        || !isset($stat['dev'], $stat['size'], $stat['mtime'])
        || gallery_upload_delegated_directory_identity($galleryPath) !== $directory) {
        throw new RuntimeException('Uploaded image identity is unavailable.');
    }
    return $directory + [
        'dev' => $stat['dev'], 'ino' => $stat['ino'],
        'size' => $stat['size'], 'mtime' => $stat['mtime'],
    ];
}

/**
 * Store and scan originals while the caller retains the global gallery writer lease.
 *
 * @param int $galleryId Existing target gallery identity.
 * @param list<array<string,mixed>> $entries Validated temporary upload entries.
 * @param bool|null $renameOnUpload Explicit rename preference, or the domain default.
 * @param bool $requireFreshRegistration Capture delegated-only per-file registration evidence.
 * @return array{uploaded:int,filenames:list<string>,image_ids:list<int>,scanned:int,scan_failed_filenames:list<string>,renamed:int,rename_warnings:list<string>,rename_failures:list<string>,upload_events:list<array{time:string,elapsed_ms:int,message:string,context:array<string,mixed>}>,delegated_receipts?:array<int,array{root:string,root_dev:int,root_ino:int,directory:string,directory_dev:int,directory_ino:int,dev:int,ino:int,size:int,mtime:int}>} Stable image identities and optional internal delegated evidence.
 * @internal Call only through store_uploaded_gallery_images(), including nested editor/upload use.
 */
function store_uploaded_gallery_images_owned(
    int $galleryId,
    array $entries,
    ?bool $renameOnUpload = null,
    bool $requireFreshRegistration = false,
): array {
    $startedAt = microtime(true);
    $events = [gallery_upload_progress_event(
        $startedAt,
        'PHP accepted classic upload request with '
            . count($entries)
            . ' file entr'
            . (count($entries) === 1 ? 'y' : 'ies')
            . '.',
    )];
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = find_gallery($galleryId, true);
    if (!$gallery) {
        throw new RuntimeException(t(
            'gallery.error.not_found',
            'Gallery not found.',
        ));
    }
    mutation_schema_assert_available(
        upload_ingestion_schema_status(),
        'upload.store_gallery_images',
        'Image upload requires the current gallery/image database schema. Run pending migrations first.',
        'Image upload is temporarily unavailable because the required database schema could not be verified. No uploaded file was moved into the gallery.',
    );
    thumbnail_metadata_preflight_write_schema(
        'upload.thumbnail_metadata_preflight',
    );
    // $galleryRoot stores an intermediate value used by the surrounding gallery workflow.
    $galleryRoot = gallery_abs_path((string) $gallery['folder_path']);
    if (!is_dir($galleryRoot) || !is_writable($galleryRoot)) {
        throw new RuntimeException(t(
            'gallery.error.folder_not_writable',
            'Gallery folder is not writable.',
        ));
    }

    // $stored stores the temporary safe filenames first used to accept the uploaded originals.
    $stored = [];
    $uploadProofs = [];
    $storedBytes = 0;
    foreach ($entries as $entry) {
        [$filename, $target] = unique_gallery_upload_target(
            $gallery,
            (string) $entry['name'],
        );
        if ($requireFreshRegistration) {
            $directoryProof = gallery_upload_delegated_directory_identity(
                (string) $gallery['folder_path'],
            );
            if (realpath(dirname($target)) !== $directoryProof['directory']) {
                throw new RuntimeException('Uploaded image directory changed.');
            }
            if (uploaded_gallery_image_row_by_path($galleryId, $filename) !== null) {
                throw new RuntimeException('Uploaded image target is unavailable.');
            }
            clearstatcache(true, (string) $entry['tmp_name']);
            $sourceSize = @filesize((string) $entry['tmp_name']);
            if (!is_int($sourceSize) || $sourceSize < 0) {
                throw new RuntimeException('Uploaded image source is unavailable.');
            }
        }
        if (!move_uploaded_file((string) $entry['tmp_name'], $target)) {
            throw new RuntimeException(t(
                'upload.error.store_image_failed',
                'Could not store uploaded image.',
            ));
        }
        $stored[] = $filename;
        if ($requireFreshRegistration) {
            $proof = gallery_upload_delegated_file_identity(
                (string) $gallery['folder_path'], $filename,
            );
            if ($proof['size'] !== $sourceSize
                || array_intersect_key($proof, $directoryProof) !== $directoryProof) {
                throw new RuntimeException('Uploaded image source is unavailable.');
            }
            $uploadProofs[$filename] = $proof;
        }
        $storedBytes += is_file($target)
            ? (int) (@filesize($target) ?: 0)
            : (int) ($entry['size'] ?? 0);
    }
    // $uploadedCount stores the number of files accepted on disk before optional renaming changes filenames.
    $uploadedCount = count($stored);
    $events[] = gallery_upload_progress_event(
        $startedAt,
        'Moved uploaded source file(s) into the gallery folder, '
            . $uploadedCount
            . ' file(s), '
            . gallery_upload_format_bytes($storedBytes)
            . '.',
    );

    // $changed stores source rows reconciled for the files accepted in this request only.
    $createdRows = $requireFreshRegistration ? [] : null;
    if ($requireFreshRegistration && !function_exists(
        'Gallery\\Services\\scan_gallery_selected_uploaded_images',
    )) {
        throw new RuntimeException('Uploaded image registration is unavailable.');
    }
    $changed = function_exists(
        'Gallery\Services\scan_gallery_selected_uploaded_images',
    )
        ? ($requireFreshRegistration
            ? scan_gallery_selected_uploaded_images($galleryId, $stored, [], $createdRows)
            : scan_gallery_selected_uploaded_images($galleryId, $stored))
        : scan_gallery_images($galleryId);
    $events[] = gallery_upload_progress_event(
        $startedAt,
        'Indexed uploaded source file(s) in the database, changed rows: '
            . $changed
            . '.',
    );
    // $imageIds stores image records created or refreshed for the files accepted in this request.
    $imageIds = uploaded_gallery_image_ids($galleryId, $stored);
    // $scanFailedFilenames stores files that reached disk but were not imported as gallery image rows.
    $scanFailedFilenames = gallery_upload_scan_failed_filenames(
        $galleryId,
        $stored,
    );
    $receipts = [];
    if ($requireFreshRegistration) {
        foreach ($stored as $filename) {
            $createdId = $createdRows[$filename] ?? null;
            if (!is_int($createdId) || $createdId <= 0
                || !isset($uploadProofs[$filename]) || isset($receipts[$createdId])) {
                throw new RuntimeException('Uploaded image registration is unavailable.');
            }
            $receipts[$createdId] = $uploadProofs[$filename];
        }
    }
    // $renameResult stores the optional media-renamer execution summary for this upload batch.
    $renameResult = null;

    if (($renameOnUpload ?? admin_upload_auto_rename_enabled()) && $imageIds) {
        $events[] = gallery_upload_progress_event(
            $startedAt,
            'Auto-renaming uploaded image rows.',
        );
        $renameResult = gallery_upload_auto_rename_image_ids(
            $galleryId,
            $imageIds,
        );
        $imageIds = uploaded_gallery_existing_image_ids($galleryId, $imageIds);
        $stored = uploaded_gallery_filenames_for_image_ids(
            $galleryId,
            $imageIds,
        );
        $events[] = gallery_upload_progress_event(
            $startedAt,
            'Auto-renaming finished, renamed rows: '
                . (int) ($renameResult['renamed'] ?? 0)
                . '.',
        );
    }

    $result = [
        'uploaded' => $uploadedCount,
        'filenames' => $stored,
        'image_ids' => $imageIds,
        'scanned' => $changed,
        'scan_failed_filenames' => $scanFailedFilenames,
        'renamed' => $renameResult === null
            ? 0
            : (int) ($renameResult['renamed'] ?? 0),
        'rename_warnings' => $renameResult === null
            ? []
            : array_values((array) ($renameResult['warnings'] ?? [])),
        'rename_failures' => $renameResult === null
            ? []
            : array_values((array) ($renameResult['failures'] ?? [])),
        'upload_events' => array_values($events),
    ];
    if ($requireFreshRegistration) {
        $result['delegated_receipts'] = $receipts;
    }
    return $result;
}

/**
 * Return uploaded filenames that could not be resolved to indexed image rows after scanning.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,string> $filenames Filenames value.
 * @return array<int,string> Structured result data for the caller.
 */
function gallery_upload_scan_failed_filenames(
    int $galleryId,
    array $filenames,
): array {
    $failed = [];
    foreach ($filenames as $filename) {
        $relativePath = normalize_relative_path((string) $filename);
        if ($relativePath === '') {
            continue;
        }
        if (!uploaded_gallery_image_row_by_path($galleryId, $relativePath)) {
            $failed[] = $relativePath;
        }
    }
    return $failed;
}

/**
 * Return one image row without using request-local finder caches.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $relativePath Relative path filesystem path.
 * @return ?array Structured result data for the caller.
 */
function uploaded_gallery_image_row_by_path(
    int $galleryId,
    string $relativePath,
): ?array {
    $relativePath = normalize_relative_path($relativePath);
    if ($galleryId <= 0 || $relativePath === '') {
        return null;
    }

    return image_model_find_by_path_hash($galleryId, hash(
        'sha256',
        $relativePath,
    ));
}

/**
 * Rename uploaded image rows with the same deterministic template used by the media renamer.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,int|string> $imageIds Image ids value.
 * @return array<string,mixed>|null Structured result data for the caller.
 */
function gallery_upload_auto_rename_image_ids(
    int $galleryId,
    array $imageIds,
): ?array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    if (
        !$ids
        || !function_exists(
            'Gallery\\Services\\media_renamer_execute_gallery_image_batch',
        )
    ) {
        return null;
    }

    try {
        $result = media_renamer_execute_gallery_image_batch(
            $galleryId,
            $ids,
            media_renamer_default_pattern(),
        );
        // Upload-time renaming is a policy, not a best-effort cosmetic pass. Any
        // selected row that remains blocked, missing, or skipped must be surfaced
        // to API/browser callers instead of looking like a successful zero-rename.
        $policyFailures = [];
        foreach ((array) ($result['details'] ?? []) as $detail) {
            $status = (string) ($detail['status'] ?? '');
            if (!in_array($status, ['collision', 'missing', 'skipped'], true)) {
                continue;
            }
            $old = trim((string) ($detail['old'] ?? ''));
            $notes = array_values(array_filter(
                array_map('strval', (array) ($detail['notes'] ?? [])),
                static fn(string $note): bool => trim($note) !== '',
            ));
            $message =
                'Automatic upload rename could not enforce the filename policy'
                . ($old !== '' ? ' for ' . $old : '')
                . '.';
            if ($notes) {
                $message .= ' ' . implode(' ', $notes);
            }
            $policyFailures[] = $message;
        }
        if ($policyFailures) {
            $result['failures'] = array_values(array_unique(array_merge(
                (array) ($result['failures'] ?? []),
                $policyFailures,
            )));
        }
        return $result;
    } catch (Throwable $exception) {
        if (function_exists('Gallery\\Services\\admin_log_event')) {
            admin_log_event(
                'warning',
                'gallery.upload_auto_rename_failed',
                'Upload-time media renaming failed after images were stored.',
                [
                    'gallery_id' => $galleryId,
                    'image_ids' => $ids,
                    'error' => $exception->getMessage(),
                ],
            );
        }
        return [
            'renamed' => 0,
            'warnings' => [],
            'failures' => [$exception->getMessage()],
        ];
    }
}

/**
 * Keep only submitted image ids that still exist in the target gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,int|string> $imageIds Image ids value.
 * @return array<int,int> Structured result data for the caller.
 */
function uploaded_gallery_existing_image_ids(
    int $galleryId,
    array $imageIds,
): array {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    if (!$ids) {
        return [];
    }

    return image_model_existing_ids_for_gallery($galleryId, $ids);
}

/**
 * Return final relative filenames for uploaded image ids after optional auto-renaming.
 *
 * @param int $galleryId Gallery identifier.
 * @param array<int,int|string> $imageIds Image ids value.
 * @return array<int,string> Structured result data for the caller.
 */
function uploaded_gallery_filenames_for_image_ids(
    int $galleryId,
    array $imageIds,
): array {
    $ids = uploaded_gallery_existing_image_ids($galleryId, $imageIds);
    if (!$ids) {
        return [];
    }

    $pathMap = image_model_relative_paths_for_gallery_ids($galleryId, $ids);
    foreach ($pathMap as $imageId => $relativePath) {
        $pathMap[$imageId] = normalize_relative_path($relativePath);
    }

    $paths = [];
    foreach ($ids as $id) {
        if (isset($pathMap[$id]) && $pathMap[$id] !== '') {
            $paths[] = $pathMap[$id];
        }
    }
    return $paths;
}

/**
 * Find stored image IDs for uploaded filenames in one gallery.
 *
 * @param int $galleryId Gallery whose stored images are searched.
 * @param list<string> $filenames Gallery-relative filenames in upload order.
 * @return list<int> Positive image IDs matching the uploaded filenames.
 */
function uploaded_gallery_image_ids(int $galleryId, array $filenames): array
{
    if (!$filenames) {
        return [];
    }

    $imageIds = [];
    foreach ($filenames as $filename) {
        $row = uploaded_gallery_image_row_by_path(
            $galleryId,
            normalize_relative_path((string) $filename),
        );
        if (is_array($row)) {
            $imageIds[] = (int) ($row['id'] ?? 0);
        }
    }

    return array_values(array_filter(
        $imageIds,
        static fn(int $id): bool => $id > 0,
    ));
}

/**
 * Replace a gallery cover and its catalog path while retaining global writer ownership.
 *
 * @param int $galleryId Destination gallery reloaded under the writer lease.
 * @param array{tmp_name:string,name?:string,type?:string,size?:int,error?:int} $file Validated uploaded cover descriptor; pixels still require shared decode admission.
 * @return string Gallery-relative cover path after file and catalog completion.
 */
function store_uploaded_gallery_cover(int $galleryId, array $file): string
{
    $writerLock = gallery_edit_writer_begin();
    try {
        return store_uploaded_gallery_cover_owned($galleryId, $file);
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Replace the cover and persist its path under the caller's global writer lease.
 *
 * @param int $galleryId Existing target gallery identity.
 * @param array<string,mixed> $file Uploaded cover descriptor.
 * @return string Gallery-relative stored cover path.
 * @internal Call only through store_uploaded_gallery_cover().
 */
function store_uploaded_gallery_cover_owned(int $galleryId, array $file): string
{
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = find_gallery($galleryId, true);
    if (!$gallery) {
        throw new RuntimeException(t(
            'gallery.error.not_found',
            'Gallery not found.',
        ));
    }
    // $galleryRoot stores an intermediate value used by the surrounding gallery workflow.
    $galleryRoot = gallery_abs_path((string) $gallery['folder_path']);
    // $coverDir stores an intermediate value used by the surrounding gallery workflow.
    $coverDir = $galleryRoot . DIRECTORY_SEPARATOR . 'thumbnail';
    if (!is_dir($coverDir) && !mkdir($coverDir, 0775, true)) {
        throw new RuntimeException(t(
            'gallery.error.create_thumbnail_folder_failed',
            'Could not create thumbnail folder.',
        ));
    }
    if (!path_inside($galleryRoot, $coverDir)) {
        throw new RuntimeException(t(
            'gallery.error.thumbnail_path_outside_gallery',
            'Thumbnail path is outside its gallery.',
        ));
    }
    // $target stores an intermediate value used by the surrounding gallery workflow.
    $target = $coverDir . DIRECTORY_SEPARATOR . 'cover.jpg';
    foreach (glob($coverDir . DIRECTORY_SEPARATOR . 'cover.*')
        ?: [] as $oldFile) {
        if (is_file($oldFile) && $oldFile !== $target) {
            @unlink($oldFile);
        }
    }
    // $tmpPath stores an intermediate value used by the surrounding gallery workflow.
    $tmpPath = (string) ($file['tmp_name'] ?? '');
    // $info stores an intermediate value used by the surrounding gallery workflow.
    $info = @getimagesize($tmpPath);
    if (
        $info === false
        || empty($info['mime'])
        || !str_starts_with((string) $info['mime'], 'image/')
    ) {
        throw new RuntimeException(t(
            'gallery.error.cover_read_failed',
            'Could not read the uploaded gallery thumbnail image.',
        ));
    }
    if (!extension_loaded('gd')) {
        throw new RuntimeException(t(
            'gallery.error.cover_resize_requires_gd',
            'Gallery thumbnail resizing requires the GD extension.',
        ));
    }
    // $source stores an intermediate value used by the surrounding gallery workflow.
    $source = image_create_from_path($tmpPath, (string) $info['mime']);
    if (!$source) {
        throw new RuntimeException(t(
            'gallery.error.cover_decode_failed',
            'Could not decode the uploaded gallery thumbnail image.',
        ));
    }
    if (!write_resized_jpeg(
        $source,
        (int) $info[0],
        (int) $info[1],
        800,
        $target,
    )) {
        imagedestroy($source);
        throw new RuntimeException(t(
            'gallery.error.cover_store_failed',
            'Could not store gallery thumbnail.',
        ));
    }
    imagedestroy($source);
    // $relative stores an intermediate value used by the surrounding gallery workflow.
    $relative = 'thumbnail/cover.jpg';
    if (!is_file($target)) {
        throw new RuntimeException(t(
            'gallery.error.cover_store_failed',
            'Could not store gallery thumbnail.',
        ));
    }
    set_gallery_cover_path($galleryId, $relative);
    return $relative;
}

/**
 * Store one uploaded gallery branding asset inside the gallery folder.
 *
 * @param int $galleryId Destination gallery reloaded under the writer lease.
 * @param string $kind Branding category validated by the existing branding owner.
 * @param array{tmp_name:string,name?:string,type?:string,size?:int,error?:int} $file Validated temporary branding upload descriptor.
 * @return string Gallery-relative branding path after storage and catalog completion.
 */
function store_uploaded_gallery_branding_asset(
    int $galleryId,
    string $kind,
    array $file,
): string {
    $writerLock = gallery_edit_writer_begin();
    try {
        return store_uploaded_gallery_branding_asset_owned(
            $galleryId,
            $kind,
            $file,
        );
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Stage, replace and register one branding asset under the caller's writer lease.
 *
 * @param int $galleryId Existing target gallery identity.
 * @param string $kind Domain branding asset kind.
 * @param array<string,mixed> $file Uploaded branding descriptor.
 * @return string Gallery-relative stored branding asset path.
 * @internal Call only through store_uploaded_gallery_branding_asset().
 */
function store_uploaded_gallery_branding_asset_owned(
    int $galleryId,
    string $kind,
    array $file,
): string {
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = gallery_branding_asset_kind($kind);
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = find_gallery($galleryId, true);
    if (!$gallery) {
        throw new RuntimeException(t(
            'gallery.error.not_found',
            'Gallery not found.',
        ));
    }
    // $uploadError stores an intermediate value used by the surrounding gallery workflow.
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException(t(
            'branding.error.choose_image',
            'Choose a branding image to upload.',
        ));
    }
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new RuntimeException(upload_error_message($uploadError));
    }
    // $tmpPath stores an intermediate value used by the surrounding gallery workflow.
    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException(t(
            'branding.error.file_unavailable',
            'Uploaded branding image is not available.',
        ));
    }
    // $originalName stores an intermediate value used by the surrounding gallery workflow.
    $originalName = (string) ($file['name'] ?? '');
    if (!gallery_branding_upload_extension_allowed($originalName)) {
        throw new RuntimeException(t(
            'branding.error.supported_images',
            'Only JPG, PNG, GIF, and WebP branding images can be uploaded.',
        ));
    }
    // $size stores an intermediate value used by the surrounding gallery workflow.
    $size = (int) ($file['size'] ?? 0);
    if ($size > gallery_branding_uploaded_asset_max_bytes()) {
        throw new RuntimeException(t(
            'branding.error.too_large',
            'The branding image is larger than 8 MB.',
        ));
    }
    // $info stores an intermediate value used by the surrounding gallery workflow.
    $info = @getimagesize($tmpPath);
    if ($info === false || empty($info['mime'])) {
        throw new RuntimeException(t(
            'branding.error.invalid_image',
            'The uploaded branding image is not a valid image.',
        ));
    }
    // $extension stores an intermediate value used by the surrounding gallery workflow.
    $extension = gallery_branding_mime_extension((string) $info['mime']);
    if ($extension === null) {
        throw new RuntimeException(t(
            'branding.error.supported_images',
            'Only JPG, PNG, GIF, and WebP branding images can be uploaded.',
        ));
    }
    // $galleryRoot stores an intermediate value used by the surrounding gallery workflow.
    $galleryRoot = gallery_abs_path((string) $gallery['folder_path']);
    if (!is_dir($galleryRoot) || !is_writable($galleryRoot)) {
        throw new RuntimeException(t(
            'gallery.error.folder_not_writable',
            'Gallery folder is not writable.',
        ));
    }
    // $brandingDir stores an intermediate value used by the surrounding gallery workflow.
    $brandingDir = $galleryRoot . DIRECTORY_SEPARATOR . 'branding';
    if (!is_dir($brandingDir) && !mkdir($brandingDir, 0775, true)) {
        throw new RuntimeException(t(
            'branding.error.create_folder_failed',
            'Could not create branding folder.',
        ));
    }
    if (!path_inside($galleryRoot, $brandingDir)) {
        throw new RuntimeException(t(
            'branding.error.path_outside_gallery',
            'Branding path is outside its gallery.',
        ));
    }
    // $stem stores an intermediate value used by the surrounding gallery workflow.
    $stem = gallery_branding_asset_filename_stem($kind);
    // $target stores an intermediate value used by the surrounding gallery workflow.
    $target = $brandingDir . DIRECTORY_SEPARATOR . $stem . '.' . $extension;
    // $stagedTarget stores the uploaded file before the previous asset is replaced.
    $stagedTarget =
        $brandingDir
        . DIRECTORY_SEPARATOR
        . '.upload-'
        . $stem
        . '-'
        . bin2hex(random_bytes(6))
        . '.'
        . $extension;
    if (!move_uploaded_file($tmpPath, $stagedTarget)) {
        throw new RuntimeException(t(
            'branding.error.store_failed',
            'Could not store gallery branding image.',
        ));
    }
    foreach (glob($brandingDir . DIRECTORY_SEPARATOR . $stem . '.*')
        ?: [] as $oldFile) {
        if (is_file($oldFile)) {
            @unlink($oldFile);
        }
    }
    if (!@rename($stagedTarget, $target)) {
        @unlink($stagedTarget);
        throw new RuntimeException(t(
            'branding.error.finalize_failed',
            'Could not finalize gallery branding image.',
        ));
    }
    // $relative stores an intermediate value used by the surrounding gallery workflow.
    $relative = 'branding/' . $stem . '.' . $extension;
    set_gallery_branding_asset_path($galleryId, $kind, $relative);
    return $relative;
}

/** Refuse staged original publication without exact filesystem evidence. */
final class GalleryUploadStagingException extends RuntimeException
{
}

/**
 * Synchronize a directory entry before it can support a durable upload receipt.
 *
 * @param string $path Exact staged or published original pathname.
 * @return void Returns after the containing directory has been synchronized.
 * @throws GalleryUploadStagingException If the platform cannot confirm publication durability.
 */
function gallery_upload_sync_original_directory(string $path): void
{
    $directory = @fopen(dirname($path), 'rb');
    if (!is_resource($directory)) {
        throw new GalleryUploadStagingException('Could not open the original directory for synchronization.');
    }
    try {
        if (!@fsync($directory)) {
            throw new GalleryUploadStagingException('Could not synchronize the original directory.');
        }
    } finally {
        fclose($directory);
    }
}

/**
 * Register an admitted companion original and atomically commit its receipt.
 *
 * @param array{id:int,folder_path:string} $gallery Target revalidated under the gallery writer.
 * @param string $operationId Stable client operation identifier.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param string $requestHash Digest of immutable upload request semantics.
 * @param array{tmp_name:string,name:string,size:int} $entry Validated upload entry.
 * @return int Stable image ID after its receipt and row commit.
 * @throws Throwable If installation, registration or commitment cannot be confirmed.
 * @internal The caller must retain the shared gallery writer through receipt commitment.
 */
function gallery_upload_register_operation_original(
    array $gallery,
    string $operationId,
    string $principalHash,
    string $requestHash,
    array $entry,
): int {
    mutation_schema_assert_available(
        photo_upload_operation_schema_status(), 'upload.photo_operation',
        'Photo receipt storage requires the current schema.',
        'Photo receipt storage could not be verified.',
    );
    mutation_schema_assert_available(
        upload_ingestion_schema_status(), 'upload.photo_operation',
        'Image registration requires the current schema.',
        'Image registration storage could not be verified.',
    );
    thumbnail_metadata_preflight_write_schema('upload.photo_operation');
    photo_upload_operation_assert_independent();

    $original = gallery_upload_install_operation_original($gallery, $operationId, $principalHash, $requestHash, $entry);
    $galleryId = $gallery['id'];
    $galleryPath = $gallery['folder_path'];
    $filename = $original['filename'];
    $directory = gallery_upload_delegated_directory_identity($galleryPath)['directory'];
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    return photo_upload_operation_registration_transaction(static function () use (
        $gallery, $galleryId, $galleryPath, $directory, $path, $filename, $original, $operationId, $principalHash,
    ): int {
        $sortOrder = next_gallery_image_sort_order($galleryId);
        scan_gallery_image_file_entry(
            $gallery, $directory, $path, $filename, exif_gps_schema_ready(), $sortOrder,
            ['upload_fast_path' => true],
        );
        $row = uploaded_gallery_image_row_by_path($galleryId, $filename);
        $imageId = (int) ($row['id'] ?? 0);
        if ($imageId <= 0) {
            throw new GalleryUploadStagingException('Could not register the installed photo upload original.');
        }
        image_model_set_checksums_for_gallery_ids($galleryId, [$imageId => $original['sha256']], now_sql());
        if (!photo_upload_operation_commit($operationId, $principalHash, $galleryId, hash('sha256', $galleryPath), $imageId)) {
            throw new GalleryUploadStagingException('Could not bind the photo upload receipt to its image row.');
        }
        return $imageId;
    });
}

/**
 * Publish the exact original for a durable companion upload reservation.
 *
 * @param array{id:int,folder_path:string} $gallery Target revalidated under the gallery writer.
 * @param string $operationId Stable client operation identifier.
 * @param string $principalHash Digest of the verified principal and upload scope.
 * @param string $requestHash Digest of immutable upload request semantics.
 * @param array{tmp_name:string,name:string,size:int} $entry Validated upload entry.
 * @return array{filename:string,sha256:string,size:int} Exact original installed for row registration.
 * @throws GalleryUploadStagingException If the operation or original is unavailable or conflicts.
 * @internal The caller must retain the shared gallery writer through row registration.
 */
function gallery_upload_install_operation_original(
    array $gallery,
    string $operationId,
    string $principalHash,
    string $requestHash,
    array $entry,
): array {
    if (preg_match('/\A[a-f0-9]{32}\z/D', $operationId) !== 1) {
        throw new GalleryUploadStagingException('Invalid photo upload operation.');
    }

    $galleryPath = $gallery['folder_path'];
    $galleryId = $gallery['id'];
    $rootHash = hash('sha256', $galleryPath);
    $operation = photo_upload_operation_find($operationId, $principalHash, $galleryId, $rootHash);
    if ($operation === null || $operation['image_id'] !== null
        || !hash_equals($operation['request_hash'], $requestHash)
        || (int) $operation['source_size'] !== $entry['size']
        || !hash_equals($operation['source_sha256'], (string) @hash_file('sha256', $entry['tmp_name']))
    ) {
        throw new GalleryUploadStagingException('Photo upload is unavailable or conflicts with its reservation.');
    }

    $directory = gallery_upload_delegated_directory_identity($galleryPath);
    $filename = $operation['destination_name'];
    $witness = null;
    if ($filename === null) {
        [$filename] = unique_gallery_upload_target($gallery, $entry['name']);
        if (uploaded_gallery_image_row_by_path($galleryId, $filename) !== null) {
            throw new GalleryUploadStagingException('Photo upload pathname is unavailable.');
        }
    } else {
        if ($operation['staged_device'] === null || (int) $operation['staged_inode'] < 1) {
            throw new GalleryUploadStagingException('Photo upload stage is inconsistent.');
        }
        $witness = ['dev' => (int) $operation['staged_device'], 'ino' => (int) $operation['staged_inode']];
    }
    if (normalize_relative_path($filename) !== $filename || str_contains($filename, '/')
        || !is_supported_image_path($filename)
    ) {
        throw new GalleryUploadStagingException('Photo upload pathname is invalid.');
    }

    $prefix = $directory['directory'] . DIRECTORY_SEPARATOR;
    $metadata = ['sha256' => $operation['source_sha256'], 'size' => (int) $operation['source_size']];
    gallery_upload_install_staged_original(
        $entry['tmp_name'], $prefix . $filename, $prefix . '.photo-operation-' . $operationId . '.tmp',
        $metadata,
        static function (string $phase, array $identity) use (
            $operationId, $principalHash, $galleryId, $rootHash, $filename,
        ): void {
            if ($phase !== 'installed_inode' || !photo_upload_operation_stage(
                $operationId, $principalHash, $galleryId, $rootHash, $filename, $identity['dev'], $identity['ino'],
            )) {
                throw new GalleryUploadStagingException('Could not retain the photo upload installation witness.');
            }
        },
        $witness, true,
    );
    $operation = photo_upload_operation_find($operationId, $principalHash, $galleryId, $rootHash);
    $proof = gallery_upload_delegated_file_identity($galleryPath, $filename);
    if ($operation === null || $operation['destination_name'] !== $filename
        || $proof['dev'] !== (int) $operation['staged_device'] || $proof['ino'] !== (int) $operation['staged_inode']
        || $proof['size'] !== $metadata['size'] || array_intersect_key($proof, $directory) !== $directory
        || !hash_equals($metadata['sha256'], (string) @hash_file('sha256', $prefix . $filename))
        || gallery_upload_delegated_file_identity($galleryPath, $filename) !== $proof
    ) {
        throw new GalleryUploadStagingException('Could not verify the installed photo upload original.');
    }

    return ['filename' => $filename] + $metadata;
}

/**
 * Install the original atomically after staging and verifying it on the target filesystem.
 * @param string $source Verified upload staging source.
 * @param string $target Exact reserved gallery filename.
 * @param string $temporary Private sibling .tmp excluded from delivery and indexing.
 * @param array{size:int,sha256:string} $metadata Expected complete-byte identity.
 * @param callable(string,array<string,mixed>):void $checkpoint Persist the prepared inode before publishing it.
 * @param array{dev:int,ino:int}|null $installedIdentity Prior install witness when recovering after interruption.
 * @param bool $retainPrepared Retain verified staging across errors under the existing gallery writer.
 * @return void Leaves the exact verified original at its reserved target or throws.
 */
function gallery_upload_install_staged_original(
    string $source,
    string $target,
    string $temporary,
    array $metadata,
    callable $checkpoint,
    ?array $installedIdentity,
    bool $retainPrepared = false,
): void {
    clearstatcache(true, $target);
    clearstatcache(true, $temporary);
    if (is_link($target) || is_link($temporary)) {
        throw new GalleryUploadStagingException('Could not verify or install the staged original.');
    }
    if (file_exists($target)) {
        $stat = @lstat($target);
        if ($installedIdentity === null || !is_array($stat)
            || $stat['dev'] !== $installedIdentity['dev']
            || $stat['ino'] !== $installedIdentity['ino']
            || !is_file($target) || $stat['size'] !== $metadata['size']
            || !hash_equals($metadata['sha256'], (string) @hash_file('sha256', $target))
        ) {
            throw new GalleryUploadStagingException('Could not verify or install the staged original.');
        }
        if ($retainPrepared) {
            gallery_upload_sync_original_directory($target);
        }
        return;
    }
    if ($retainPrepared && $installedIdentity !== null) {
        $staged = @lstat($temporary);
        if (!is_array($staged) || !is_file($temporary)
            || $staged['dev'] !== $installedIdentity['dev']
            || $staged['ino'] !== $installedIdentity['ino']
            || $staged['size'] !== $metadata['size']
            || !hash_equals($metadata['sha256'], (string) @hash_file('sha256', $temporary))
            || file_exists($target) || is_link($target) || !@rename($temporary, $target)
        ) {
            throw new GalleryUploadStagingException('Could not verify or install the staged original.');
        }
        gallery_upload_sync_original_directory($target);
        return;
    }
    if (file_exists($temporary) && (!is_file($temporary) || !@unlink($temporary))) {
        throw new GalleryUploadStagingException('Could not verify or install the staged original.');
    }
    $input = @fopen($source, 'rb');
    $output = @fopen($temporary, 'xb');
    try {
        if (!is_resource($input) || !is_resource($output)) {
            throw new GalleryUploadStagingException('Could not verify or install the staged original.');
        }
        @chmod($temporary, 0600);
        if (@stream_copy_to_stream($input, $output, $metadata['size'] + 1) !== $metadata['size']
            || !@fflush($output) || !@fsync($output)
            || !hash_equals($metadata['sha256'], (string) @hash_file('sha256', $temporary))
        ) {
            throw new GalleryUploadStagingException('Could not verify or install the staged original.');
        }
        $stat = fstat($output);
        if (!is_array($stat) || $stat['ino'] < 1) {
            throw new GalleryUploadStagingException('Could not verify or install the staged original.');
        }
        if ($retainPrepared) {
            gallery_upload_sync_original_directory($temporary);
        }
        $checkpoint('installed_inode', ['dev' => $stat['dev'], 'ino' => $stat['ino']]);
        if (file_exists($target) || is_link($target) || !@rename($temporary, $target)) {
            throw new GalleryUploadStagingException('Could not verify or install the staged original.');
        }
        if ($retainPrepared) {
            gallery_upload_sync_original_directory($target);
        }
    } finally {
        if (is_resource($input)) {
            fclose($input);
        }
        if (is_resource($output)) {
            fclose($output);
            if (!$retainPrepared && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
