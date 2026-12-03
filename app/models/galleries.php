<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/galleries.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns reusable gallery-row persistence that is independent of HTTP and presentation.
 *
 * Responsibilities:
 *   - Persist bulk gallery state fields through semantic model operations
 *   - Return append-style child sort-order values for gallery creation workflows
 *   - Keep gallery-table SQL out of controllers and service orchestration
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
 *   - Callers must pass already-normalized positive gallery identifiers.
 *   - Reads use the shared PDO associative fetch mode; numeric SQL values may
 *     remain decimal strings. Only explicitly cast results promise PHP integers.
 *   - These SQL-only primitives do not authorize access, inspect required schema,
 *     acquire gallery writer ownership, touch files, refresh sidecars or clear
 *     request caches. Services own those steps and any wider transaction.
 *   - Updates participate in an existing transaction or autocommit. Every model
 *     gallery-row write advances edit_revision explicitly; an installed
 *     compatibility
 *     trigger may enforce the same OLD + 1 value and refuse competing writes.
 *     The timestamp is not an optimistic concurrency precondition.
 *
 * Documentation shape:
 *   GalleryDatabaseRow describes raw columns from the repository migrations,
 *   not an HTTP DTO. Optional keys account for confirmed older schema versions,
 *   not permission to ignore unknown schema state. Dates are SQL date/datetime
 *   strings. Null parent/cover means no link; null presentation overrides inherit.
 *   Boolean columns are stored as 0/1; visibility may contain legacy draft.
 *   Paths are gallery-relative except public url_path. Thumbnail bounds are
 *   pixels; edit_revision is a positive decimal counter, never a timestamp.
 *   access_password_hash, access_share_token (encrypted or historical display
 *   material) and access_token_hash are sensitive: never serialize/log this row
 *   wholesale. Listing queries still need service-owned password/NSFW policy.
 *
 * @phpstan-type GalleryDatabaseRow array{
 *   id:int|string,parent_id:int|string|null,folder_path:string,folder_path_hash:string,
 *   slug:string,title:string,description:string|null,cover_image_id:int|string|null,
 *   cover_image_ids?:string|null,
 *   sort_order:int|string,visibility:string,created_at:string,updated_at:string,
 *   scheduled_publish_at?:string|null,
 *   voting_enabled?:int|string,show_filenames?:int|string,newest_uploads_first?:int|string,picture_game_enabled?:int|string,
 *   gps_map_enabled?:int|string|null,nsfw_enabled?:int|string,content_language?:string|null,
 *   url_slug?:string|null,url_path?:string|null,url_path_hash?:string|null,
 *   gallery_date?:string|null,gallery_date_end?:string|null,description_layout?:string|null,
 *   count_badge_visibility?:string|null,lightbox_browsing_mode?:string|null,
 *   presentation_json?:string|null,
 *   grid_columns?:int|string|null,grid_rows?:int|string|null,grid_use_for_subgalleries?:int|string,
 *   thumbnail_min_size?:int|string|null,thumbnail_max_size?:int|string|null,
 *   access_mode?:string,access_listing?:string,access_password_hash?:string|null,
 *   access_share_token?:string|null,access_token_hash?:string|null,access_token_expires_at?:string|null,
 *   cover_image_path?:string|null,banner_image_path?:string|null,logo_image_path?:string|null,
 *   separator_image_path?:string|null,background_source?:string|null,edit_revision?:int|string
 * }
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Models;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use const Gallery\Core\GALLERY_TITLE_COMPLETION_PAGE_SIZE;
use function Gallery\Core\append_numbered_slug_suffix;
use function Gallery\Core\db;
use function Gallery\Core\slugify;

/**
 * Insert one durable linked-create reservation within the caller's transaction.
 *
 * @param string $folder Normalized relative target path.
 * @param int $actorId Owning administrator ID.
 * @param string $keyHash Issuer-bound retained claim digest.
 * @param string $payloadHash Normalized input fingerprint.
 * @return void Returns only after transactional readback of the target.
 */
function gallery_model_linked_reservation_insert(
    string $folder, int $actorId, string $keyHash, string $payloadHash,
): void {
    $pdo = db();
    $pathHash = hash('sha256', $folder);
    if (!$pdo->inTransaction() || $actorId <= 0
        || preg_match('/\A[a-f0-9]{64}\z/D', $keyHash) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/D', $payloadHash) !== 1) {
        throw new RuntimeException('Linked creation reservation is unavailable.');
    }
    $insert = $pdo->prepare('INSERT INTO linked_gallery_create_reservations '
        . '(path_hash, active_path_hash, folder_path, actor_id, key_hash, payload_hash, state) '
        . "VALUES (?, ?, ?, ?, ?, ?, 'pending')");
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Linked creation transaction was lost.');
    }
    $insert->execute([$pathHash, $pathHash, $folder, $actorId, $keyHash, $payloadHash]);
    $read = $pdo->prepare('SELECT folder_path, path_hash, active_path_hash, actor_id, key_hash, payload_hash, state '
        . 'FROM linked_gallery_create_reservations WHERE actor_id = ? AND key_hash = ?');
    $read->execute([$actorId, $keyHash]);
    $row = $read->fetch(\PDO::FETCH_ASSOC);
    if (!$pdo->inTransaction() || !is_array($row)
        || $row['folder_path'] !== $folder || (int) $row['actor_id'] !== $actorId
        || $row['key_hash'] !== $keyHash || $row['payload_hash'] !== $payloadHash
        || $row['path_hash'] !== $pathHash || $row['active_path_hash'] !== $pathHash
        || $row['state'] !== 'pending') {
        throw new RuntimeException('Linked creation reservation cannot be verified.');
    }
}

/**
 * Close exactly one reserved target in its caller-owned terminal transaction.
 *
 * @param string $folder Exact normalized reserved target.
 * @param int $actorId Owning administrator ID.
 * @param string $keyHash Issuer-bound retained claim digest.
 * @param string $payloadHash Normalized creation fingerprint.
 * @param string $terminal Completed gallery or proven no-filesystem-effect terminal.
 * @return void Returns only after the matching terminal state is read back.
 */
function gallery_model_linked_reservation_complete(
    string $folder, int $actorId, string $keyHash, string $payloadHash,
    string $terminal = 'completed',
): void {
    $pdo = db();
    if (!in_array($terminal, ['completed', 'no_effect'], true)) {
        throw new RuntimeException('Linked creation terminal is unavailable.');
    }
    $hash = hash('sha256', $folder);
    $update = $pdo->prepare('UPDATE linked_gallery_create_reservations SET state = ?, active_path_hash = NULL '
        . 'WHERE path_hash = ? AND folder_path = ? AND actor_id = ? '
        . 'AND key_hash = ? AND payload_hash = ? AND state = ? AND active_path_hash = ?');
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Linked creation transaction was lost.');
    }
    $update->execute([$terminal, $hash, $folder, $actorId, $keyHash, $payloadHash, 'pending', $hash]);
    if ($update->rowCount() !== 1 || !$pdo->inTransaction()) {
        throw new RuntimeException('Linked creation reservation cannot be completed.');
    }
    $read = $pdo->prepare('SELECT state, active_path_hash FROM linked_gallery_create_reservations '
        . 'WHERE path_hash = ? AND folder_path = ? AND actor_id = ? '
        . 'AND key_hash = ? AND payload_hash = ?');
    $read->execute([$hash, $folder, $actorId, $keyHash, $payloadHash]);
    $row = $read->fetch(\PDO::FETCH_ASSOC);
    if (!is_array($row) || $row['state'] !== $terminal
        || $row['active_path_hash'] !== null || !$pdo->inTransaction()) {
        throw new RuntimeException('Linked creation reservation cannot be verified.');
    }
}

/**
 * Require the exact durable pending reservation inside the active create transaction.
 *
 * @param string $folder Normalized reserved target path.
 * @param int $actorId Original administrator ID.
 * @param string $keyHash Issuer-bound claim digest.
 * @param string $payloadHash Normalized creation fingerprint.
 * @return void Returns only when the original active reservation is present.
 */
function gallery_model_linked_reservation_assert_pending(
    string $folder, int $actorId, string $keyHash, string $payloadHash,
): void {
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Linked creation transaction was lost.');
    }
    $statement = $pdo->prepare('SELECT folder_path, path_hash, active_path_hash, state '
        . 'FROM linked_gallery_create_reservations '
        . 'WHERE actor_id = ? AND key_hash = ? AND payload_hash = ? FOR UPDATE');
    $statement->execute([$actorId, $keyHash, $payloadHash]);
    $row = $statement->fetch(\PDO::FETCH_ASSOC);
    $hash = hash('sha256', $folder);
    if (!$pdo->inTransaction() || !is_array($row) || $row['folder_path'] !== $folder
        || $row['path_hash'] !== $hash || $row['active_path_hash'] !== $hash
        || $row['state'] !== 'pending') {
        throw new RuntimeException('Linked creation reservation is unavailable.');
    }
}

/**
 * Detect any unresolved or malformed linked-create reservation.
 *
 * @return bool True when any unresolved or corrupt reservation exists.
 */
function gallery_model_linked_reservation_conflicts(): bool
{
    $pdo = db();
    $statement = $pdo->query('SELECT 1 FROM linked_gallery_create_reservations r '
        . 'LEFT JOIN admin_operation_keys k ON k.actor_id = r.actor_id AND k.key_hash = r.key_hash '
        . "WHERE r.state IS NULL OR r.state NOT IN ('completed', 'no_effect') OR r.active_path_hash IS NOT NULL "
        . "OR r.actor_id = 0 OR r.folder_path = '' "
        . "OR BINARY r.path_hash <> BINARY SHA2(r.folder_path, 256) "
        . "OR r.key_hash NOT REGEXP '^[0-9a-f]{64}$' "
        . "OR r.payload_hash NOT REGEXP '^[0-9a-f]{64}$' "
        . "OR k.actor_id IS NULL OR k.operation_name IS NULL "
        . "OR BINARY k.operation_name <> BINARY 'gallery.create' "
        . "OR k.owner_hash IS NULL OR k.owner_hash NOT REGEXP '^[0-9a-f]{64}$' "
        . 'OR k.created_at IS NULL OR k.updated_at IS NULL '
        . "OR k.state IS NULL OR (BINARY r.state = BINARY 'completed' AND BINARY k.state <> BINARY 'completed') "
        . "OR (BINARY r.state = BINARY 'no_effect' AND (BINARY k.state <> BINARY 'abandoned' OR k.response_json IS NOT NULL)) "
        . 'OR k.payload_hash IS NULL OR BINARY k.payload_hash <> BINARY r.payload_hash LIMIT 1');
    if ($statement === false) {
        throw new RuntimeException('Linked creation reservation is unavailable.');
    }
    return $statement->fetchColumn() !== false;
}

/**
 * Bound the complete visitor hierarchy and authoring snapshot.
 * Type: int. Units: galleries/edges. Scope: one projection or content update.
 * Consumers: gallery_visit_inventory and gallery_visit_projection.
 * Rationale: 2048 nodes bound HTML, local history and malformed hierarchy work.
 */
const GALLERY_VISIT_NODE_LIMIT = 2048;

/**
 * Bound image identities inspected after an explicit content mutation.
 * Type: int. Units: images. Scope: one authoring snapshot.
 * Consumers: gallery_visit_content_refresh.
 * Rationale: 20000 bounds shared-host memory; overflow leaves New unavailable.
 */
const GALLERY_VISIT_IMAGE_LIMIT = 20000;

/**
 * Bound current direct and virtual content membership identities.
 * Type: int. Units: memberships. Scope: one authoring snapshot.
 * Consumers: gallery_visit_content_add and gallery_visit_content_refresh.
 * Rationale: 50000 bounds the retained diff and PHP memory without truncation.
 */
const GALLERY_VISIT_MEMBER_LIMIT = 50000;

/**
 * Bound compact authorization and child-edge watermarks in public HTML.
 * Type: int. Units: lanes. Scope: one complete visitor projection.
 * Consumers: gallery_visit_projection.
 * Rationale: 8192 bounds transport and storage without exposing partial evidence.
 */
