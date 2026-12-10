<?php
/**
 * Project: PHP Gallery
 * Responsibilities:
 *   - Validate revisions and prepare bounded conflict data without leaking secret settings.
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/gallery_edit_concurrency.php
 * Module Type: Service
 * Purpose: Define gallery edit preconditions, bounded conflicts and operation ownership.
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use function Gallery\Models\gallery_edit_model_invalidate_catalogue_revision;
use function Gallery\Models\gallery_edit_model_release;
use function Gallery\Models\gallery_edit_model_lock;
use function Gallery\Models\gallery_edit_model_reserve;

require_once dirname(__DIR__) . '/models/gallery_edit_concurrency.php';

/**
 * Keep the unqualified filesystem fence unavailable to application writers.
 * Type: bool. Units: boolean. Scope: filesystem-fence admission.
 * Consumers: GalleryEditFilesystemFence::acquire.
 * Rationale: false prevents use until writer coverage and locking are qualified.
 */
const GALLERY_EDIT_FILESYSTEM_FENCE_ENABLED = false;

/**
 * Name the stable pre-provisioned filesystem-fence lock without replacing it.
 * Type: string. Units: one filename component. Scope: trusted fence directory.
 * Consumers: GalleryEditFilesystemFence.
 * Rationale: .gallery-edit-writer.lock identifies one persistent shared inode.
 */
const GALLERY_EDIT_FILESYSTEM_FENCE_FILENAME = '.gallery-edit-writer.lock';

/**
 * Prototype one reentrant filesystem fence without creating or changing its file.
 *
 * The public admission is deliberately closed. The private primitive is not
 * integrated into any writer and does not qualify cross-host flock behavior.
 */
final class GalleryEditFilesystemFence
{
    private mixed $handle = null;
    private int $depth = 0;
    private int $device = 0;
    private int $inode = 0;
    private int $directoryDevice = 0;
    private int $directoryInode = 0;

    /**
     * Hold a canonical directory selected by a trusted future deployment owner.
     *
     * @param string $directory Canonical absolute directory containing the stable lock file.
     * @return void Constructs an inactive prototype without touching the filesystem.
     */
    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Refuse admission until all writers and supported filesystems are qualified.
     *
     * @return void Never returns while the fixed admission gate remains false.
     * @throws RuntimeException When the filesystem fence is unavailable.
     */
    public function acquire(): void
    {
        if (!GALLERY_EDIT_FILESYSTEM_FENCE_ENABLED) {
            throw new RuntimeException('Gallery filesystem fence is unavailable.');
        }
        $this->acquireOwned();
    }

    /**
     * Acquire or reenter the same identified file without writing or replacing it.
     *
     * @return void Holds one reentrant acquisition on the open file handle.
     * @throws RuntimeException When identity, availability or exclusive locking is uncertain.
     */
    private function acquireOwned(): void
    {
        if ($this->depth > 0) {
            $this->assertOwned();
            if ($this->depth === PHP_INT_MAX) {
                throw new RuntimeException('Gallery filesystem fence depth is unavailable.');
            }
            $this->depth++;
            return;
        }
        clearstatcache(true);
        $directory = @lstat($this->directory);
        $path = $this->directory . DIRECTORY_SEPARATOR . GALLERY_EDIT_FILESYSTEM_FENCE_FILENAME;
        $before = @lstat($path);
        if (!is_array($directory) || is_link($this->directory) || !is_dir($this->directory)
            || realpath($this->directory) !== $this->directory
            || !is_array($before) || is_link($path) || !is_file($path)
            || ($before['nlink'] ?? 0) !== 1 || ($before['ino'] ?? 0) <= 0) {
            throw new RuntimeException('Gallery filesystem fence is unavailable.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Gallery filesystem fence is unavailable.');
        }
        try {
            $opened = fstat($handle);
            if (!is_array($opened) || ($opened['nlink'] ?? 0) !== 1
                || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
                || !flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Gallery filesystem fence is unavailable.');
            }
            $this->handle = $handle;
            $this->depth = 1;
            $this->device = $before['dev'];
            $this->inode = $before['ino'];
            $this->directoryDevice = $directory['dev'];
            $this->directoryInode = $directory['ino'];
            $this->assertOwned();
        } catch (Throwable $error) {
            $this->handle = null;
            $this->depth = 0;
            fclose($handle);
            throw $error;
        }
    }

    /**
     * Verify that the open handle and both stable directory entries still match.
     *
     * @return void Returns only for the original single-link lock and directory.
     * @throws RuntimeException When the retained identity cannot be proven.
     */
    private function assertOwned(): void
    {
        if (!is_resource($this->handle) || $this->depth <= 0) {
            throw new RuntimeException('Gallery filesystem fence is unavailable.');
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . GALLERY_EDIT_FILESYSTEM_FENCE_FILENAME;
        clearstatcache(true);
        $directory = @lstat($this->directory);
        $entry = @lstat($path);
        $opened = fstat($this->handle);
        if (!is_array($directory) || is_link($this->directory) || !is_dir($this->directory)
            || realpath($this->directory) !== $this->directory
            || $directory['dev'] !== $this->directoryDevice
            || $directory['ino'] !== $this->directoryInode
            || !is_array($entry) || is_link($path) || !is_file($path)
            || !is_array($opened) || ($entry['nlink'] ?? 0) !== 1
            || ($opened['nlink'] ?? 0) !== 1 || $entry['dev'] !== $this->device
            || $entry['ino'] !== $this->inode || $opened['dev'] !== $this->device
            || $opened['ino'] !== $this->inode) {
            throw new RuntimeException('Gallery filesystem fence identity changed.');
        }
    }

    /**
     * Release one acquisition without deleting or rewriting the stable lock file.
     *
     * @return void Releases the handle only after the last matching acquisition.
     * @throws RuntimeException When the held identity or unlock is uncertain.
     */
    public function release(): void
    {
        $this->assertOwned();
        if ($this->depth > 1) {
            $this->depth--;
            return;
        }
        if (!flock($this->handle, LOCK_UN)) {
            throw new RuntimeException('Gallery filesystem fence release is unavailable.');
        }
        fclose($this->handle);
        $this->handle = null;
        $this->depth = 0;
    }
}

/** A refused stale/busy edit, carrying only the approved non-secret comparison projection. */
final class GalleryEditConflict extends RuntimeException
{
    /**
     * Preserve bounded conflict context; no raw gallery row may cross this boundary.
     *
     * @param array<string,mixed> $latest Non-secret comparison fields, or empty for a busy/missing row.
     * @param bool $busy True when another connection still owns the edit operation.
     * @return void
     */
    public function __construct(
        public readonly array $latest,
        public readonly bool $busy = false,
    ) {
        parent::__construct(
            $busy
                ? t(
                    'admin.gallery_editor.edit_busy',
                    'Another gallery operation is still running. Your entries have been kept. Retry after it finishes.',
                )
                : t(
                    'admin.gallery_editor.edit_conflict',
                    'This gallery changed after the form was opened. Your entries have been kept. Open the latest version and review your changes before saving.',
                ),
        );
    }
}

/** Refusal caused by missing or unknown schema/ownership; never contains a raw database exception. */
final class GalleryEditUnavailable extends RuntimeException {}

/**
 * Return the decimal revision carried by this exact row, without issuing a newer read.
 *
 * @param array<string,mixed> $gallery The same row used to prepare every base-gallery form field.
 * @return string Canonical unsigned decimal revision, or an empty unavailable marker.
 */
function gallery_edit_revision(array $gallery): string
{
    $revision = $gallery['edit_revision'] ?? null;
    return (is_int($revision) || is_string($revision))
    && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $revision) === 1
        ? (string) $revision
        : '';
}