const GALLERY_VISIT_LANE_LIMIT = 8192;

/**
 * Bound rule evaluation after authoring, separate from public card rendering.
 * Type: int. Units: definitions. Scope: one authoring snapshot.
 * Consumers: gallery_visit_inventory.
 * Rationale: 128 prevents an unbounded full Smart membership rebuild.
 */
const GALLERY_VISIT_SMART_LIMIT = 128;

/**
 * Bound each SQL union in a content membership rebuild.
 * Type: int. Units: definitions. Scope: one database query.
 * Consumers: gallery_visit_content_refresh.
 * Rationale: eight reuses small batched predicates and bounds SQL parameters.
 */
const GALLERY_VISIT_SMART_BATCH = 8;

/**
 * Bound recovery scopes merged into one explicit resource update.
 * Type: int. Units: changed sources/definitions. Scope: one authoring call.
 * Consumers: gallery_visit_content_update.
 * Rationale: 64 admits ordinary batches while refusing an implicit site rebuild.
 */
const GALLERY_VISIT_SCOPE_LIMIT = 64;

/**
 * Signal bounded or unfinished optional evidence without blocking core upgrades.
 */
final class GalleryVisitContentNotReady extends \RuntimeException {}


/**
 * Bound attachment expansion before allocating resolved digest rows.
 * @param list<int> $galleryIds Explicit physical attachment sources.
 * @param PDO|null $pdo Migration connection, or null for the application owner.
 * @return void Continues below the membership bound; oversized input throws.
 */
function gallery_visit_content_model_assert_attachment_bound(
    array $galleryIds, ?PDO $pdo = null,
): void {
    if ($galleryIds === []) {
        return;
    }
    $marks = implode(',', array_fill(0, count($galleryIds), '?'));
    $statement = ($pdo ?? db())->prepare(
        'SELECT COALESCE(SUM(CASE WHEN album_id IS NULL THEN 1 ELSE '
        . '(SELECT COUNT(*) FROM music_album_songs a WHERE a.album_id=u.album_id) '
        . 'END),0) FROM gallery_attachment_usage_items u WHERE gallery_id IN ('
        . $marks . ')',
    );
    $statement->execute($galleryIds);
    if ((int) $statement->fetchColumn() > GALLERY_VISIT_MEMBER_LIMIT) {
        throw new GalleryVisitContentNotReady('Visit attachment expansion exceeds its bound.');
    }
}

/**
 * Read the content index generation without changing visitor or content state.
 * @return array{generation:int,revision:int,dirty:bool} Current index lease.
 */
function gallery_visit_content_model_state(): array
{
    $row = db()->query(
        'SELECT generation, revision, CASE WHEN dirty <> 0 OR EXISTS '
        . '(SELECT 1 FROM gallery_visit_content_pending) THEN 1 ELSE 0 END '
        . 'AS dirty FROM gallery_visit_content_state WHERE id = 1',
    )->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        throw new \RuntimeException('Content index state is unavailable.');
    }
    return [
        'generation' => (int) $row['generation'],
        'revision' => (int) $row['revision'],
        'dirty' => (bool) $row['dirty'],
    ];
}

/**
 * Report whether a content owner still holds an unfinished database transaction.
 * @return bool True while publishing a new index transaction must be deferred.
 */
function gallery_visit_content_model_transaction_active(): bool
{
    return db()->inTransaction();
}

/**
 * Invalidate only explicitly changed content scopes for bounded reconciliation.
 * @param list<int> $galleryIds Physical source/parent scopes that changed.
 * @param list<int> $smartIds Virtual definitions whose rules changed.
 * @return void Marks pending scopes, never writes visitor state.
 */
function gallery_visit_content_model_dirty(array $galleryIds, array $smartIds): void
{
    db()->exec(
        'UPDATE gallery_visit_content_state SET generation = generation + 1 '
        . 'WHERE id = 1',
    );
    $sqlite = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $insert = db()->prepare($sqlite
        ? 'INSERT OR IGNORE INTO gallery_visit_content_pending (scope_key) VALUES (?)'
        : 'INSERT IGNORE INTO gallery_visit_content_pending (scope_key) VALUES (?)');
    foreach (['g:' => $galleryIds, 's:' => $smartIds] as $prefix => $ids) {
        foreach ($ids as $id) {
            $insert->execute([$prefix . $id]);
        }
    }
}

/**
 * Read interrupted authored scopes without doing visitor-side reconciliation.
 * @param int $limit Maximum scopes admitted by one content authoring update.
 * @return list<string> Pending physical/virtual scope keys, plus sentinel.
 */
function gallery_visit_content_model_pending(int $limit): array
{
    return db()->query(
        'SELECT scope_key FROM gallery_visit_content_pending ORDER BY scope_key '
        . 'LIMIT ' . ($limit + 1),
    )->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Batch source identities for explicitly changed images without N+1 lookups.
 * @param list<int> $imageIds Stable edited image identities.
 * @return list<int> Unique physical source identities currently owning them.
 */
function gallery_visit_content_model_image_sources(array $imageIds): array
{
    if ($imageIds === []) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($imageIds), '?'));
    $statement = db()->prepare(
        'SELECT DISTINCT gallery_id FROM images WHERE id IN (' . $marks . ')',
    );
    $statement->execute($imageIds);
    return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Read sources affected by inherited gallery tags or a physical branch move.
 * @param int $galleryId Physical root whose current folder branch is affected.
 * @return list<int> Bounded source IDs, with an overflow sentinel if oversized.
 */
function gallery_visit_content_model_branch_sources(int $galleryId): array
{
    $statement = db()->prepare(
        'SELECT g.id FROM galleries g JOIN galleries root ON root.id = ? '
        . "WHERE g.id = root.id OR g.folder_path LIKE CONCAT(root.folder_path, '/%') "
        . 'ORDER BY g.id LIMIT ' . (GALLERY_VISIT_NODE_LIMIT + 1),
    );
    $statement->execute([$galleryId]);
    return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Identify sources whose Smart rule membership may change after tag deletion.
 * @param int $tagId Existing image/gallery tag being removed by its owner.
 * @return list<int> Bounded direct-image and inherited-gallery sources.
 */
function gallery_visit_content_model_tag_sources(int $tagId): array
{
    $statement = db()->prepare(
        'SELECT g.id FROM galleries g WHERE EXISTS '
        . '(SELECT 1 FROM image_tags it JOIN images i ON i.id = it.image_id '
        . 'WHERE it.tag_id = ? AND i.gallery_id = g.id) OR EXISTS '
        . '(SELECT 1 FROM gallery_tags gt JOIN galleries ancestor '
        . 'ON ancestor.id = gt.gallery_id WHERE gt.tag_id = ? AND '
        . "(g.id = ancestor.id OR g.folder_path LIKE CONCAT(ancestor.folder_path, '/%'))) "
        . 'ORDER BY g.id LIMIT ' . (GALLERY_VISIT_NODE_LIMIT + 1),
    );
    $statement->execute([$tagId, $tagId]);
    return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Read a bounded policy inventory; sensitive rows stay inside the service.
 * @param int $limit Maximum admitted gallery rows, with one overflow sentinel.
 * @return list<GalleryDatabaseRow> Raw gallery rows, never a public projection.
 */
function gallery_visit_content_model_galleries(int $limit): array
{
    return db()->query(
        'SELECT * FROM galleries ORDER BY id LIMIT ' . ($limit + 1),
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Read bounded current photo membership without using modification timestamps.
 * @param list<int> $galleryIds Explicit physical sources; empty means no images.
 * @param int $limit Maximum admitted images, with one overflow sentinel.
 * @return list<array{id:int|string,gallery_id:int|string,nsfw:int|string}>
 *     Public image identities and their effective image/gallery NSFW lane.
 */
function gallery_visit_content_model_images(array $galleryIds, int $limit): array
{
    if ($galleryIds === []) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($galleryIds), '?'));
    $query = db()->prepare(
        'SELECT i.id, i.gallery_id, '
        . 'CASE WHEN COALESCE(i.nsfw_enabled, 0) <> 0 '
        . 'OR COALESCE(g.nsfw_enabled, 0) <> 0 THEN 1 ELSE 0 END AS nsfw '
        . 'FROM images i INNER JOIN galleries g ON g.id = i.gallery_id '
        . "WHERE i.visibility = 'public' AND i.gallery_id IN ($marks) "
        . 'ORDER BY i.id LIMIT '
        . ($limit + 1),
    );
    $query->execute($galleryIds);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Read compact addition watermarks grouped by authorization lane.
 * @param int $limit Maximum admitted lanes, with one overflow sentinel.
 * @return list<array{node_key:string,lane_key:string,revision:int|string}>
 *     Current per-source/media or direct-child watermarks; no visitor records.
 */
function gallery_visit_content_model_lanes(int $limit): array
{
    return db()->query(
        'SELECT node_key, lane_key, MAX(revision) AS revision '
        . 'FROM gallery_visit_content_members GROUP BY node_key, lane_key '
        . 'LIMIT ' . ($limit + 1),
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Publish a complete membership diff only if its source generation is current.
 * Existing members retain their first-addition revision; deletion never adds one.
 * @param array<string,array{node:string,item:string,lane:string}> $members
 *     Complete unique identities keyed by node/item/lane with pipe separators.
 * @param int $generation Generation observed before constructing the snapshot.
 * @param int $limit Maximum admitted retained members and target members.
 * @param list<int> $galleryIds Complete physical scopes and virtual source lanes.
 * @param list<int> $smartIds Complete virtual definition scopes.
 * @param bool $rebuild Whether this is the explicit initial migration rebuild.
 * @return bool True after a lease-checked publication, false for a moved lease.
 * @throws \RuntimeException On an oversized index or unsafe nested transaction.
 */
function gallery_visit_content_model_publish(
    array $members,
    int $generation,
    int $limit,
    array $galleryIds,
    array $smartIds,
    bool $rebuild = false,
): bool {
    $pdo = db();
    if ($pdo->inTransaction() || count($members) > $limit) {
        throw new \RuntimeException('Content index publication is not ready.');
    }
    $pdo->beginTransaction();
    try {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? '' : ' FOR UPDATE';
        $state = $pdo->query(
            'SELECT generation, revision FROM gallery_visit_content_state '
            . 'WHERE id = 1' . $lock,
        )->fetch(PDO::FETCH_ASSOC);
        if (!is_array($state) || (int) $state['generation'] !== $generation) {
            $pdo->rollBack();
            return false;
        }
        $scopeSql = ["node_key = 'r:0'"];
        $scopeParams = [];
        foreach (['g:' => $galleryIds, 's:' => $smartIds] as $prefix => $ids) {
            foreach ($ids as $id) {
                $scopeSql[] = 'node_key = ?';
                $scopeParams[] = $prefix . $id;
            }
        }
        foreach ($galleryIds as $id) {
            $scopeSql[] = "(node_key LIKE 's:%' AND (lane_key LIKE ? OR lane_key = ?))";
            $scopeParams[] = 'm:' . $id . ':%';
            $scopeParams[] = 'a:' . $id;
        }
        $where = $rebuild ? '' : ' WHERE ('
            . ($scopeSql === [] ? '1=0' : implode(' OR ', $scopeSql)) . ')';
        $oldQuery = $pdo->prepare(
            'SELECT node_key, item_key, lane_key, revision '
            . 'FROM gallery_visit_content_members' . $where
            . ' LIMIT ' . ($limit + 1),
        );
        $oldQuery->execute($rebuild ? [] : $scopeParams);
        $old = $oldQuery->fetchAll(PDO::FETCH_ASSOC);
        if (count($old) > $limit) {
            throw new \RuntimeException('Content index exceeds its bound.');
        }
        $remove = $pdo->prepare(
            'DELETE FROM gallery_visit_content_members '
            . 'WHERE node_key = ? AND item_key = ? AND lane_key = ?',
        );
        $retainedMembership = [];
        foreach ($old as $row) {
            if (str_starts_with($row['lane_key'], 'm:')) {
                // A source move does not re-add an image to a Smart result that
                // still contains it. Preserve the membership/class event across
                // source lanes, independently of physical source identity.
                $class = substr($row['lane_key'], strrpos($row['lane_key'], ':'));
                $retainedMembership[$row['node_key'] . '|' . $row['item_key'] . $class]
                    = (int) $row['revision'];
            }
            $key = $row['node_key'] . '|' . $row['item_key'] . '|'
                . $row['lane_key'];
            if (isset($members[$key])) {
                unset($members[$key]);
            } else {
                $remove->execute([
                    $row['node_key'], $row['item_key'], $row['lane_key'],
                ]);
            }
        }
        $revision = (int) $state['revision'] + 1;
        $insert = $pdo->prepare(
            'INSERT INTO gallery_visit_content_members '
            . '(node_key, item_key, lane_key, revision) VALUES (?, ?, ?, ?)',
        );
        foreach ($members as $member) {
            $class = substr($member['lane'], strrpos($member['lane'], ':'));
            $memberRevision = str_starts_with($member['lane'], 'm:')
                ? ($retainedMembership[$member['node'] . '|' . $member['item'] . $class]
                    ?? $revision) : $revision;
            $insert->execute([
                $member['node'], $member['item'], $member['lane'], $memberRevision,
            ]);
        }
        $pdo->prepare(
            'UPDATE gallery_visit_content_state SET revision = ?, dirty = '
            . ($rebuild ? '0' : 'dirty') . ' '
            . 'WHERE id = 1 AND generation = ?',
        )->execute([$revision, $generation]);
        if ($rebuild) {
            $pdo->exec('DELETE FROM gallery_visit_content_pending');
        } else {
            $clear = $pdo->prepare(
                'DELETE FROM gallery_visit_content_pending WHERE scope_key = ?',
            );
            foreach (['g:' => $galleryIds, 's:' => $smartIds] as $prefix => $ids) {
                foreach ($ids as $id) {
                    $clear->execute([$prefix . $id]);
                }
            }
        }
        $pdo->commit();
        return true;
    } catch (\Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/**
 * Discover only the gallery identity attached to a globally unique code.
 * @param string $code Validated eight-character lowercase hexadecimal code.
 * @return array{gallery_kind:string,gallery_id:int|string}|null Routing identity
 *     or null; this query neither reads settings nor authorizes gallery access.
 */
function presentation_link_model_destination(string $code): ?array
{
    $statement = db()->prepare(
        'SELECT gallery_kind, gallery_id FROM presentation_links
         WHERE code = ? LIMIT 1',
    );
    $statement->execute([$code]);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Find an immutable presentation by its complete gallery/settings fingerprint.
 * @param string $fingerprint Lowercase SHA-256 fingerprint of canonical input.
 * @return array{code:string,fingerprint:string,gallery_kind:string,
 *     gallery_id:int|string,settings_json:string}|null Stored snapshot or null.
 */
function presentation_link_model_find_fingerprint(string $fingerprint): ?array
{
    $statement = db()->prepare(
        'SELECT code, fingerprint, gallery_kind, gallery_id, settings_json
         FROM presentation_links WHERE fingerprint = ? LIMIT 1',
    );
    $statement->execute([$fingerprint]);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Resolve a code only within its original physical or Smart Gallery identity.
 * @param string $code Validated eight-character lowercase hexadecimal code.
 * @param string $kind Canonical gallery kind, gallery or smart.
 * @param int $galleryId Positive stable gallery identity.
 * @return array{code:string,fingerprint:string,gallery_kind:string,
 *     gallery_id:int|string,settings_json:string}|null Matching snapshot or null.
 */
function presentation_link_model_find(
    string $code,
    string $kind,
    int $galleryId,
): ?array {
    $statement = db()->prepare(
        'SELECT code, fingerprint, gallery_kind, gallery_id, settings_json
         FROM presentation_links
         WHERE code = ? AND gallery_kind = ? AND gallery_id = ? LIMIT 1',
    );
    $statement->execute([$code, $kind, $galleryId]);
    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Insert a snapshot without replacing any concurrently stored code or settings.
 * @param string $code Eight-character candidate selected by the service.
 * @param string $fingerprint Complete gallery/settings SHA-256 fingerprint.
 * @param string $kind Canonical gallery kind, gallery or smart.
 * @param int $galleryId Positive stable gallery identity.
 * @param string $json Canonical versioned settings document.
 * @param string $createdAt UTC SQL creation timestamp.
 * @return bool True after insertion; false only for a unique-key conflict.
 * @throws PDOException On other database failures; no partial write is accepted.
 */
function presentation_link_model_insert(
    string $code,
    string $fingerprint,
    string $kind,
    int $galleryId,
    string $json,
    string $createdAt,
): bool {
    try {
        $statement = db()->prepare(
            'INSERT INTO presentation_links
             (code, fingerprint, gallery_kind, gallery_id, settings_json,
              created_at) VALUES (?, ?, ?, ?, ?, ?)',
        );
        return $statement->execute([
            $code, $fingerprint, $kind, $galleryId, $json, $createdAt,
        ]);
    } catch (PDOException $exception) {
        $state = (string) $exception->getCode();
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        // SQLSTATE 23505 is PostgreSQL unique_violation; MySQL 1062 and
        // SQLite 19/2067 identify uniqueness on this insert-only table.
        if ($state === '23505' || ($state === '23000'
            && in_array($driverCode, [1062, 19, 2067], true))) {
            return false;
        }
        throw $exception;
    }
}

/** Bound the physical source key stored in one derived attachment projection.
 * Type: int. Units: bytes. Scope: one source_id column value.
 * Consumers: gallery_model_attachment_usage_replace.
 * Rationale: Prefixed opaque PDF, OFP, track and assignment IDs fit within this schema limit.
 * Value: 80 bytes per source key.
 */
const GALLERY_ATTACHMENT_USAGE_SOURCE_ID_BYTES = 80;

/** Generate opaque attachment snapshot generation tokens.
 * Type: int. Units: random bytes. Scope: one state insert or dirty transition.
 * Consumers: gallery_model_attachment_usage_seed_empty and mark_dirty.
 * Rationale: 128 random bits prevent accidental generation-token reuse.
 * Value: 16 bytes per token.
 */
const GALLERY_ATTACHMENT_USAGE_REVISION_BYTES = 16;

/**
 * Check whether any physical gallery exists, regardless of visibility or parent.
 * @return bool True for any persisted gallery; the bounded probe does not load the catalog.
 */
function gallery_model_has_any(): bool
{
    return (
        db()->query('SELECT 1 FROM galleries LIMIT 1')->fetchColumn() !== false
    );
}

/**
 * Find catalog ownership of a requested folder or any descendant without loading the tree.
 *
 * Uses equality and a slash-delimited prefix, not LIKE wildcards. This is an
 * existence check, not a reservation; creation must retain its service guard.
 *
 * @param string $folderPath Normalized relative gallery folder path.
 * @return int Lowest matching gallery ID, or zero when no catalog row owns the path/subtree.
 */
function gallery_model_catalog_path_owner(string $folderPath): int
{
    $prefix = rtrim($folderPath, '/') . '/';
    $stmt = db()->prepare(
        'SELECT id FROM galleries WHERE folder_path = ? OR LEFT(folder_path, CHAR_LENGTH(?)) = ? ORDER BY id LIMIT 1',
    );
    $stmt->execute([$folderPath, $prefix, $prefix]);
    return (int) $stmt->fetchColumn();
}

/**
 * Update one explicitly supported scalar gallery column for a set of rows.
 *
 * This is an internal model primitive. Public callers should use the semantic
 * wrappers below so domain intent remains visible at call sites.
 * Empty selection performs no SQL; values and required schema are not validated.
 * The single UPDATE also touches updated_at and participates in the caller's
 * transaction. It neither starts a transaction nor acquires a writer lease.
 *
 * @param list<int> $galleryIds Already normalized positive gallery IDs; duplicates are not removed here.
 * @param 'visibility'|'gps_map_enabled'|'voting_enabled'|'show_filenames'|'picture_game_enabled' $column Fixed bulk-update target.
 * @param int|string|null $value Storage visibility string, integer 0/1, or null for an inheritable GPS override.
 * @param string $now Shared SQL timestamp for every touched row.
 * @return int Number of rows reported as changed by the database driver.
 * @throws InvalidArgumentException For an unsupported column in a nonempty selection.
 */
function gallery_model_update_scalar_for_ids(
    array $galleryIds,
    string $column,
    mixed $value,
    string $now,
): int {
    if ($galleryIds === []) {
        return 0;
    }

    $allowedColumns = [
        'visibility',
        'gps_map_enabled',
        'voting_enabled',
        'show_filenames',
        'picture_game_enabled',
    ];
    if (!in_array($column, $allowedColumns, true)) {
        throw new InvalidArgumentException(
            'Unsupported gallery bulk-update column.',
        );
    }

    $placeholders = implode(',', array_fill(0, count($galleryIds), '?'));
    $stmt = db()->prepare(
        'UPDATE galleries SET '
            . $column
            . ' = ?, updated_at = ?, edit_revision = edit_revision + 1 WHERE id IN ('
            . $placeholders
            . ')',
    );
    $stmt->execute(array_merge([$value, $now], $galleryIds));
    return $stmt->rowCount();
}

/**
 * Persist one visibility value for selected galleries.
 *
 * Does not map the historical draft vocabulary or apply access policy; the
 * service must normalize the storage enum before this timestamped bulk update.
 *
 * @param array<int,int> $galleryIds Positive gallery identifiers.
 * @param string $visibility Schema-compatible public/private/unpublished value, or draft for a verified historical enum.
 * @param string $now Shared SQL timestamp.
 * @return int Number of rows reported as changed.
 */
function gallery_model_set_visibility(
    array $galleryIds,
    string $visibility,
    string $now,
): int {
    return gallery_model_update_scalar_for_ids(
        $galleryIds,
        'visibility',
        $visibility,
        $now,
    );
}

/**
 * Persist an explicit or inherited GPS-map override for selected galleries.
 *
 * Converts explicit booleans to 0/1; inheritance stays SQL NULL. Does not
 * traverse descendants or rewrite the global EXIF/GPS display preference.
 *
 * @param array<int,int> $galleryIds Positive gallery identifiers.
 * @param ?bool $enabled True/false for explicit state, null for inheritance.
 * @param string $now Shared SQL timestamp.
 * @return int Number of rows reported as changed.
 */
function gallery_model_set_gps_map_enabled(
    array $galleryIds,
    ?bool $enabled,
    string $now,
): int {
    return gallery_model_update_scalar_for_ids(
        $galleryIds,
        'gps_map_enabled',
        $enabled === null ? null : ($enabled ? 1 : 0),
        $now,
    );
}

/**
 * Persist image-voting state for selected galleries.
 *
 * Writes 0/1 and updated_at only. Any coordinated Picture Game changes and
 * sidecar refreshes remain the bulk-mutation service's responsibility.
 *
 * @param array<int,int> $galleryIds Positive gallery identifiers.
 * @param bool $enabled Whether image voting is enabled.
 * @param string $now Shared SQL timestamp.
 * @return int Number of rows reported as changed.
 */
function gallery_model_set_voting_enabled(
    array $galleryIds,
    bool $enabled,
    string $now,
): int {
    return gallery_model_update_scalar_for_ids(
        $galleryIds,
        'voting_enabled',
        $enabled ? 1 : 0,
        $now,
    );
}

/**
 * Persist filename-display state for selected galleries.
 *
 * Stores 0/1 and updated_at without renaming images or refreshing sidecars.
 *
 * @param array<int,int> $galleryIds Positive gallery identifiers.
 * @param bool $enabled Whether filenames are shown.
 * @param string $now Shared SQL timestamp.
 * @return int Number of rows reported as changed.
 */
function gallery_model_set_show_filenames(
    array $galleryIds,
    bool $enabled,
    string $now,
): int {
    return gallery_model_update_scalar_for_ids(
        $galleryIds,
        'show_filenames',
        $enabled ? 1 : 0,
        $now,
    );
}

/**
 * Persist Picture Game state for selected galleries.
 *
 * Stores 0/1 and updated_at only; enabling voting or enforcing the capability
 * dependency is a separate service decision, not an effect of this function.
 *
 * @param array<int,int> $galleryIds Positive gallery identifiers.
 * @param bool $enabled Whether Picture Game is enabled.
 * @param string $now Shared SQL timestamp.
 * @return int Number of rows reported as changed.
 */
function gallery_model_set_picture_game_enabled(
    array $galleryIds,
    bool $enabled,
    string $now,
): int {
    return gallery_model_update_scalar_for_ids(
        $galleryIds,
        'picture_game_enabled',
        $enabled ? 1 : 0,
        $now,
    );
}

/**
 * Return the append-style sort order for a new child gallery.
 *
 * The query intentionally preserves the legacy `parent_id = ?` semantics,
 * including the current treatment of a zero parent identifier.
 * It does not reserve the returned value: concurrent callers can receive the
 * same result. NULL-parent roots do not match a zero parameter.
 *
 * @param int $parentGalleryId Parent gallery identifier.
 * @return int Next sort-order value spaced by ten.
 */
function gallery_model_next_child_sort_order(int $parentGalleryId): int
{
    $stmt = db()->prepare(
        'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM galleries WHERE parent_id = ?',
    );
    $stmt->execute([$parentGalleryId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Return whether a gallery slug is already used by another gallery.
 *
 * This unlocked, collation-dependent lookup is not a uniqueness reservation.
 *
 * @param string $slug Candidate normalized slug.
 * @param int $excludeGalleryId Gallery identifier excluded from the collision check.
 * @return bool True when another gallery already owns the slug.
 */
function gallery_model_slug_exists(
    string $slug,
    int $excludeGalleryId = 0,
): bool {
    return gallery_model_slug_exists_on_connection(
        db(),
        $slug,
        $excludeGalleryId > 0 ? $excludeGalleryId : null,
    );
}

/**
 * Preserve explicit-connection collision checks for legacy setup/tooling callers.
 *
 * Only null disables exclusion here; unlike the shared-connection wrapper,
 * an explicitly supplied zero or negative ID is passed through to the query.
 * Does not change connection attributes or transaction state.
 *
 * @param PDO $connection Caller-owned database connection; this model owns all SQL.
 * @param string $slug Candidate slug.
 * @param ?int $excludeGalleryId Optional exact identifier excluded from the query.
 * @return bool Whether another row already uses the candidate.
 */
function gallery_model_slug_exists_on_connection(
    PDO $connection,
    string $slug,
    ?int $excludeGalleryId = null,
): bool {
    $sql = 'SELECT id FROM galleries WHERE slug = ?';
    $params = [$slug];
    if ($excludeGalleryId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeGalleryId;
    }
    $stmt = $connection->prepare($sql);
    $stmt->execute($params);
    return (bool) $stmt->fetch();
}

/**
 * Persist a semantic set of editable gallery fields for one gallery row.
 *
 * Validates column names, not values, field combinations or schema availability.
 * Nonpositive IDs and empty maps are no-ops; absent rows are not reported as
 * conflicts. updated_at and an application-owned revision increment are
 * appended to the single UPDATE. An installed compatibility trigger may enforce
 * the same increment, but this primitive is not an expected-revision check.
 * Credential fields must already be hashed/encrypted by their domain owner;
 * neither this input nor raw PDO exceptions are safe for response/log output.
 *
 * @param int $galleryId Gallery identifier.
 * @param array{
 *   title?:string,description?:string|null,slug?:string,visibility?:string,sort_order?:int,
 *   parent_id?:int|null,cover_image_id?:int|null,cover_image_ids?:string|null,gallery_date?:string|null,gallery_date_end?:string|null,
 *   picture_game_enabled?:int,gps_map_enabled?:int|null,voting_enabled?:int,show_filenames?:int,newest_uploads_first?:int,
 *   description_layout?:string|null,count_badge_visibility?:string|null,lightbox_browsing_mode?:string|null,
 *   presentation_json?:string|null,
 *   nsfw_enabled?:int,grid_columns?:int|null,grid_rows?:int|null,grid_use_for_subgalleries?:int,
 *   thumbnail_min_size?:int|null,thumbnail_max_size?:int|null,access_listing?:string,access_mode?:string,
 *   access_password_hash?:string|null,access_share_token?:string|null,access_token_hash?:string|null,
 *   access_token_expires_at?:string|null,cover_image_path?:string|null,banner_image_path?:string|null,
 *   logo_image_path?:string|null,separator_image_path?:string|null,background_source?:string|null,
 *   scheduled_publish_at?:string|null
 * } $fields Service-normalized editable columns; omitted keys retain their value, nullable keys clear or inherit.
 * @param string $now SQL timestamp written to updated_at.
 * @return void Executes one update without returning a row/count or refreshing dependent state.
 * @throws InvalidArgumentException When a supplied field name is outside the fixed allowlist.
 */
function gallery_model_update_fields(
    int $galleryId,
    array $fields,
    string $now,
): void {
    if ($galleryId <= 0 || $fields === []) {
        return;
    }

    $allowedColumns = [
        'title',
        'description',
        'slug',
        'visibility',
        'scheduled_publish_at',
        'sort_order',
        'parent_id',
        'cover_image_id',
        'cover_image_ids',
        'gallery_date',
        'gallery_date_end',
        'picture_game_enabled',
        'gps_map_enabled',
        'voting_enabled',
        'show_filenames',
        'newest_uploads_first',
        'description_layout',
        'count_badge_visibility',
        'lightbox_browsing_mode',
        'presentation_json',
        'nsfw_enabled',
        'grid_columns',
        'grid_rows',
        'grid_use_for_subgalleries',
        'thumbnail_min_size',
        'thumbnail_max_size',
        'access_listing',
        'access_mode',
        'access_password_hash',
        'access_share_token',
        'access_token_hash',
        'access_token_expires_at',
        'cover_image_path',
        'banner_image_path',
        'logo_image_path',
        'separator_image_path',
        'background_source',
    ];

    $assignments = [];
    $params = [];
    foreach ($fields as $column => $value) {
        if (!is_string($column) || !in_array($column, $allowedColumns, true)) {
            throw new InvalidArgumentException(
                'Unsupported gallery update field.',
            );
        }
        $assignments[] = $column . ' = ?';
        $params[] = $value;
    }
    $assignments[] = 'updated_at = ?';
    $params[] = $now;
    $assignments[] = 'edit_revision = edit_revision + 1';
    $params[] = $galleryId;

    $stmt = db()->prepare(
        'UPDATE galleries SET ' . implode(', ', $assignments) . ' WHERE id = ?',
    );
    $stmt->execute($params);
}

/**
 * Return compact gallery rows used by Admin picker controls.
 *
 * This historical API loads the entire catalog without visibility filtering;
 * it is not the bounded search-picker endpoint.
 *
 * @param bool $secondaryTitleSort Whether title is used as a secondary sort key.
 * @return list<array{id:int|string,title:string,folder_path:string}> Unredacted Admin picker labels in folder-path order.
 */
function gallery_model_picker_rows(bool $secondaryTitleSort = false): array
{
    $order = $secondaryTitleSort ? 'folder_path, title' : 'folder_path';
    return db()
        ->query('SELECT id, title, folder_path FROM galleries ORDER BY '
            . $order)
        ->fetchAll();
}

/**
 * Read a bounded administrator-authorized native client catalogue slice.
 *
 * The exact active grant and current Admin role are rechecked in the same
 * query that reads rows. The search projection adds the internal path for
 * tree order and match classes for ranking. The service serializes only
 * gallery identities and display ancestry.
 *
 * @param int $grantId Previously authenticated grant identifier.
 * @param int $userId Previously authenticated administrator identifier.
 * @param string $tokenHash SHA-256 digest of the presented bearer token.
 * @param string $issuer Exact trusted gallery issuer.
 * @param string $scope Exact consented gallery-list scope bundle.
 * @param int $afterId Exclusive gallery ID cursor, or zero for the first page.
 * @param int $limit Positive slice size including one lookahead row. The
 *     calling service owns the ordinary-page or complete-tree work bound.
 * @param array{terms:list<string>,translated:bool,media_typed:bool}|null $search
 *     Optional picker projection with bounded terms, verified translation
 *     storage and the known tag media discriminator.
 * @return list<array{id:int|string,parent_id:int|string|null,title:string,folder_path?:string,matches?:list<string>}>|null
 *     Raw gallery identities in ascending ID order, an empty list for a valid
 *     empty page, or null when the grant no longer authorizes the read.
 */
function gallery_model_linked_client_page(
    int $grantId,
    int $userId,
    string $tokenHash,
    string $issuer,
    string $scope,
    int $afterId,
    int $limit,
    ?array $search = null,
): ?array {
    $fields = 'g.id, g.parent_id, g.title';
    $values = [];
    if ($search !== null) {
        $fields .= ', g.folder_path';
        foreach ($search['terms'] as $index => $term) {
            [$expression, $parameters] = gallery_model_linked_picker_match(
                $term, $search['translated'], $search['media_typed'],
            );
            $fields .= ', ' . $expression . ' AS match_' . $index;
            array_push($values, ...$parameters);
        }
    }
    $statement = db()->prepare(
        'SELECT ' . $fields . ' FROM app_link_grants ag '
            . 'INNER JOIN users u ON u.id = ag.user_id '
            . 'LEFT JOIN galleries g ON g.id > ? '
            . 'WHERE ag.id = ? AND ag.user_id = ? '
            . 'AND BINARY ag.access_token_hash = BINARY ? '
            . 'AND BINARY ag.issuer = BINARY ? AND BINARY ag.scope = BINARY ? '
            . 'AND ag.revoked_at IS NULL AND ag.access_expires_at > UTC_TIMESTAMP(6) '
            . "AND BINARY u.role = BINARY 'admin' ORDER BY g.id LIMIT ?",
    );
    $position = 0;
    foreach ($values as $value) {
        $statement->bindValue(++$position, $value, \PDO::PARAM_STR);
    }
    $statement->bindValue(++$position, $afterId, \PDO::PARAM_INT);
    $statement->bindValue(++$position, $grantId, \PDO::PARAM_INT);
    $statement->bindValue(++$position, $userId, \PDO::PARAM_INT);
    $statement->bindValue(++$position, $tokenHash, \PDO::PARAM_STR);
    $statement->bindValue(++$position, $issuer, \PDO::PARAM_STR);
    $statement->bindValue(++$position, $scope, \PDO::PARAM_STR);
    $statement->bindValue(++$position, $limit, \PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
        // No matching live grant: never report a revoked session as empty.
        return null;
    }
    if ($rows[0]['id'] === null) {
        // LEFT JOIN produces this sentinel only for a live empty page.
        return [];
    }
    if ($search !== null) {
        foreach ($rows as &$row) {
            $row['matches'] = [];
            foreach (array_keys($search['terms']) as $index) {
                $column = 'match_' . $index;
                $row['matches'][] = (string) $row[$column];
                unset($row[$column]);
            }
        }
        unset($row);
    }
    return $rows;
}

/**
 * Build one literal picker match expression using existing gallery metadata.
 *
 * The projection carries the best matching field name without retrieving the
 * description or tag text. Tag matching uses the image-tag vocabulary.
 *
 * @param string $term One parsed word or exact phrase.
 * @param bool $translated Whether gallery translation storage is available.
 * @param bool $mediaTyped Whether tags distinguish image and music metadata.
 * @return array{string,list<string>} SQL match-class expression and bound values.
 */
function gallery_model_linked_picker_match(
    string $term,
    bool $translated,
    bool $mediaTyped,
): array {
    // LOCATE treats the term literally under the column's collation.
    $title = 'LOCATE(?, g.title) > 0';
    $description = 'LOCATE(?, g.description) > 0';
    $params = [$term, $term, $term];
    if ($translated) {
        $title .= ' OR EXISTS (SELECT 1 FROM gallery_translations tr '
            . 'WHERE tr.gallery_id = g.id AND LOCATE(?, tr.title) > 0)';
        $params[] = $term;
    }
    $params[] = $term;
    if ($translated) {
        $description .= ' OR EXISTS (SELECT 1 FROM gallery_translations tr '
            . 'WHERE tr.gallery_id = g.id AND LOCATE(?, tr.description) > 0)';
        $params[] = $term;
    }
    $media = $mediaTyped ? "AND t.media_type = 'image' " : '';
    $tags = 'EXISTS (SELECT 1 FROM gallery_tags gt '
        . 'INNER JOIN tags t ON t.id = gt.tag_id WHERE gt.gallery_id = g.id '
        . $media . 'AND (LOCATE(?, t.name) > 0 OR LOCATE(?, t.description) > 0))';
    array_push($params, $term, $term);
    return [
        "CASE WHEN g.title = ? THEN 'exact' "
            . "WHEN LOCATE(?, g.title) = 1 THEN 'prefix' "
            . "WHEN ($title) THEN 'title' WHEN ($description) THEN 'description' "
            . "WHEN $tags THEN 'tag' ELSE '' END",
        $params,
    ];
}

/**
 * Resolve one target while rechecking its scoped grant and live Admin role.
 *
 * @param int $grantId Authenticated linking grant identifier.
 * @param int $userId Authenticated grant-owner identifier.
 * @param string $tokenHash SHA-256 digest of the presented bearer.
 * @param string $issuer Exact configured HTTPS issuer.
 * @param string $scope Exact scope bundle requiring upload authority.
 * @param int $galleryId Requested positive physical gallery identity.
 * @return array{id:int|string,folder_path:string,title:string,...}|null Database
 *     gallery row for the existing upload workflow, or null when authority or
 *     gallery is absent. The complete row must never be serialized to clients.
 */
function gallery_model_linked_upload_target(
    int $grantId,
    int $userId,
    string $tokenHash,
    string $issuer,
    string $scope,
    int $galleryId,
): ?array {
    $statement = db()->prepare(
        'SELECT g.* FROM galleries g '
            . 'INNER JOIN app_link_grants ag ON ag.id = ? AND ag.user_id = ? '
            . 'INNER JOIN users u ON u.id = ag.user_id '
            . 'WHERE g.id = ? AND BINARY ag.access_token_hash = BINARY ? '
            . 'AND BINARY ag.issuer = BINARY ? AND BINARY ag.scope = BINARY ? '
            . 'AND ag.revoked_at IS NULL AND ag.access_expires_at > UTC_TIMESTAMP(6) '
            . "AND BINARY u.role = BINARY 'admin' LIMIT 1",
    );
    $statement->execute([$grantId, $userId, $galleryId, $tokenHash, $issuer, $scope]);
    $row = $statement->fetch(\PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Read one gallery's stored settings under a live exact native-client grant.
 *
 * @param int $grantId Previously authenticated grant identifier.
 * @param int $userId Previously authenticated ordinary Admin identifier.
 * @param string $tokenHash SHA-256 digest of the presented access bearer.
 * @param string $issuer Exact trusted installation issuer.
 * @param string $scope Exact consented gallery-read scope bundle.
 * @param int $galleryId Requested positive physical gallery identifier.
 * @param bool $includeMediaFields Include full internal gallery state for a media caller.
 * @return array{id:int|string,title:string,edit_revision:int|string,visibility:string,access_mode:string,access_listing:string,folder_path:string}|GalleryDatabaseRow|null
 *     Stored settings and the internal recovery-marker location, or null if
 *     the grant or gallery fails.
 */
function gallery_model_linked_detail(
    int $grantId,
    int $userId,
    string $tokenHash,
    string $issuer,
    string $scope,
    int $galleryId,
    bool $includeMediaFields = false,
): ?array {
    $fields = $includeMediaFields ? 'g.*' : 'g.id, g.title, g.edit_revision, '
        . 'g.visibility, g.access_mode, g.access_listing, g.folder_path';
    $statement = db()->prepare(
        'SELECT ' . $fields . ' FROM galleries g '
            . 'INNER JOIN app_link_grants ag ON ag.id = ? AND ag.user_id = ? '
            . 'INNER JOIN users u ON u.id = ag.user_id '
            . 'WHERE g.id = ? AND BINARY ag.access_token_hash = BINARY ? '
            . 'AND BINARY ag.issuer = BINARY ? AND BINARY ag.scope = BINARY ? '
            . 'AND ag.revoked_at IS NULL AND ag.access_expires_at > UTC_TIMESTAMP(6) '
            . "AND BINARY u.role = BINARY 'admin' LIMIT 1",
    );
    $statement->execute([$grantId, $userId, $galleryId, $tokenHash, $issuer, $scope]);
    $row = $statement->fetch(\PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Return compact gallery rows used by the new-gallery title completion control.
 *
 * Newer galleries are returned first so a repeated naming scheme naturally
 * proposes the most recent sibling before older entries with the same prefix.
 *
 * Scope and cursor are semantic inputs; matching remains service-owned. The
 * hard limit includes one optional lookahead row. Never load the whole catalog.
 *
 * @param int $parentGalleryId Selected parent, or zero for root galleries.
 * @param bool $siblings True for siblings, false for the disjoint fallback scope.
 * @param int $limit Requested page size, capped at the shared page size plus one lookahead row.
 * @param ?array{id:int,created_at:string} $before Exclusive descending keyset cursor.
 * @return list<array{id:int|string,parent_id:int|string|null,title:string,created_at:string}> Raw naming candidates ordered by created_at DESC then id DESC; no visibility/access filtering or normalization.
 */
function gallery_model_title_completion_rows(
    int $parentGalleryId = 0,
    bool $siblings = true,
    int $limit = GALLERY_TITLE_COMPLETION_PAGE_SIZE,
    ?array $before = null,
): array {
    $limit = max(1, min(GALLERY_TITLE_COMPLETION_PAGE_SIZE + 1, $limit));
    $params = [];
    if ($parentGalleryId > 0) {
        $scope = $siblings
            ? 'parent_id = ?'
            : '(parent_id IS NULL OR parent_id <> ?)';
        $params[] = $parentGalleryId;
    } else {
        $scope = $siblings
            ? '(parent_id IS NULL OR parent_id = 0)'
            : 'parent_id > 0';
    }
    $sql =
        'SELECT id, parent_id, title, created_at FROM galleries WHERE '
        . $scope;
    if ($before !== null) {
        $sql .= ' AND (created_at < ? OR (created_at = ? AND id < ?))';
        $params[] = (string) $before['created_at'];
        $params[] = (string) $before['created_at'];
        $params[] = (int) $before['id'];
    }
    $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit;
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Return the first direct child gallery in normal display order.
 *
 * Considers every visibility state and does not validate that the parent exists.
 *
 * @param int $sourceGalleryId Source gallery identifier.
 * @return int Direct child identifier or zero.
 */
function gallery_model_likely_destination_id(int $sourceGalleryId): int
{
    $stmt = db()->prepare(
        'SELECT id FROM galleries WHERE parent_id = ? ORDER BY sort_order, title, id LIMIT 1',
    );
    $stmt->execute([$sourceGalleryId]);
    return (int) ($stmt->fetchColumn() ?: 0);
}

/**
 * Find a gallery by hashed share token, optionally restricting the gallery id.
 *
 * Hash equality alone is not access authorization: expiration, visibility and
 * NSFW/password policy belong to the service. With no positive ID restriction,
 * ties select updated_at DESC then id DESC. The full result contains credentials.
 *
 * @param string $tokenHash SHA-256 access token hash.
 * @param int $galleryId Optional gallery identifier restriction.
 * @return GalleryDatabaseRow|null Raw sensitive row, or null when the hash/ID lookup finds nothing.
 */
function gallery_model_find_by_access_token_hash(
    string $tokenHash,
    int $galleryId = 0,
): ?array {
    if ($galleryId > 0) {
        $stmt = db()->prepare(
            'SELECT * FROM galleries WHERE id = ? AND access_token_hash = ? LIMIT 1',
        );
        $stmt->execute([$galleryId, $tokenHash]);
    } else {
        $stmt = db()->prepare(
            'SELECT * FROM galleries WHERE access_token_hash = ? ORDER BY updated_at DESC, id DESC LIMIT 1',
        );
        $stmt->execute([$tokenHash]);
    }
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Return public physical root galleries with direct public image counts.
 *
 * Roots are strictly parent_id IS NULL. Password and NSFW access are not
 * checked here; image_count includes only public images without a slash in
 * relative_path, not descendants or access-filtered viewer totals.
 *
 * @param bool $requireListedAccess Whether access_listing must be listed.
 * @return list<GalleryDatabaseRow&array{image_count:int|string}> Full sensitive rows ordered by sort_order/title, with direct public-image counts.
 */
function gallery_model_public_root_rows(bool $requireListedAccess): array
{
    $sql = "SELECT g.*, COUNT(i.id) AS image_count
        FROM galleries g
        LEFT JOIN images i ON i.gallery_id = g.id AND i.visibility = 'public' AND i.relative_path NOT LIKE '%/%'
        WHERE g.visibility = 'public'";
    if ($requireListedAccess) {
        $sql .= " AND g.access_listing = 'listed'";
    }
    $sql .= ' AND g.parent_id IS NULL GROUP BY g.id ORDER BY g.sort_order, g.title';
    return db()->query($sql)->fetchAll();
}

/**
 * Count physical cards in an Admin mutation's parent/root render context.
 *
 * Positive-parent counts include all direct children. Root counts require
 * public visibility and optionally listed access, matching the physical-root
 * query; neither branch counts Smart Gallery placements or enforces passwords.
 *
 * @param int $parentGalleryId Positive parent ID, or zero for the public root index.
 * @param bool $requireListedAccess Whether root policy requires the verified access_listing column.
 * @return int Full context count, never a paginated subset.
 */
function gallery_model_mutation_context_count(
    int $parentGalleryId,
    bool $requireListedAccess,
): int {
    if ($parentGalleryId > 0) {
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM galleries WHERE parent_id = ?',
        );
        $stmt->execute([$parentGalleryId]);
    } else {
        $stmt = db()->query(
            'SELECT COUNT(*) FROM galleries g WHERE g.parent_id IS NULL'
                . gallery_model_public_listing_filter_sql(
                    'g',
                    true,
                    $requireListedAccess,
                ),
        );
    }
    return max(0, (int) $stmt->fetchColumn());
}

/**
 * Clear all explicit gallery background-source overrides.
 *
 * Sets non-null background_source values to NULL plus updated_at. Does not
 * remove uploaded backgrounds or update sidecars; services synchronize those.
 *
 * @param string $now SQL timestamp written to updated_at.
 * @return int Number of rows reported as changed.
 */
function gallery_model_clear_background_sources(string $now): int
{
    $stmt = db()->prepare(
        'UPDATE galleries SET background_source = NULL, updated_at = ?, edit_revision = edit_revision + 1 WHERE background_source IS NOT NULL',
    );
    $stmt->execute([$now]);
    return $stmt->rowCount();
}

/**
 * Build the model-owned public listing predicate for a fixed gallery alias.
 *
 * No SQL is executed. publicOnly=false returns empty before checking the alias.
 * This predicate is only listing eligibility, not password/NSFW authorization.
 *
 * @param string $alias Trusted model-selected SQL alias.
 * @param bool $publicOnly Whether public visibility filtering is required.
 * @param bool $requireListedAccess Whether access_listing must be listed.
 * @return string Hardcoded SQL predicate prefixed with AND, or an empty string.
 * @throws InvalidArgumentException If public filtering is requested with an alias other than g.
 */
function gallery_model_public_listing_filter_sql(
    string $alias,
    bool $publicOnly,
    bool $requireListedAccess,
): string {
    if (!$publicOnly) {
        return '';
    }
    if (!in_array($alias, ['g'], true)) {
        throw new InvalidArgumentException(
            'Unsupported gallery model SQL alias.',
        );
    }

    $sql = " AND {$alias}.visibility = 'public'";
    if ($requireListedAccess) {
        $sql .= " AND {$alias}.access_listing = 'listed'";
    }
    return $sql;
}

/**
 * Return direct child gallery rows for multiple parents with direct public-image counts.
 *
 * Empty input performs no query. Access listing is used only when publicOnly
 * is true; image counts always exclude nonpublic and nested-path images.
 * Results are ordered by parent_id, sort_order and title without ID tie-breaking.
 *
 * @param array<int,int> $parentIds Positive parent gallery identifiers.
 * @param bool $publicOnly Whether only publicly listable gallery rows are eligible.
 * @param bool $requireListedAccess Whether public access_listing must be listed.
 * @return list<GalleryDatabaseRow&array{image_count:int|string}> Full sensitive child rows and direct public-image counts; no service access filtering.
 */
function gallery_model_child_rows_for_parents(
    array $parentIds,
    bool $publicOnly,
    bool $requireListedAccess,
): array {
    if ($parentIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($parentIds), '?'));
    $sql =
        "SELECT g.*, COUNT(i.id) AS image_count
        FROM galleries g
        LEFT JOIN images i ON i.gallery_id = g.id AND i.visibility = 'public' AND i.relative_path NOT LIKE '%/%'
        WHERE g.parent_id IN ("
        . $placeholders
        . ')'
        . gallery_model_public_listing_filter_sql(
            'g',
            $publicOnly,
            $requireListedAccess,
        )
        . ' GROUP BY g.id ORDER BY g.parent_id, g.sort_order, g.title';
    $stmt = db()->prepare($sql);
    $stmt->execute($parentIds);
    return $stmt->fetchAll();
}

/**
 * Return descendant gallery rows below one or more roots with direct public-image counts.
 *
 * Folder-path LIKE membership, not parent_id recursion, selects descendants.
 * A root is excluded from its own branch but may belong to another input root.
 * Stored path wildcards are not escaped here. Overlapping roots are grouped by
 * descendant ID; DISTINCT prevents their join from multiplying image counts.
 *
 * @param array<int,int> $rootIds Positive root gallery identifiers.
 * @param bool $publicOnly Whether only publicly listable descendants are eligible.
 * @param bool $requireListedAccess Whether public access_listing must be listed.
 * @return list<GalleryDatabaseRow&array{image_count:int|string}> Full sensitive descendants ordered by parent_id/sort_order/title; direct public counts are not access authorization.
 */
function gallery_model_descendant_rows_for_roots(
    array $rootIds,
    bool $publicOnly,
    bool $requireListedAccess,
): array {
    if ($rootIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($rootIds), '?'));
    $sql =
        "SELECT g.*, COUNT(DISTINCT i.id) AS image_count
        FROM galleries root
        JOIN galleries g ON g.folder_path LIKE CONCAT(root.folder_path, '/%')
        LEFT JOIN images i ON i.gallery_id = g.id AND i.visibility = 'public' AND i.relative_path NOT LIKE '%/%'
        WHERE root.id IN ("
        . $placeholders
        . ')'
        . gallery_model_public_listing_filter_sql(
            'g',
            $publicOnly,
            $requireListedAccess,
        )
        . ' GROUP BY g.id ORDER BY g.parent_id, g.sort_order, g.title';
    $stmt = db()->prepare($sql);
    $stmt->execute($rootIds);
    return $stmt->fetchAll();
}

/**
 * Return every root-to-descendant gallery membership row for branch counting.
 *
 * Includes each root itself and preserves a separate membership for every
 * overlapping input root. Uses unescaped stored folder-path LIKE prefixes,
 * applies only listing predicates, and specifies no result ordering.
 *
 * @param array<int,int> $rootIds Positive root gallery identifiers.
 * @param bool $publicOnly Whether only publicly listable descendants are eligible.
 * @param bool $requireListedAccess Whether public access_listing must be listed.
 * @return list<GalleryDatabaseRow&array{root_id:int|string}> Full sensitive member rows with their requested root ID; no image count or deduplication across roots.
 */
function gallery_model_branch_descendant_rows(
    array $rootIds,
    bool $publicOnly,
    bool $requireListedAccess,
): array {
    if ($rootIds === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($rootIds), '?'));
    $sql =
        "SELECT root.id AS root_id, g.*
        FROM galleries root
        JOIN galleries g ON g.folder_path = root.folder_path OR g.folder_path LIKE CONCAT(root.folder_path, '/%')
        WHERE root.id IN ("
        . $placeholders
        . ')'
        . gallery_model_public_listing_filter_sql(
            'g',
            $publicOnly,
            $requireListedAccess,
        );
    $stmt = db()->prepare($sql);
    $stmt->execute($rootIds);
    return $stmt->fetchAll();
}

/**
 * Fetch one gallery row by numeric identifier.
 *
 * @param int $galleryId Gallery identifier.
 * @return GalleryDatabaseRow|null Raw sensitive row or null; no authorization, locking, localization or cache lookup.
 */
function gallery_model_find_by_id(int $galleryId): ?array
{
    $stmt = db()->prepare('SELECT * FROM galleries WHERE id = ?');
    $stmt->execute([$galleryId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Lock one complete gallery row inside the caller's live-authority transaction.
 *
 * @param int $galleryId Positive selected gallery identifier.
 * @return GalleryDatabaseRow|null Locked raw row, or null when it no longer exists.
 * @throws RuntimeException When the required transaction is not active.
 */
function gallery_model_linked_visibility_lock(int $galleryId): ?array
{
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Linked gallery transaction is unavailable.');
    }
    $stmt = $pdo->prepare('SELECT * FROM galleries WHERE id = ? FOR UPDATE');
    $stmt->execute([$galleryId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Hold a gallery row stable in an independent transaction without DB writes.
 *
 * @param int $galleryId Positive gallery identifier selected by the operator.
 * @param callable(GalleryDatabaseRow):array<string,int|string|bool|null> $inspect
 *     Trusted callback that can inspect or reconcile storage without SQL writes.
 * @return array<string,int|string|bool|null> Bounded result from the callback.
 * @throws Throwable When the transaction, locked row or inspection is unavailable.
 */
function gallery_model_visibility_inspect(int $galleryId, callable $inspect): array
{
    $pdo = db();
    if ($galleryId <= 0 || $pdo->inTransaction()) {
        throw new RuntimeException('Gallery inspection transaction is unavailable.');
    }
    $pdo->beginTransaction();
    try {
        $row = gallery_model_linked_visibility_lock($galleryId);
        if (!is_array($row)) {
            throw new RuntimeException('Gallery inspection row is unavailable.');
        }
        $result = $inspect($row);
        gallery_model_assert_linked_creation_transaction();
        $pdo->rollBack();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/**
 * Update only visibility and advance the expected revision in an active transaction.
 *
 * @param int $galleryId Positive selected gallery identifier.
 * @param string $expectedRevision Exact canonical prior revision.
 * @param string $visibility Validated storage visibility value.
 * @return bool True when the guarded update changed exactly one row.
 * @throws RuntimeException When the required transaction is not active.
 */
function gallery_model_linked_visibility_update(
    int $galleryId,
    string $expectedRevision,
    string $visibility,
): bool {
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Linked gallery transaction is unavailable.');
    }
    $stmt = $pdo->prepare(
        'UPDATE galleries SET visibility = ?, updated_at = UTC_TIMESTAMP(), '
        . 'edit_revision = edit_revision + 1 WHERE id = ? AND edit_revision = ?',
    );
    $stmt->execute([$visibility, $galleryId, $expectedRevision]);
    return $stmt->rowCount() === 1;
}

/**
 * Fetch one gallery row by the legacy slug column, not clean url_slug/url_path.
 *
 * @param string $slug Candidate slug compared using the database collation.
 * @return GalleryDatabaseRow|null Raw sensitive row or null, without visibility/access filtering.
 */
function gallery_model_find_by_slug(string $slug): ?array
{
    $stmt = db()->prepare('SELECT * FROM galleries WHERE slug = ?');
    $stmt->execute([$slug]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Fetch one gallery row by normalized folder-path hash.
 *
 * @param string $folderPathHash SHA-256 normalized folder path hash.
 * @return GalleryDatabaseRow|null Raw sensitive row or null; caller computes/normalizes the hash and enforces access.
 */
function gallery_model_find_by_folder_path_hash(string $folderPathHash): ?array
{
    $stmt = db()->prepare('SELECT * FROM galleries WHERE folder_path_hash = ?');
    $stmt->execute([$folderPathHash]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Return nonempty stored gallery folder paths without additional normalization.
 *
 * @return list<string> Nonempty stored paths in unspecified database order; whitespace and duplicates are not removed.
 */
function gallery_model_folder_paths(): array
{
    $rows = db()
        ->query('SELECT folder_path FROM galleries')
        ->fetchAll(\PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map('strval', $rows), /**
     * Exclude only empty path values after converting fetched scalars to strings.
     * @param string $path Stored folder path, not normalized by this filter.
     * @return bool True for any nonempty string, including whitespace.
     * @author Rudolf Klusal
     */ static fn(string $path): bool => $path !== ''));
}

/** Mark one derived attachment snapshot unavailable before its source changes.
 * @param int $galleryId Persisted physical gallery identifier.
 * @param string $kind Attachment kind: `pdf` or `music`.
 * @return string Fresh opaque generation token required to publish the corresponding snapshot.
 */
function gallery_model_attachment_usage_mark_dirty(
    int $galleryId,
    string $kind,
): string {
    if ($galleryId <= 0 || !in_array($kind, ['pdf', 'music'], true)) {
        throw new \InvalidArgumentException('Invalid attachment usage identity.');
    }
    $revision = bin2hex(random_bytes(GALLERY_ATTACHMENT_USAGE_REVISION_BYTES));
    db()->prepare(
        "INSERT INTO gallery_attachment_usage_state "
        . "(gallery_id, kind, state, revision, updated_at) "
        . "VALUES (?, ?, 'dirty', ?, NOW()) "
        . "ON DUPLICATE KEY UPDATE state = 'dirty', revision = VALUES(revision), updated_at = NOW()",
    )->execute([$galleryId, $kind, $revision]);
    return $revision;
}

/** Insert a ready-empty snapshot only when no source generation exists yet.
 * @param int $galleryId Persisted physical gallery identifier.
 * @param string $kind Attachment kind: `pdf` or `music`.
 * @return bool True when this call seeded the state; existing dirty or ready generations remain untouched.
 */
function gallery_model_attachment_usage_seed_empty(
    int $galleryId,
    string $kind,
): bool {
    if ($galleryId <= 0 || !in_array($kind, ['pdf', 'music'], true)) {
        throw new \InvalidArgumentException('Invalid attachment usage identity.');
    }
    $revision = bin2hex(random_bytes(GALLERY_ATTACHMENT_USAGE_REVISION_BYTES));
    $statement = db()->prepare(
        "INSERT IGNORE INTO gallery_attachment_usage_state "
        . '(gallery_id, kind, state, revision, updated_at) '
        . "VALUES (?, ?, 'ready', ?, NOW())",
    );
    $statement->execute([$galleryId, $kind, $revision]);
    return $statement->rowCount() === 1;
}

/** Replace one already-dirtied attachment snapshot atomically.
 * @param int $galleryId Persisted physical gallery identifier.
 * @param string $kind Attachment kind: `pdf` or `music`.
 * @param list<array{source_id:string,sha256:?string,asset_id:?string,album_id:?int,hidden:bool}> $items Validated source rows, with exactly one of digest, canonical asset, or album reference.
 * @param string $revision Generation token returned by the preceding dirty mark.
 * @return bool True when this publisher still owned the generation and installed all rows.
 * @throws \RuntimeException When a source row is invalid or persistence fails.
 */
function gallery_model_attachment_usage_replace(
    int $galleryId,
    string $kind,
    array $items,
    string $revision,
): bool {
    if ($galleryId <= 0 || !in_array($kind, ['pdf', 'music'], true)) {
        throw new \InvalidArgumentException('Invalid attachment usage identity.');
    }
    if (preg_match('/^[a-f0-9]{32}$/D', $revision) !== 1) {
        throw new \InvalidArgumentException('Invalid attachment usage generation.');
    }
    foreach ($items as $item) {
        $hasDigest = is_string($item['sha256'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/D', $item['sha256']) === 1;
        $hasAsset = is_string($item['asset_id'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/D', $item['asset_id']) === 1;
        $hasAlbum = is_int($item['album_id'] ?? null)
            && $item['album_id'] > 0;
        if (
            !is_string($item['source_id'] ?? null)
            || $item['source_id'] === ''
            || strlen($item['source_id']) > GALLERY_ATTACHMENT_USAGE_SOURCE_ID_BYTES
            || (int) $hasDigest + (int) $hasAsset + (int) $hasAlbum !== 1
            || !is_bool($item['hidden'] ?? null)
        ) {
            throw new \RuntimeException('Invalid attachment usage item.');
        }
    }
    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $current = $pdo->prepare(
            'SELECT revision, state FROM gallery_attachment_usage_state '
            . 'WHERE gallery_id = ? AND kind = ? FOR UPDATE',
        );
        $current->execute([$galleryId, $kind]);
        $currentRow = $current->fetch(\PDO::FETCH_ASSOC);
        if (
            !is_array($currentRow)
            || (string) $currentRow['revision'] !== $revision
            || (string) $currentRow['state'] !== 'dirty'
        ) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            return false;
        }
        $pdo->prepare(
            'DELETE FROM gallery_attachment_usage_items '
            . 'WHERE gallery_id = ? AND kind = ?',
        )->execute([$galleryId, $kind]);
        $insert = $pdo->prepare(
            'INSERT INTO gallery_attachment_usage_items '
            . '(gallery_id, kind, source_id, sha256, asset_id, album_id, hidden) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($items as $item) {
            $insert->execute([
                $galleryId,
                $kind,
                $item['source_id'],
                $item['sha256'],
                $item['asset_id'],
                $item['album_id'],
                $item['hidden'] ? 1 : 0,
            ]);
        }
        $ready = $pdo->prepare(
            "UPDATE gallery_attachment_usage_state "
            . "SET state = 'ready', updated_at = NOW() "
            . "WHERE gallery_id = ? AND kind = ? AND revision = ?",
        );
        $ready->execute([$galleryId, $kind, $revision]);
        if ($ready->rowCount() !== 1) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            return false;
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return true;
    } catch (\Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/** Read digest rows for ready snapshots in the requested descendant set.
 * @param list<int> $galleryIds Descendant gallery identifiers already filtered by public access.
 * @param string $kind Attachment kind: `pdf` or `music`.
 * @param PDO|null $connection Explicit installer/migration connection, or null
 *     to use the configured application database.
 * @return array{states:array<int,string>,items:list<array{gallery_id:int,sha256:?string,hidden:bool}>} Snapshot statuses and canonical public-visibility source digests.
 */
function gallery_model_attachment_usage_rows(
    array $galleryIds,
    string $kind,
    ?PDO $connection = null,
): array {
    if ($galleryIds === [] || !in_array($kind, ['pdf', 'music'], true)) {
        return ['states' => [], 'items' => []];
    }
    $marks = implode(',', array_fill(0, count($galleryIds), '?'));
    $stateMap = [];
    $musicJoins = $kind === 'music'
        ? ' LEFT JOIN music_album_songs mas ON mas.album_id = u.album_id '
            . 'LEFT JOIN music_repository_assets album_asset ON '
            . 'album_asset.id = (SELECT canonical_asset.id '
            . 'FROM music_repository_assets canonical_asset '
            . 'WHERE canonical_asset.song_id = mas.song_id '
            . 'ORDER BY canonical_asset.created_at, canonical_asset.id LIMIT 1) '
            . 'LEFT JOIN music_repository_assets direct_asset '
            . 'ON direct_asset.id = u.asset_id '
        : '';
    $digestExpression = $kind === 'music'
        ? 'CASE WHEN u.asset_id IS NOT NULL THEN direct_asset.sha256 '
            . 'WHEN u.album_id IS NOT NULL THEN album_asset.sha256 '
            . 'ELSE u.sha256 END'
        : 'u.sha256';
    $items = ($connection ?? db())->prepare(
        'SELECT s.gallery_id, s.state, ' . $digestExpression
        . ' AS sha256, u.hidden FROM gallery_attachment_usage_state s '
        . 'LEFT JOIN gallery_attachment_usage_items u '
        . 'ON u.gallery_id = s.gallery_id AND u.kind = s.kind '
        . $musicJoins
        . "WHERE s.kind = ? AND s.gallery_id IN ($marks)",
    );
    $items->execute(array_merge([$kind], $galleryIds));
    $rows = [];
    foreach ($items->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $galleryId = (int) $row['gallery_id'];
        $stateMap[$galleryId] = (string) $row['state'];
        if ((string) $row['state'] !== 'ready' || $row['hidden'] === null) {
            continue;
        }
        $rows[] = [
            'gallery_id' => $galleryId,
            'sha256' => is_string($row['sha256']) ? $row['sha256'] : null,
            'hidden' => (bool) $row['hidden'],
        ];
    }
    return ['states' => $stateMap, 'items' => $rows];
}

/**
 * Generate a unique gallery slug from a human-readable title.
 *
 * Tries slugify(title), then suffixes -2, -3 and so on. This read-only search
 * does not reserve the result; the service guard and unique index remain
 * necessary to handle another writer choosing the same slug before insertion.
 *
 * @param string $title Human-readable gallery title.
 * @param int $excludeGalleryId Existing gallery identifier excluded from collision checks.
 * @param int|null $maxAttempts Maximum checked candidates, or null for the historical unbounded search.
 * @return string Normalized candidate unused by another row at the time of its last lookup.
 * @throws RuntimeException When an explicitly bounded search is exhausted.
 */
function gallery_model_unique_slug(
    string $title,
    int $excludeGalleryId = 0,
    ?int $maxAttempts = null,
): string {
    if ($maxAttempts !== null && $maxAttempts <= 0) {
        throw new RuntimeException('Gallery slug search limit is invalid.');
    }
    $base = slugify($title);
    $slug = $base;
    $counter = 2;
    // The base candidate is the first permitted lookup.
    $attempts = 1;
    while (gallery_model_slug_exists($slug, $excludeGalleryId)) {
        if ($maxAttempts !== null && $attempts >= $maxAttempts) {
            throw new RuntimeException('Gallery slug search limit was reached.');
        }
        $slug = append_numbered_slug_suffix($base, (string) $counter);
        $counter++;
        $attempts++;
    }
    return $slug;
}

/**
 * Insert one gallery row using the explicitly supported persistence columns.
 *
 * Optional schema-aware fields may be omitted by callers when the respective
 * migration is unavailable. The model validates column names before composing
 * the INSERT statement so service orchestration never needs direct SQL access.
 * Required values, normalization, feature policy, folder creation and uniqueness
 * are caller/database responsibilities. No transaction or writer lease is opened.
 * This allowlist intentionally excludes credential hashes/display tokens and
 * edit_revision; the database supplies defaults for omitted supported columns.
 *
 * @param array{
 *   parent_id?:int|null,folder_path?:string,folder_path_hash?:string,slug?:string,title?:string,
 *   description?:string|null,sort_order?:int,visibility?:string,scheduled_publish_at?:string|null,voting_enabled?:int,show_filenames?:int,newest_uploads_first?:int,
 *   content_language?:string|null,description_layout?:string|null,count_badge_visibility?:string|null,
 *   lightbox_browsing_mode?:string|null,presentation_json?:string|null,
 *   gallery_date?:string|null,gallery_date_end?:string|null,
 *   grid_columns?:int|null,grid_rows?:int|null,grid_use_for_subgalleries?:int,
 *   thumbnail_min_size?:int|null,thumbnail_max_size?:int|null,access_mode?:string,access_listing?:string,
 *   cover_image_path?:string|null,banner_image_path?:string|null,logo_image_path?:string|null,
 *   separator_image_path?:string|null,background_source?:string|null,created_at?:string,updated_at?:string
 * } $fields Nonempty service-normalized insertion map; optional notation describes omission, not permission to omit database-required values.
 * @return int Newly created gallery identifier.
 * @throws InvalidArgumentException For an empty map or an unsupported column name.
 */
function gallery_model_insert(array $fields): int
{
    if ($fields === []) {
        throw new InvalidArgumentException(
            'Gallery insert fields cannot be empty.',
        );
    }

    $allowedColumns = [
        'parent_id',
        'folder_path',
        'folder_path_hash',
        'slug',
        'title',
        'description',
        'sort_order',
        'visibility',
        'scheduled_publish_at',
        'voting_enabled',
        'show_filenames',
        'newest_uploads_first',
        'content_language',
        'description_layout',
        'count_badge_visibility',
        'lightbox_browsing_mode',
        'presentation_json',
        'gallery_date',
        'gallery_date_end',
        'grid_columns',
        'grid_rows',
        'grid_use_for_subgalleries',
        'thumbnail_min_size',
        'thumbnail_max_size',
        'access_mode',
        'access_listing',
        'cover_image_path',
        'banner_image_path',
        'logo_image_path',
        'separator_image_path',
        'background_source',
        'created_at',
        'updated_at',
    ];

    $columns = [];
    $values = [];
    foreach ($fields as $column => $value) {
        if (!is_string($column) || !in_array($column, $allowedColumns, true)) {
            throw new InvalidArgumentException(
                'Unsupported gallery insert field.',
            );
        }
        $columns[] = $column;
        $values[] = $value;
    }

    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO galleries ('
            . implode(', ', $columns)
            . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?'))
            . ')',
    );
    $stmt->execute($values);
    return (int) $pdo->lastInsertId();
}

/**
 * Require the still-active transaction owning a linked gallery creation.
 *
 * @return void Returns only while the shared database transaction remains active.
 * @throws RuntimeException When an earlier database error ended the transaction.
 */
function gallery_model_assert_linked_creation_transaction(): void
{
    if (!db()->inTransaction()) {
        throw new RuntimeException('Linked gallery transaction is unavailable.');
    }
}

/**
 * Insert a linked gallery only while its caller-owned transaction remains live.
 *
 * @param array<string,int|string|null> $fields Normalized gallery column values.
 * @return int New gallery identifier, still uncommitted.
 * @throws RuntimeException When the owned transaction has ended.
 */
function gallery_model_insert_linked_owned(array $fields): int
{
    gallery_model_assert_linked_creation_transaction();
    return gallery_model_insert($fields);
}

/**
 * Calculate a sort order that places a newly created gallery before its siblings.
 *
 * Nonpositive parent IDs select NULL-parent roots. Empty scopes yield -10;
 * no row or ordering position is reserved by this read.
 *
 * @param int $parentGalleryId Parent gallery identifier, or zero for root galleries.
 * @return int Sort order preceding the current first sibling by ten.
 */
function gallery_model_prepend_sort_order(int $parentGalleryId): int
{
    if ($parentGalleryId > 0) {
        $stmt = db()->prepare(
            'SELECT COALESCE(MIN(sort_order), 0) FROM galleries WHERE parent_id = ?',
        );
        $stmt->execute([$parentGalleryId]);
    } else {
        $stmt = db()->query(
            'SELECT COALESCE(MIN(sort_order), 0) FROM galleries WHERE parent_id IS NULL',
        );
    }
    return (int) $stmt->fetchColumn() - 10;
}

/**
 * Return whether the galleries table exposes the custom cover-image path column.
 *
 * Legacy observation only: missing metadata and any inspection exception both
 * become false. Do not use this as a three-state mutation authorization check.
 *
 * @return bool True for a returned column row; false for absence or unknown inspection failure.
 */
function gallery_model_cover_image_path_column_exists(): bool
{
    try {
        $stmt = db()->query(
            "SHOW COLUMNS FROM galleries LIKE 'cover_image_path'",
        );
        return (bool) $stmt->fetch();
    } catch (\Throwable) {
        return false;
    }
}

/**
 * Persist the selected gallery cover image identifier.
 *
 * Updates only the row's linked cover and timestamp. Does not verify image
 * ownership, resolve descendants, clear cover_image_path or refresh sidecars.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $imageId Cover image identifier.
 * @param string $now SQL timestamp written to updated_at.
 * @return void Executes the cover UPDATE; an absent gallery is not reported.
 */
function gallery_model_set_cover_image_id(
    int $galleryId,
    int $imageId,
    string $now,
): void {
    $stmt = db()->prepare(
        'UPDATE galleries SET cover_image_id = ?, updated_at = ?, edit_revision = edit_revision + 1 WHERE id = ?',
    );
    $stmt->execute([$imageId, $now, $galleryId]);
}

/**
 * Persist the optional gallery cover asset relative path.
 *
 * Does not validate or create/delete the asset, clear cover_image_id, or refresh
 * sidecars. The service must verify schema and retain filesystem writer ownership.
 *
 * @param int $galleryId Gallery identifier.
 * @param ?string $relativePath Relative cover asset path, or null to clear it.
 * @param string $now SQL timestamp written to updated_at.
 * @return void Executes the path UPDATE; an absent gallery is not reported.
 */
function gallery_model_set_cover_image_path(
    int $galleryId,
    ?string $relativePath,
    string $now,
): void {
    $stmt = db()->prepare(
        'UPDATE galleries SET cover_image_path = ?, updated_at = ?, edit_revision = edit_revision + 1 WHERE id = ?',
    );
    $stmt->execute([$relativePath, $now, $galleryId]);
}

/**
 * Return whether the galleries table exposes the per-gallery background source column.
 *
 * Legacy observation only: false conflates confirmed absence and inspection
 * failure, so it must not authorize security-sensitive or destructive changes.
 *
 * @return bool True for a returned column row; false for absence or any inspection exception.
 */
function gallery_model_background_source_column_exists(): bool
{
    try {
        $stmt = db()->query(
            "SHOW COLUMNS FROM galleries LIKE 'background_source'",
        );
        return (bool) $stmt->fetch();
    } catch (\Throwable) {
        return false;
    }
}

/**
 * Return gallery date-maintenance rows in folder order.
 *
 * @param bool $includeRangeEnd Whether gallery_date_end is available.
 * @return list<array{id:int|string,parent_id:int|string|null,folder_path:string,title:string,gallery_date:string|null,gallery_date_end:string|null}> All galleries in folder order; range end is an explicit null projection when unavailable.
 */
function gallery_model_date_suggestion_rows(bool $includeRangeEnd): array
{
    $selects = ['id', 'parent_id', 'folder_path', 'title', 'gallery_date'];
    $selects[] = $includeRangeEnd
        ? 'gallery_date_end'
        : 'NULL AS gallery_date_end';
    return db()
        ->query(
            'SELECT '
                . implode(', ', $selects)
                . ' FROM galleries ORDER BY folder_path',
        )
        ->fetchAll();
}

/**
 * Return all gallery rows in stable folder-path order.
 *
 * @return list<GalleryDatabaseRow> Entire unfiltered catalog, including credentials and private paths; not a bounded picker or safe response payload.
 */
function gallery_model_all_rows_by_folder_path(): array
{
    return db()
        ->query('SELECT * FROM galleries ORDER BY folder_path')
        ->fetchAll();
}

/**
 * Clear every explicit gallery-grid override.
 *
 * Sets dimensions to NULL, restores grid_use_for_subgalleries=1 and timestamps
 * only matching rows. Does not clear sidecar copies or change global defaults.
 *
 * @param string $now SQL timestamp written to updated_at.
 * @return int Number of rows reported as changed.
 */
function gallery_model_reset_grid_overrides(string $now): int
{
    $stmt = db()->prepare(
        'UPDATE galleries SET grid_columns = NULL, grid_rows = NULL, grid_use_for_subgalleries = 1, updated_at = ?, edit_revision = edit_revision + 1 WHERE grid_columns IS NOT NULL OR grid_rows IS NOT NULL OR grid_use_for_subgalleries <> 1',
    );
    $stmt->execute([$now]);
    return $stmt->rowCount();
}

/**
 * Return imported gallery identifiers in stable folder-path order.
 *
 * @return list<int> Every catalog gallery ID, cast to int and ordered by stored folder_path.
 */
function gallery_model_ids_by_folder_path(): array
{
    $rows = db()
        ->query('SELECT id FROM galleries ORDER BY folder_path')
        ->fetchAll(\PDO::FETCH_COLUMN);
    return array_map('intval', $rows);
}

/**
 * Find a direct child by title equality under the database collation.
 *
 * Returns the first sort_order/id match without visibility or access filtering.
 * A zero parent is compared literally and does not select NULL-parent roots.
 *
 * @param int $parentGalleryId Parent gallery identifier.
 * @param string $title Title lookup value; case/accent equality is determined by the SQL collation.
 * @return GalleryDatabaseRow|null Full sensitive child row or null; caller decides whether it can be used.
 */
function gallery_model_find_child_by_title(
    int $parentGalleryId,
    string $title,
): ?array {
    $stmt = db()->prepare(
        'SELECT * FROM galleries WHERE parent_id = ? AND title = ? ORDER BY sort_order, id LIMIT 1',
    );
    $stmt->execute([$parentGalleryId, $title]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Return direct child gallery identifiers in stable display order.
 *
 * Uses sort_order then id, with no visibility filtering; parent zero is not NULL.
 *
 * @param int $parentGalleryId Parent gallery identifier.
 * @return list<int> Matching direct child IDs cast to int, or an empty list.
 */
function gallery_model_direct_child_ids(int $parentGalleryId): array
{
    $stmt = db()->prepare(
        'SELECT id FROM galleries WHERE parent_id = ? ORDER BY sort_order, id',
    );
    $stmt->execute([$parentGalleryId]);
    return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
}

/**
 * Return one gallery branch as identifiers ordered from parent to descendants.
 *
 * Normalizes separators and outer slashes only. The LIKE prefix is not escaped
 * for '%'/'_' in stored paths. If no rows match (or the path is empty), a
 * positive supplied ID is returned without checking whether that row exists.
 *
 * @param int $galleryId Fallback identity, not an additional query restriction.
 * @param string $folderPath Requested branch path; caller supplies a current validated snapshot.
 * @return list<int> Path-matched IDs ordered by path length/path/id, or the documented singleton/empty fallback.
 */
function gallery_model_branch_ids_by_folder_path(
    int $galleryId,
    string $folderPath,
): array {
    $folderPath = trim(str_replace('\\', '/', $folderPath), '/');
    if ($folderPath === '') {
        return $galleryId > 0 ? [$galleryId] : [];
    }
    $stmt = db()->prepare(
        'SELECT id FROM galleries WHERE folder_path = ? OR folder_path LIKE ? ORDER BY CHAR_LENGTH(folder_path), folder_path, id',
    );
    $stmt->execute([$folderPath, $folderPath . '/%']);
    $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    return $ids !== [] ? $ids : ($galleryId > 0 ? [$galleryId] : []);
}

/**
 * Persist gallery thumbnail bounds shared by the supported thumbnail renderers.
 *
 * Deduplicates positive IDs before one timestamped UPDATE. Does not validate
 * min/max ordering, inspect schema, select descendants or regenerate derivatives.
 *
 * @param list<int|string> $galleryIds Explicit selection, integer-normalized before filtering.
 * @param int|null $minSize Service-validated minimum pixel bound, or null for inherited/default behavior.
 * @param int|null $maxSize Service-validated maximum pixel bound, or null for inherited/default behavior.
 * @param string $now Shared SQL timestamp written to selected rows.
 * @return int Number of rows reported as changed.
 */
function gallery_model_set_thumbnail_bounds(
    array $galleryIds,
    ?int $minSize,
    ?int $maxSize,
    string $now,
): int {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $galleryIds),
        /**
         * Exclude invalid nonpositive IDs before building the thumbnail-bound update.
         * @param int $id Integer-normalized submitted gallery identifier.
         * @return bool Whether the ID remains in the explicit update selection.
         * @author Rudolf Klusal
         */ static fn(int $id): bool => $id > 0,
    )));
    if ($ids === []) {
        return 0;
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        'UPDATE galleries SET thumbnail_min_size = ?, thumbnail_max_size = ?, updated_at = ?, edit_revision = edit_revision + 1 WHERE id IN ('
            . $placeholders
            . ')',
    );
    $stmt->execute(array_merge([$minSize, $maxSize, $now], $ids));
    return $stmt->rowCount();
}

/**
 * Read a bounded page of local album labels for an administrator source selector.
 * Eligibility remains service-owned; no paths, credentials or remote content leave this query.
 *
 * @param int $afterId Exclusive local gallery cursor.
 * @param int $limit Maximum rows including the service's lookahead row.
 * @return list<array{id:int|string,title:string}> Local labels in stable ID order.
 */
function gallery_model_source_picker_page(int $afterId, int $limit): array
{
    if ($afterId < 0 || $limit < 1) {
        throw new InvalidArgumentException('Invalid source picker bounds.');
    }
    $statement = db()->prepare('SELECT id, title FROM galleries WHERE id > ? ORDER BY id LIMIT '
        . $limit);
    $statement->execute([$afterId]);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Read only due identities, bounded before acquiring any writer ownership.
 * @param string $nowUtc Inclusive UTC deadline in SQL datetime format.
 * @param int $limit Service-owned maximum number of rows for this visit.
 * @param string $afterDeadline Optional UTC keyset cursor, empty starts at the oldest due row.
 * @param int $afterId Identity paired with the cursor deadline; zero starts before all rows.
 * @return list<array{id:int|string,scheduled_publish_at:string}> Due identities in deadline order.
 */
function gallery_publication_model_due(
    string $nowUtc,
    int $limit,
    string $afterDeadline = '',
    int $afterId = 0,
): array {
    // DATETIME's supported MySQL lower boundary, paired with identity zero,
    // includes every valid stored deadline without comparing dates to ''.
    $afterDeadline = $afterDeadline !== ''
        ? $afterDeadline
        : '1000-01-01 00:00:00';
    $statement = db()->prepare(
        'SELECT id, scheduled_publish_at FROM galleries'
        . ' WHERE scheduled_publish_at <= ?'
        . ' AND (scheduled_publish_at > ?'
        . ' OR (scheduled_publish_at = ? AND id > ?))'
        . ' ORDER BY scheduled_publish_at, id LIMIT ?',
    );
    $statement->bindValue(1, $nowUtc);
    $statement->bindValue(2, $afterDeadline);
    $statement->bindValue(3, $afterDeadline);
    $statement->bindValue(4, $afterId, PDO::PARAM_INT);
    $statement->bindValue(5, $limit, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Atomically publish and list an exact deadline under the common writer lease.
 * Scheduled Publish has the same discovery intent as explicit manual Publish;
 * password, NSFW, tokens and inherited access remain independent protections.
 * @param int $galleryId Live gallery identity verified by the service.
 * @param string $deadline Exact pending UTC deadline just re-read under ownership.
 * @param string $revision Exact revision just re-read under ownership.
 * @param string $nowUtc Inclusive UTC comparison time.
 * @param string $updatedAt Existing application-clock updated_at value.
 * @return bool True only for the single successful visibility transition.
 */
function gallery_publication_model_consume(
    int $galleryId,
    string $deadline,
    string $revision,
    string $nowUtc,
    string $updatedAt,
): bool {
    $statement = db()->prepare(
        "UPDATE galleries SET visibility = 'public', access_listing = 'listed',"
        . ' scheduled_publish_at = NULL, updated_at = ?,'
        . ' edit_revision = edit_revision + 1'
        . ' WHERE id = ? AND scheduled_publish_at = ?'
        . ' AND scheduled_publish_at <= ? AND edit_revision = ?'
        . " AND visibility IN ('private', 'unpublished', 'draft')",
    );
    $statement->execute([
        $updatedAt, $galleryId, $deadline, $nowUtc, $revision,
    ]);
    return $statement->rowCount() === 1;
}