/**
 * Observe revision storage using shared three-state schema inspection.
 *
 * @return string One of available, missing, unknown; no raw diagnostics escape.
 */
function gallery_edit_schema_state(): string
{
    $column = schema_inspection_column('galleries', 'edit_revision');
    return (
        schema_inspection_is_available($column)
            ? 'available'
            : (schema_inspection_is_missing($column) ? 'missing' : 'unknown')
    );
}

/**
 * Prepare explicit comparison fields; password/token/hash values are never included.
 *
 * @param array<string,mixed> $gallery Authoritative persistence row, used only within the service.
 * @return array<string,mixed> Non-secret base-gallery fields suitable for authenticated comparison.
 */
function gallery_edit_comparison(array $gallery): array
{
    return array_intersect_key($gallery, array_flip([
        'id',
        'edit_revision',
        'title',
        'description',
        'slug',
        'parent_id',
        'sort_order',
        'visibility',
        'scheduled_publish_at',
        'access_mode',
        'access_listing',
        'nsfw_enabled',
        'gallery_date',
        'gallery_date_end',
        'content_language',
        'description_layout',
        'grid_columns',
        'grid_rows',
        'grid_use_for_subgalleries',
        'thumbnail_min_size',
        'thumbnail_max_size',
        'voting_enabled',
        'show_filenames',
        'newest_uploads_first',
        'count_badge_visibility',
        'lightbox_browsing_mode',
        'presentation_json',
        'picture_game_enabled',
        'gps_map_enabled',
        'background_source',
        'cover_image_id',
    ]));
}

/**
 * Preserve non-secret draft values for no-JavaScript review without storing them in a session.
 *
 * @param array{gallery_photo_card_ratio?:string,grid_override_enabled?:string,
 *     translations?:array<string,array{title?:string,description?:string}>,...}
 *     $input Submitted editor fields; credentials and transport are untrusted.
 * @return array{gallery_photo_card_ratio?:string,grid_override_enabled?:string,
 *     translations?:array<string,array{title?:string,description?:string}>,...}
 *     Allowlisted non-secret draft fields, including photo format, translations
 *     and existing attachment/editor fields for conflict review.
 */
function gallery_edit_review_draft(array $input): array
{
    $draft = gallery_edit_comparison($input);
    unset($draft['id'], $draft['edit_revision']);
    foreach ([
        'folder_name',
        'tags',
        'translations',
        'smart_gallery_children',
        'flight_route_text',
        'access_type',
        'access_action',
        'clear_access_password',
        'access_token_expires_at',
        'grid_override_enabled',
        'gallery_photo_card_ratio',
        'gallery_thumbnail_min_size',
        'gallery_thumbnail_max_size',
        'gallery_thumbnail_bounds_recursive',
        'remove_branding_banner',
        'remove_branding_logo',
        'remove_branding_separator',
        'gallery_presentation_present',
        'gallery_presentation_autoplay',
        'gallery_presentation_enabled',
        'gallery_presentation_music',
        'gallery_presentation_interval',
        'gallery_presentation_transition',
        'description_overlay',
    ] as $key) {
        if (array_key_exists($key, $input)) {
            $draft[$key] = $input[$key];
        }
    }
    return $draft;
}

/**
 * Reserve a submitted version before any target side effects and retain the operation lock.
 *
 * @param array<string,mixed> $gallery Row read by the request; partial actions use it as their precondition.
 * @param int|string|null $expectedRevision Positive decimal hidden edit_revision; null is allowed only for partial actions. Other transport types are refused as malformed.
 * @param bool $completeForm Whether the request represents a previously rendered complete form.
 * @return array{lock:string,gallery:array<string,mixed>} Private lease: release lock only after every edit side effect.
 * @throws GalleryEditConflict On missing/malformed/stale revision or an active competing editor.
 * @throws GalleryEditUnavailable On schema/connection uncertainty, before target mutation.
 */
function gallery_edit_begin(
    array $gallery,
    mixed $expectedRevision,
    bool $completeForm = true,
): array {
    $state = gallery_edit_schema_state();
    if ($state !== 'available') {
        throw new GalleryEditUnavailable(
            $state === 'missing'
                ? t(
                    'admin.gallery_editor.edit_schema_missing',
                    'Gallery editing requires the revision migration. Run database migrations from this Gallery page, then reopen the form.',
                )
                : t(
                    'admin.gallery_editor.edit_schema_unknown',
                    'Gallery edit protection could not be verified. Keep your entries and try again after database diagnostics are resolved.',
                ),
        );
    }
    if (!$completeForm && $expectedRevision === null) {
        $expectedRevision = gallery_edit_revision($gallery);
    }
    $expected = gallery_edit_revision(['edit_revision' => $expectedRevision]);
    if ($expected === '') {
        throw new GalleryEditConflict(gallery_edit_comparison($gallery));
    }
    try {
        $reservation = gallery_edit_model_reserve(
            (int) $gallery['id'],
            $expected,
        );
    } catch (Throwable) {
        throw new GalleryEditUnavailable(t(
            'admin.gallery_editor.edit_schema_unknown',
            'Gallery edit protection could not be verified. Keep your entries and try again after database diagnostics are resolved.',
        ));
    }
    if ($reservation['state'] !== 'acquired') {
        throw new GalleryEditConflict(
            gallery_edit_comparison($reservation['gallery'] ?? []),
            $reservation['state'] === 'busy',
        );
    }
    return [
        'lock' => (string) $reservation['lock'],
        'gallery' => $reservation['gallery'],
    ];
}

/**
 * End the operation only after all editor-owned database and filesystem actions finish.
 *
 * @param array{lock:string,gallery:array<string,mixed>} $lease Private lease returned by gallery_edit_begin().
 * @return void
 */
function gallery_edit_end(array $lease): void
{
    gallery_edit_writer_end($lease['lock']);
}

/**
 * Exclude concurrent editor work before a catalogue read or specialized write.
 *
 * This is the integration boundary for folder moves, ingestion, trash, asset
 * replacement and other writers with filesystem work preceding their SQL. It
 * is reentrant for use cases called inside the main editor's existing lease.
 * Potential catalogue writers invalidate active rename proposals before any
 * change. Model writers still advance individual editor row revisions in SQL.
 *
 * @param bool $readOnly Hold the same fence without invalidating proposals;
 *     reserved for candidate planning/admission before any writer is entered.
 * @return string Private lock name; pair with gallery_edit_writer_end() in finally.
 * @throws GalleryEditConflict If another connection owns the operation.
 * @throws GalleryEditUnavailable When the lock cannot be verified.
 */
function gallery_edit_writer_begin(bool $readOnly = false): string
{
    try {
        $name = gallery_edit_model_lock();
        if ($name !== null && !$readOnly) {
            try {
                gallery_edit_model_invalidate_catalogue_revision();
            } catch (Throwable $exception) {
                gallery_edit_model_release($name);
                throw $exception;
            }
        }
    } catch (Throwable) {
        throw new GalleryEditUnavailable(t(
            'admin.gallery_editor.edit_schema_unknown',
            'Gallery edit protection could not be verified. Keep your entries and try again after database diagnostics are resolved.',
        ));
    }
    if ($name === null) {
        throw new GalleryEditConflict([], true);
    }
    return $name;
}

/**
 * Release one specialized writer's lock without exposing raw connection errors.
 *
 * @param string $lockName Private name returned by gallery_edit_writer_begin().
 * @return void
 * @throws GalleryEditUnavailable On a connection error, using a bounded message.
 */
function gallery_edit_writer_end(string $lockName): void
{
    try {
        gallery_edit_model_release($lockName);
    } catch (Throwable) {
        throw new GalleryEditUnavailable(t(
            'admin.gallery_editor.edit_connection_lost',
            'The gallery operation connection was interrupted. Reopen the gallery and verify its state before trying again.',
        ));
    }
}
