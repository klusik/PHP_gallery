<?php

/**
 * Project: PHP Gallery
 * Module Type: Controller
 * Purpose: Expose Smart Gallery administration, preview, public listing and rating endpoints.
 * Responsibilities:
 *   - Normalize requests and coordinate existing rule, access and presentation services.
 *   - Keep photo-card tag previews separate from complete quick-tag state.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/smart_galleries.php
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
/** Smart Gallery Admin CRUD, preview, public listing, and rating endpoints. */

declare(strict_types=1);

namespace Gallery\Controllers;

use InvalidArgumentException;
use Throwable;
use Gallery\Services\MutationSchemaUnavailableException;
use function Gallery\Core\admin_mutation_descriptor;
use function Gallery\Core\admin_mutation_error_envelope;
use function Gallery\Core\admin_mutation_panel_metadata;
use function Gallery\Core\admin_mutation_postcondition;
use function Gallery\Core\admin_mutation_public_gallery_context;
use function Gallery\Core\admin_mutation_success_envelope;
use function Gallery\Core\admin_wants_json;
use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\append_cms_head_extras;
use function Gallery\Core\admin_auth_remember_cookie_value;
use function Gallery\Core\cms_request_trace_mark;
use function Gallery\Core\csrf_field;
use function Gallery\Core\csrf_token;
use function Gallery\Core\current_user;
use function Gallery\Core\e;
use function Gallery\Core\flash_message;
use function Gallery\Core\gallery_public_url;
use function Gallery\Core\redirect_to;
use function Gallery\Core\render_footer;
use function Gallery\Core\register_public_browser_i18n_features;
use function Gallery\Core\render_header;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Core\image_alt_text;
use function Gallery\Core\image_public_media_url;
use function Gallery\Core\image_public_url;
use function Gallery\Services\find_gallery;
use function Gallery\Services\gallery_description_metadata_text;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\gallery_picker_source_rows;
use function Gallery\Services\download_capability_issue;
use function Gallery\Services\pagination_current_page;
use function Gallery\Services\pagination_grid_columns_class;
use function Gallery\Services\pagination_model;
use function Gallery\Views\view_render_pagination_controls;
use function Gallery\Views\view_public_seo_description_html;
use function Gallery\Services\smart_galleries_all;
use function Gallery\Services\smart_galleries_for_placement;
use function Gallery\Services\smart_gallery_count_images;
use function Gallery\Services\smart_gallery_delete;
use function Gallery\Services\smart_gallery_duplicate;
use function Gallery\Services\smart_gallery_empty_rules;
use function Gallery\Services\smart_gallery_find;
use function Gallery\Services\smart_gallery_find_public;
use function Gallery\Services\smart_gallery_find_public_by_id;
use function Gallery\Services\smart_gallery_effective_presentation;
use function Gallery\Services\smart_gallery_normalize_presentation;
use function Gallery\Services\smart_gallery_presentation_master_status;
use function Gallery\Services\smart_gallery_presentation_preferences;
use function Gallery\Services\smart_gallery_lightbox_fetch_images;
use function Gallery\Services\smart_gallery_image_position;
use function Gallery\Services\smart_gallery_map_payload;
use function Gallery\Services\smart_gallery_map_diagnostics;
use function Gallery\Services\smart_gallery_has_map_payload;
use function Gallery\Services\smart_gallery_source_summary;
use function Gallery\Services\smart_gallery_source_galleries;
use function Gallery\Services\smart_gallery_source_contexts;
use function Gallery\Services\smart_gallery_thumbnail_sizes;
use function Gallery\Services\smart_gallery_query_images;
use function Gallery\Services\smart_gallery_placement_galleries;
use function Gallery\Services\smart_gallery_remove_from_gallery;
use function Gallery\Services\smart_gallery_update_placement;
use function Gallery\Services\smart_gallery_rule_catalog;
use function Gallery\Services\smart_gallery_rules_from_json;
use function Gallery\Services\smart_gallery_rules_from_search;
use function Gallery\Services\smart_gallery_save;
use function Gallery\Services\t;
use function Gallery\Services\breadcrumb_style_picker_options;
use function Gallery\Services\theme_breadcrumb_style;
use function Gallery\Services\thumbnail_bundle;
use function Gallery\Services\thumbnail_bundles_preload;
use function Gallery\Services\public_thumbnail_render_picture_html;
use function Gallery\Services\public_thumbnail_rendering_mode;
use function Gallery\Services\public_thumbnail_rendering_modes;
use function Gallery\Services\admin_tag_rows;
use function Gallery\Services\image_tag_catalog;
use function Gallery\Services\tag_media_type_schema_state;
use function Gallery\Services\weighted_tag_suggestions_for_gallery;
use function Gallery\Services\admin_log_event;
use function Gallery\Services\current_votes_for_images;
use function Gallery\Services\current_viewer;
use function Gallery\Services\gallery_voting_allowed;
use function Gallery\Services\public_image_display_title;
use function Gallery\Services\thumbnail_bundle_url;
use function Gallery\Services\tags_for_entities;
use function Gallery\Services\theme_lightbox_browsing_mode;
use function Gallery\Services\gallery_lightbox_browsing_mode_options;
use function Gallery\Services\gallery_description_layout_options;
use function Gallery\Services\gallery_description_layout_label;
use function Gallery\Services\gallery_allows_gps_maps;
use function Gallery\Services\image_has_gps;
use function Gallery\Services\image_map_point;
use function Gallery\Services\public_render_profile_with_thumbnail_purpose;
use function Gallery\Services\public_render_profile_span;
use function Gallery\Services\translation_active_language;
use function Gallery\Services\content_localize_entities;
use function Gallery\Services\thumbnail_sizes;
use function Gallery\Services\thumbnail_url;
use function Gallery\Services\admin_thumbnail_bound_slider_state;
use function Gallery\Services\thumbnail_bound_pair_from_post;
use function Gallery\Services\pagination_photo_thumbnail_sizes_attribute;
use function Gallery\Services\viewer_favourites_for_image_ids;
use function Gallery\Services\viewer_favourites_storage_available;
use function Gallery\Services\viewer_collections_for_owner;
use function Gallery\Services\viewer_collections_storage_available;
use function Gallery\Services\viewer_remember_cookie_name;
use function Gallery\Services\viewer_source_image_can_reference;
use function Gallery\Services\admin_test_run_active;
use function Gallery\Services\admin_test_run_mark;
use function Gallery\Services\admin_test_run_record_component;
use const Gallery\Services\SMART_GALLERY_QUERY_MAX_PAGE_SIZE;
use const Gallery\Services\SMART_GALLERY_LIGHTBOX_MAX_WINDOW;
use const Gallery\Services\SMART_GALLERY_MAP_MAX_POINTS;
use const Gallery\Services\CMS_PAGINATION_MAX_COLUMNS;
use const Gallery\Services\CMS_PAGINATION_MAX_ROWS;
use const Gallery\Services\DOWNLOAD_CAPABILITY_RESOURCE_SMART_GALLERY;
use const Gallery\Services\DOWNLOAD_CAPABILITY_SCOPE_LEGACY;

/** Render and process Smart Gallery administration. @return void Emits the list/editor or canonical mutation response. */
function cms_admin_smart_galleries(): void
{
    require_admin();
    $id = max(0, (int) ($_GET['id'] ?? 0));
    $selected = $id > 0 ? smart_gallery_find($id) : null;
    $error = '';
    $previewCount = null;
    $previewImages = [];
    if (request_method() === 'POST') {
        verify_csrf();
        $action = (string) ($_POST['action'] ?? 'save');
        // Preview is a non-persistent editor operation and intentionally keeps its server-rendered HTML response.
        $wantsJson = admin_wants_json() && $action !== 'preview';
        try {
            if ($action === 'delete') {
                $deletedId = max(0, (int) ($_POST['id'] ?? 0));
                // $beforeDefinition and $beforePlacements preserve every public context invalidated by deletion.
                $beforeDefinition = $deletedId > 0
                    ? smart_gallery_find($deletedId)
                    : null;
                $beforePlacements = $deletedId > 0
                    ? smart_gallery_placement_galleries($deletedId)
                    : [];
                smart_gallery_delete($deletedId);
                admin_log_event(
                    'info',
                    'smart_gallery.deleted',
                    'Admin deleted a Smart Gallery definition.',
                    ['action' => 'delete'],
                    [
                        'category' => 'gallery',
                        'subject_type' => 'smart_gallery',
                        'subject_id' => $deletedId,
                    ],
                );
                $message = t('smart_gallery.deleted', 'Smart Gallery deleted.');
                if ($wantsJson) {
                    smart_gallery_admin_json_response(
                        $message,
                        admin_mutation_descriptor(
                            'smart_gallery.delete',
                            'smart_gallery',
                            'delete',
                            [$deletedId],
                        ),
                        0,
                        smart_gallery_admin_affected_contexts(
                            $deletedId,
                            $beforeDefinition,
                            null,
                            $beforePlacements,
                            [],
                        ),
                        url_for('admin_smart_galleries'),
                    );
                    return;
                }
                flash_message('smart_gallery_notice', $message);
                redirect_to(url_for('admin_smart_galleries'));
            }
            if ($action === 'duplicate') {
                $sourceId = max(0, (int) ($_POST['id'] ?? 0));
                $copy = smart_gallery_duplicate($sourceId);
                admin_log_event(
                    'info',
                    'smart_gallery.duplicated',
                    'Admin duplicated a Smart Gallery definition.',
                    ['action' => 'duplicate', 'source_id' => $sourceId],
                    [
                        'category' => 'gallery',
                        'subject_type' => 'smart_gallery',
                        'subject_id' => (int) $copy['id'],
                    ],
                );
                $message = t(
                    'smart_gallery.duplicated',
                    'A private disabled copy was created.',
                );
                $redirectUrl = url_for('admin_smart_galleries', [
                    'id' => $copy['id'],
                ]);
                if ($wantsJson) {
                    smart_gallery_admin_json_response(
                        $message,
                        admin_mutation_descriptor(
                            'smart_gallery.duplicate',
                            'smart_gallery',
                            'duplicate',
                            [(int) $copy['id']],
                        ),
                        (int) $copy['id'],
                        [],
                        $redirectUrl,
                        ['source_smart_gallery_id' => $sourceId],
                    );
                    return;
                }
                flash_message('smart_gallery_notice', $message);
                redirect_to($redirectUrl);
            }
            if ($action === 'update_placement') {
                $smartGalleryId = max(0, (int) ($_POST['id'] ?? 0));
                $galleryId = max(0, (int) ($_POST['gallery_id'] ?? 0));
                $placement = (string) (
                    $_POST['attachment_placement'] ?? 'bottom'
                );
                $placementOrder = (int) ($_POST['attachment_order'] ?? 0);
                smart_gallery_update_placement(
                    $smartGalleryId,
                    $galleryId,
                    $placement,
                    $placementOrder,
                );
                admin_log_event(
                    'info',
                    'smart_gallery.placement_updated',
                    'Admin updated one physical Smart Gallery placement.',
                    [
                        'action' => 'update_placement',
                        'gallery_id' => $galleryId,
                        'placement' => $placement === 'top' ? 'top' : 'bottom',
                        'placement_order' => $placementOrder,
                    ],
                    [
                        'category' => 'gallery',
                        'subject_type' => 'smart_gallery',
                        'subject_id' => $smartGalleryId,
                    ],
                );
                $message = t(
                    'smart_gallery.placement_updated',
                    'Smart Gallery placement updated.',
                );
                $redirectUrl = url_for('admin_smart_galleries', [
                    'id' => $smartGalleryId,
                ]);
                if ($wantsJson) {
                    $physicalGallery = find_gallery(
                        $galleryId,
                        true,
                    ) ?: find_gallery($galleryId);
                    $contexts = $physicalGallery
                        ? [admin_mutation_public_gallery_context(
                            $galleryId,
                            gallery_public_url($physicalGallery),
                            smart_gallery_admin_context_postcondition(
                                $smartGalleryId,
                                $galleryId,
                            ),
                        )] : [];
                    smart_gallery_admin_json_response(
                        $message,
                        admin_mutation_descriptor(
                            'smart_gallery.placement_update',
                            'smart_gallery',
                            'update_placement',
                            [$smartGalleryId],
                        ),
                        $smartGalleryId,
                        $contexts,
                        $redirectUrl,
                        ['gallery_id' => $galleryId],
                    );
                    return;
                }
                flash_message('smart_gallery_notice', $message);
                redirect_to($redirectUrl);
            }
            if ($action === 'remove_placement') {
                $smartGalleryId = max(0, (int) ($_POST['id'] ?? 0));
                $galleryId = max(0, (int) ($_POST['gallery_id'] ?? 0));
                // Load the physical context before deleting the relationship row.
                $physicalGallery = find_gallery(
                    $galleryId,
                    true,
                ) ?: find_gallery($galleryId);
                $removed = smart_gallery_remove_from_gallery(
                    $smartGalleryId,
                    $galleryId,
                );
                admin_log_event(
                    'info',
                    'smart_gallery.placement_removed',
                    'Admin removed one physical Smart Gallery placement.',
                    [
                        'action' => 'remove_placement',
                        'gallery_id' => $galleryId,
                        'removed' => $removed,
                    ],
                    [
                        'category' => 'gallery',
                        'subject_type' => 'smart_gallery',
                        'subject_id' => $smartGalleryId,
                    ],
                );
                $message = t(
                    'smart_gallery.hidden_from_gallery',
                    'Smart Gallery hidden from that physical gallery.',
                );
                $redirectUrl = url_for('admin_smart_galleries', [
                    'id' => $smartGalleryId,
                ]);
                if ($wantsJson) {
                    $contexts = $physicalGallery
                        ? [admin_mutation_public_gallery_context(
                            $galleryId,
                            gallery_public_url($physicalGallery),
                            smart_gallery_admin_context_postcondition(
                                $smartGalleryId,
                                $galleryId,
                            ),
                        )] : [];
                    smart_gallery_admin_json_response(
                        $message,
                        admin_mutation_descriptor(
                            'smart_gallery.placement_remove',
                            'smart_gallery',
                            'remove_placement',
                            [$smartGalleryId],
                        ),
                        $smartGalleryId,
                        $contexts,
                        $redirectUrl,
                        ['gallery_id' => $galleryId, 'removed' => $removed],
                    );
                    return;
                }
                flash_message('smart_gallery_notice', $message);
                redirect_to($redirectUrl);
            }
            $input = smart_gallery_admin_input();
            if ($action === 'preview') {
                $rules = smart_gallery_rules_from_json($input['rules_json']);
                $preview = $selected ?: ['rules_json' => ''];
                $preview = array_merge(
                    $preview,
                    $input,
                    ['rules_json' => json_encode(
                        $rules,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                    )],
                );
                $previewCount = smart_gallery_count_images($preview, false);
                $previewImages = $previewCount > 0
                    ? smart_gallery_query_images(
                        $preview,
                        false,
                        min(12, $previewCount),
                        0,
                    )
                    : [];
                $selected = array_merge($preview, ['id' => $id]);
                admin_log_event(
                    'info',
                    'smart_gallery.previewed',
                    'Admin previewed Smart Gallery rules.',
                    array_merge(
                        smart_gallery_admin_log_context($input, 'preview'),
                        ['matched_images' => $previewCount],
                    ),
                    [
                        'category' => 'gallery',
                        'subject_type' => 'smart_gallery',
                        'subject_id' => $id > 0 ? $id : null,
                    ],
                );
            } else {
                $saveAction = $id > 0 ? 'update' : 'create';
                // Preserve the previous placement state so mode changes invalidate both old and new public contexts.
                $beforeDefinition = $id > 0 ? smart_gallery_find($id) : null;
                $beforePlacements = $id > 0
                    ? smart_gallery_placement_galleries($id)
                    : [];
                $selected = smart_gallery_save($input, $id);
                $afterPlacements = smart_gallery_placement_galleries(
                    (int) $selected['id'],
                );
                admin_log_event(
                    'info',
                    'smart_gallery.saved',
                    'Admin saved a Smart Gallery definition.',
                    smart_gallery_admin_log_context($input, $saveAction),
                    [
                        'category' => 'gallery',
                        'subject_type' => 'smart_gallery',
                        'subject_id' => (int) $selected['id'],
                    ],
                );
                $message = t('smart_gallery.saved', 'Smart Gallery saved.');
                $redirectUrl = url_for('admin_smart_galleries', [
                    'id' => $selected['id'],
                ]);
                if ($wantsJson) {
                    smart_gallery_admin_json_response(
                        $message,
                        admin_mutation_descriptor(
                            'smart_gallery.' . $saveAction,
                            'smart_gallery',
                            $saveAction,
                            [(int) $selected['id']],
                        ),
                        (int) $selected['id'],
                        smart_gallery_admin_affected_contexts(
                            (int) $selected['id'],
                            $beforeDefinition,
                            $selected,
                            $beforePlacements,
                            $afterPlacements,
                        ),
                        $redirectUrl,
                        [
                            'smart_gallery_id' => (int) $selected['id'],
                            'smart_gallery_title' => (string) (
                                $selected['title'] ?? ''
                            ),
                            'smart_gallery_slug' => (string) (
                                $selected['slug'] ?? ''
                            ),
                        ],
                    );
                    return;
                }
                flash_message('smart_gallery_notice', $message);
                redirect_to($redirectUrl);
            }
        } catch (InvalidArgumentException $exception) {
            admin_log_event(
                'warning',
                'smart_gallery.validation_failed',
                'Smart Gallery Admin action failed validation.',
                array_merge(
                    smart_gallery_admin_log_context(
                        smart_gallery_admin_input(),
                        $action,
                    ),
                    ['reason' => substr($exception->getMessage(), 0, 240)],
                ),
                [
                    'category' => 'gallery',
                    'severity' => 'warning',
                    'subject_type' => 'smart_gallery',
                    'subject_id' => $id > 0 ? $id : null,
                ],
            );
            if ($wantsJson) {
                smart_gallery_admin_json_error(
                    $exception->getMessage(),
                    'smart_gallery_validation_failed',
                    $action,
                    max($id, (int) ($_POST['id'] ?? 0)),
                    422,
                );
                return;
            }
            $error = $exception->getMessage();
            if (in_array($action, ['save', 'preview'], true))
                $selected = array_merge(
                    $selected ?: [],
                    smart_gallery_admin_input(),
                    ['id' => $id],
                );
        } catch (MutationSchemaUnavailableException $exception) {
            admin_log_event(
                'warning',
                'smart_gallery.schema_unavailable',
                'Smart Gallery Admin action was refused because required schema was unavailable.',
                array_merge(
                    smart_gallery_admin_log_context(
                        smart_gallery_admin_input(),
                        $action,
                    ),
                    [
                        'feature' => $exception->feature,
                        'schema_state' => $exception->state,
                        'operation' => $exception->operation,
                    ],
                ),
                [
                    'category' => 'database',
                    'severity' => 'warning',
                    'subject_type' => 'smart_gallery',
                    'subject_id' => $id > 0 ? $id : null,
                ],
            );
            if ($wantsJson) {
                smart_gallery_admin_json_error(
                    $exception->getMessage(),
                    'smart_gallery_schema_unavailable',
                    $action,
                    max($id, (int) ($_POST['id'] ?? 0)),
                    503,
                );
                return;
            }
            $error = $exception->getMessage();
            if (in_array($action, ['save', 'preview'], true))
                $selected = array_merge(
                    $selected ?: [],
                    smart_gallery_admin_input(),
                    ['id' => $id],
                );
        } catch (Throwable $exception) {
            admin_log_event(
                'error',
                'smart_gallery.action_failed',
                'Smart Gallery Admin action failed unexpectedly.',
                array_merge(
                    smart_gallery_admin_log_context(
                        smart_gallery_admin_input(),
                        $action,
                    ),
                    [
                        'exception_class' => get_class($exception),
                        'exception_code' => (string) $exception->getCode(),
                    ],
                ),
                [
                    'category' => 'gallery',
                    'severity' => 'error',
                    'subject_type' => 'smart_gallery',
                    'subject_id' => $id > 0 ? $id : null,
                ],
            );
            $error = t(
                'smart_gallery.unexpected_error',
                'The Smart Gallery could not be saved. Check Admin Logs for the request diagnostic.',
            );
            if ($wantsJson) {
                smart_gallery_admin_json_error(
                    $error,
                    'smart_gallery_action_failed',
                    $action,
                    max($id, (int) ($_POST['id'] ?? 0)),
                    500,
                );
                return;
            }
            if (in_array($action, ['save', 'preview'], true))
                $selected = array_merge(
                    $selected ?: [],
                    smart_gallery_admin_input(),
                    ['id' => $id],
                );
        }
    }
    if (!$selected && isset($_GET['from_search'])) {
        $selected = [
            'title' => '',
            'slug' => '',
            'description' => '',
            'rules_json' => json_encode(smart_gallery_rules_from_search(
                (string) $_GET['from_search'],
            )),
            'enabled' => 1,
            'visibility' => 'private',
            'placement_mode' => 'unlisted',
            'sort_mode' => 'capture_date',
            'sort_direction' => 'desc',
        ];
    }
    $notice = (string) (flash_message('smart_gallery_notice') ?? '');
    $rows = [];
    foreach (smart_galleries_all() as $row) {
        $statusLabel = $row['visibility'] === 'public'
            ? t('smart_gallery.public', 'Published')
            : t('smart_gallery.private', 'Private');
        if (empty($row['enabled'])) {
            $statusLabel .= ' · ' . t('smart_gallery.disabled', 'Disabled');
        }
        $rows[] = [
            'url' => url_for('admin_smart_galleries', [
                'id' => (int) $row['id'],
            ]),
            'public_url' => ($row['visibility'] ?? '') === 'public'
            && !empty($row['enabled'])
                ? url_for('smart_gallery', [
                    'slug' => (string) ($row['slug'] ?? ''),
                ]) : '',
            'title' => (string) $row['title'],
            'slug' => (string) ($row['slug'] ?? ''),
            'status_label' => $statusLabel,
            'placement_label' => t(
                'smart_gallery.placement_'
                    . (string) ($row['placement_mode'] ?? 'unlisted'),
                'Unlisted (URL only)',
            ),
        ];
    }

    \Gallery\Views\view_render_admin_smart_galleries([
        'page_title' => t('smart_gallery.admin_title', 'Smart Galleries'),
        'create_url' => url_for('admin_smart_galleries', ['new' => 1]),
        'notice' => $notice,
        'error' => $error,
        'rows' => $rows,
        'editor' => $selected || isset($_GET['new'])
            ? smart_gallery_admin_editor_view_model(
                $selected ?: [],
                $previewCount,
                $previewImages,
            )
            : null,
    ]);
}

/**
 * Build the observable public placement postcondition for one Smart Gallery context.
 *
 * Root cards may be paginated, so the full root Smart Gallery count is always
 * included. Physical gallery attachments are not paginated and additionally expose
 * placement/order metadata so moving a card between top and bottom cannot verify
 * against structurally valid but stale HTML.
 *
 * @param int $smartGalleryId Stable Smart Gallery id.
 * @param int $galleryId Physical parent gallery id, or zero for the root index.
 * @return array<string, mixed> Canonical smart_gallery_presence postcondition.
 */
function smart_gallery_admin_context_postcondition(
    int $smartGalleryId,
    int $galleryId,
): array {
    $rows = smart_galleries_for_placement(
        $galleryId > 0 ? $galleryId : null,
        true,
    );
    $matched = null;
    foreach ($rows as $row) {
        if ((int) ($row['id'] ?? 0) === $smartGalleryId) {
            $matched = $row;
            break;
        }
    }

    $data = [
        'smart_gallery_id' => $smartGalleryId,
        'present' => is_array($matched),
        'count' => count($rows),
    ];
    if ($galleryId > 0 && is_array($matched)) {
        $data['placement'] = (string) ($matched['placement'] ?? 'bottom');
        $data['placement_order'] = max(
            0,
            (int) ($matched['placement_order'] ?? 0),
        );
    }
    return admin_mutation_postcondition('smart_gallery_presence', $data);
}

/**
 * Return every physical/root public context whose Smart Gallery output may have changed.
 *
 * @param int $smartGalleryId Stable Smart Gallery id whose placement/render state changed.
 * @param ?array $beforeDefinition Definition before persistence, when available.
 * @param ?array $afterDefinition Definition after persistence, when available.
 * @param array<int, array<string, mixed>> $beforePlacements Physical placements before persistence.
 * @param array<int, array<string, mixed>> $afterPlacements Physical placements after persistence.
 * @return array<int, array<string, mixed>> Canonical affected public contexts.
 */
function smart_gallery_admin_affected_contexts(
    int $smartGalleryId,
    ?array $beforeDefinition,
    ?array $afterDefinition,
    array $beforePlacements,
    array $afterPlacements,
): array {
    $contexts = [];
    $seen = [];

    $beforeMode = (string) ($beforeDefinition['placement_mode'] ?? '');
    $afterMode = (string) ($afterDefinition['placement_mode'] ?? '');
    if ($beforeMode === 'root' || $afterMode === 'root') {
        $contexts[] = admin_mutation_public_gallery_context(
            0,
            url_for('home'),
            smart_gallery_admin_context_postcondition($smartGalleryId, 0),
        );
        $seen['gallery_index'] = true;
    }

    foreach ([
        [$beforeMode, $beforePlacements],
        [$afterMode, $afterPlacements],
    ] as [$mode, $placements]) {
        if ($mode !== 'gallery') {
            continue;
        }
        foreach ($placements as $placement) {
            $galleryId = (int) ($placement['id'] ?? 0);
            if ($galleryId <= 0 || isset($seen['gallery:' . $galleryId])) {
                continue;
            }
            $gallery = find_gallery($galleryId, true) ?: find_gallery(
                $galleryId,
            );
            if (!$gallery) {
                continue;
            }
            $contexts[] = admin_mutation_public_gallery_context(
                $galleryId,
                gallery_public_url($gallery),
                smart_gallery_admin_context_postcondition(
                    $smartGalleryId,
                    $galleryId,
                ),
            );
            $seen['gallery:' . $galleryId] = true;
        }
    }

    return $contexts;
}

/**
 * Send one canonical Smart Gallery success response for an enhanced side-panel mutation.
 *
 * @param string $message Localized success message.
 * @param array<string, mixed> $mutation Canonical mutation descriptor.
 * @param int $selectedId Smart Gallery that should remain selected in the drawer, or zero for the list.
 * @param array<int, array<string, mixed>> $contexts Affected public render contexts.
 * @param string $fallbackUrl Direct-page fallback URL.
 * @param array<string, mixed> $extra Temporary workflow-specific compatibility fields.
 * @return void Emits the canonical Smart Gallery success envelope as JSON.
 */
function smart_gallery_admin_json_response(
    string $message,
    array $mutation,
    int $selectedId,
    array $contexts,
    string $fallbackUrl,
    array $extra = [],
): void {
    $panelParams = ['panel' => 1];
    if ($selectedId > 0) {
        $panelParams['id'] = $selectedId;
    }
    $payload = admin_mutation_success_envelope(
        $message,
        $mutation,
        admin_mutation_panel_metadata(
            'smart-gallery',
            url_for('admin_smart_galleries', $panelParams),
            true,
        ),
        $contexts,
        ['redirect_url' => $fallbackUrl],
    );
    header('Content-Type: application/json');
    echo json_encode(
        array_merge($payload, $extra),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
}

/**
 * Send one canonical Smart Gallery expected-error response.
 *
 * @param string $message Safe error message.
 * @param string $errorCode Stable error category.
 * @param string $action Requested Smart Gallery action.
 * @param int $smartGalleryId Stable Smart Gallery id when known.
 * @param int $status HTTP status code.
 * @return void Emits the canonical expected-error envelope as JSON.
 */
function smart_gallery_admin_json_error(
    string $message,
    string $errorCode,
    string $action,
    int $smartGalleryId,
    int $status,
): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(admin_mutation_error_envelope(
        $message,
        $errorCode,
        admin_mutation_descriptor(
            'smart_gallery.' . ($action !== '' ? $action : 'mutation'),
            'smart_gallery',
            $action !== '' ? $action : 'mutation',
            $smartGalleryId > 0 ? [$smartGalleryId] : [],
        ),
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Normalize the Smart Gallery editor POST payload.
 *
 * @return array{title:string,slug:string,description:string,rules_json:string,
 *     enabled:bool,visibility:string,placement_mode:string,sort_mode:string,
 *     sort_direction:string,presentation:array<string,int|bool|string|null>,
 *     presentation_json:array<string,int|bool|string|null>} Request intent for
 *     canonical service validation and persistence; no source files are copied.
 */
function smart_gallery_admin_input(): array
{
    $presentation = [];
    if (isset($_POST['presentation_override_enabled'])) {
        [$thumbnailMinSize, $thumbnailMaxSize] = thumbnail_bound_pair_from_post(
            'presentation_thumbnail',
            $_POST,
        );
        $presentation = [
            'grid_columns' => $_POST['presentation_grid_columns'] ?? null,
            'grid_rows' => $_POST['presentation_grid_rows'] ?? null,
            'pagination_enabled' => isset(
                $_POST['presentation_pagination_enabled'],
            ),
            'thumbnail_min_size' => $thumbnailMinSize,
            'thumbnail_max_size' => $thumbnailMaxSize,
            'thumbnail_rendering_mode' => (string) (
                $_POST['presentation_thumbnail_rendering_mode'] ?? ''
            ),
            'card_layout' => (string) (
                $_POST['presentation_card_layout'] ?? ''
            ),
            'breadcrumb_style' =>
                $_POST['presentation_breadcrumb_style'] ?? 'inherit',
            'metadata_visible' => isset(
                $_POST['presentation_metadata_visible'],
            ),
            'source_gallery_visible' => isset(
                $_POST['presentation_source_gallery_visible'],
            ),
            'map_enabled' => isset($_POST['presentation_map_enabled']),
            'lightbox_enabled' => isset(
                $_POST['presentation_lightbox_enabled'],
            ),
            'lightbox_browsing_mode' => (string) (
                $_POST['presentation_lightbox_browsing_mode'] ?? ''
            ),
            'slideshow_enabled' => isset(
                $_POST['presentation_slideshow_enabled'],
            ),
            'music_enabled' => isset($_POST['presentation_music_enabled']),
            'download_enabled' => isset(
                $_POST['presentation_download_enabled'],
            ),
            'voting_enabled' => isset($_POST['presentation_voting_enabled']),
        ];
        if (array_key_exists('presentation_description_overlay', $_POST)) {
            $presentation['description_overlay'] =
                \Gallery\Services\description_overlay_normalize(
                    $_POST['presentation_description_overlay'],
                    true,
                );
        }
    }

    return [
        'title' => (string) ($_POST['title'] ?? ''),
        'slug' => (string) ($_POST['slug'] ?? ''),
        'description' => (string) ($_POST['description'] ?? ''),
        'rules_json' => (string) ($_POST['rules_json'] ?? ''),
        'enabled' => isset($_POST['enabled']),
        'visibility' => (string) ($_POST['visibility'] ?? 'private'),
        'placement_mode' => (string) ($_POST['placement_mode'] ?? 'unlisted'),
        'sort_mode' => (string) ($_POST['sort_mode'] ?? 'capture_date'),
        'sort_direction' => (string) ($_POST['sort_direction'] ?? 'desc'),
        'presentation' => $presentation,
        'presentation_json' => $presentation,
    ];
}

/**
 * Build a bounded, value-free summary of one submitted Smart Gallery intent.
 *
 * Rule values and raw JSON are deliberately excluded because they may contain
 * private descriptions, filenames, AI search text, or other visitor data.
 *
 * @param array<string,mixed> $input Normalized editor fields used to summarize the request.
 * @param string $action Submitted action identifier, reduced to a safe token.
 * @return array{action:string,title:string,slug_mode:string,enabled:bool,visibility:string,placement_mode:string,rule_json_valid:bool,condition_count:int,group_counts:array{AND:int,OR:int,NOT:int},maximum_depth:int,fields:list<string>,operators:list<string>} Bounded audit context with no rule values or raw JSON.
 */
function smart_gallery_admin_log_context(array $input, string $action): array
{
    $title = trim((string) ($input['title'] ?? ''));
    $summary = [
        'action' => preg_match('/^[a-z_]{1,32}$/D', $action) === 1
            ? $action
            : 'unknown',
        'title' => function_exists('mb_substr')
            ? mb_substr($title, 0, 160, 'UTF-8')
            : substr($title, 0, 160),
        'slug_mode' => trim((string) ($input['slug'] ?? '')) === ''
            ? 'automatic'
            : 'custom',
        'enabled' => !empty($input['enabled']),
        'visibility' => in_array(
            $input['visibility'] ?? '',
            ['private', 'public'],
            true,
        )
            ? (string) $input['visibility']
            : 'invalid',
        'placement_mode' => in_array(
            $input['placement_mode'] ?? '',
            ['unlisted', 'root', 'gallery'],
            true,
        )
            ? (string) $input['placement_mode']
            : 'invalid',
        'rule_json_valid' => false,
        'condition_count' => 0,
        'group_counts' => ['AND' => 0, 'OR' => 0, 'NOT' => 0],
        'maximum_depth' => 0,
        'fields' => [],
        'operators' => [],
    ];
    $decoded = json_decode((string) ($input['rules_json'] ?? ''), true);
    if (!is_array($decoded) || !is_array($decoded['root'] ?? null)) {
        return $summary;
    }
    $summary['rule_json_valid'] = true;
    $stack = [[$decoded['root'], 0]];
    $visited = 0;
    while ($stack !== [] && $visited < 100) {
        [$node, $depth] = array_pop($stack);
        if (!is_array($node))
            continue;
        $visited++;
        $summary['maximum_depth'] = max(
            (int) $summary['maximum_depth'],
            (int) $depth,
        );
        if (($node['type'] ?? '') === 'group') {
            $operator = strtoupper((string) ($node['operator'] ?? ''));
            if (array_key_exists($operator, $summary['group_counts']))
                $summary['group_counts'][$operator]++;
            foreach (array_reverse((array) ($node['children'] ?? [])) as $child)
                $stack[] = [$child, $depth + 1];
            continue;
        }
        if (($node['type'] ?? '') !== 'condition')
            continue;
        $summary['condition_count']++;
        $field = (string) ($node['field'] ?? '');
        $operator = (string) ($node['operator'] ?? '');
        if (preg_match('/^[a-z0-9_]{1,64}$/D', $field) === 1)
            $summary['fields'][] = $field;
        if (preg_match('/^[a-z0-9_]{1,64}$/D', $operator) === 1)
            $summary['operators'][] = $operator;
    }
    $summary['fields'] = array_slice(
        array_values(array_unique($summary['fields'])),
        0,
        32,
    );
    $summary['operators'] = array_slice(
        array_values(array_unique($summary['operators'])),
        0,
        32,
    );
    return $summary;
}

/**
 * Build the Smart Gallery editor view model.
 *
 * @param array<string,mixed> $gallery Smart Gallery definition or unsaved editor state.
 * @param ?int $previewCount Preview match count when preview was requested.
 * @param array<int,array<string,mixed>> $previewImages Matching preview images.
 * @return array<string,mixed> Controller-prepared editor state.
 */
function smart_gallery_admin_editor_view_model(
    array $gallery,
    ?int $previewCount,
    array $previewImages = [],
): array {
    $rulesJson = (string) (
        $gallery['rules_json'] ?? json_encode(smart_gallery_empty_rules())
    );
    $catalog = smart_gallery_rule_catalog();
    foreach ($catalog as $field => &$definition) {
        $definition['label'] = t(
            'smart_gallery.field.' . $field,
            ucfirst(str_replace('_', ' ', $field)),
        );
        $definition['operator_labels'] = [];
        foreach ($definition['operators'] as $operator) {
            $definition['operator_labels'][$operator] = t(
                'smart_gallery.operator.' . $operator,
                ucfirst(str_replace('_', ' ', $operator)),
            );
        }
    }
    unset($definition);

    $presentationOverrides = smart_gallery_normalize_presentation(
        array_key_exists('presentation', $gallery)
            ? $gallery['presentation']
            : $gallery['presentation_json'] ?? [],
    );
    $presentationPreferences = smart_gallery_presentation_preferences($gallery);
    $effectivePresentation = smart_gallery_effective_presentation($gallery);
    $presentationMasters = smart_gallery_presentation_master_status();
    $galleryId = (int) ($gallery['id'] ?? 0);
    $formAction = url_for(
        'admin_smart_galleries',
        $galleryId > 0
            ? ['id' => $galleryId]
            : (isset($_GET['new']) ? ['new' => 1] : []),
    );

    $placementModes = [];
    foreach (['unlisted', 'root', 'gallery'] as $placementMode) {
        $placementModes[] = [
            'value' => $placementMode,
            'selected' =>
                (string) ($gallery['placement_mode'] ?? 'unlisted')
                    === $placementMode,
            'label' => t('smart_gallery.placement_' . $placementMode, match (
                $placementMode
            ) {
                'root' => 'Root gallery on the homepage',
                'gallery' => 'Subgallery of a physical gallery',
                default => 'Unlisted (URL only)',
            }),
        ];
    }

    $sortModes = [];
    foreach ([
        'capture_date',
        'filename',
        'created_at',
        'title',
        'rating',
        'default',
    ] as $mode) {
        $sortModes[] = [
            'value' => $mode,
            'selected' =>
                (string) ($gallery['sort_mode'] ?? 'capture_date') === $mode,
            'label' => t(
                'smart_gallery.sort_' . $mode,
                ucfirst(str_replace('_', ' ', $mode)),
            ),
        ];
    }

    $placements = [];
    if ($galleryId > 0) {
        foreach (smart_gallery_placement_galleries($galleryId) as $placement) {
            $placements[] = [
                'id' => (int) ($placement['id'] ?? 0),
                'title' => (string) ($placement['title'] ?? ''),
                'folder_path' => (string) ($placement['folder_path'] ?? ''),
                'edit_url' => url_for('admin_edit_gallery', [
                    'id' => (int) ($placement['id'] ?? 0),
                ]),
                'placement' => ($placement['placement'] ?? 'bottom') === 'top'
                    ? 'top'
                    : 'bottom',
                'placement_order' => (int) ($placement['placement_order'] ?? 0),
                'parent_restricted' =>
                    ($placement['visibility'] ?? '') !== 'public'
                        || ($placement['access_mode'] ?? 'normal') !== 'normal',
                'relationship_valid' =>
                    !empty($placement['relationship_valid']),
            ];
        }
    }

    return [
        'gallery' => $gallery,
        'gallery_id' => $galleryId,
        'existing' => $galleryId > 0,
        'form_action' => $formAction,
        'csrf_html' => csrf_field(),
        'catalog_json' => (string) json_encode($catalog),
        'tags_json' => (string) json_encode(admin_tag_rows('name', 'asc')),
        'photo_tags_json' => (string) json_encode(image_tag_catalog()),
        'galleries_json' => (string) json_encode(gallery_picker_source_rows(
            true,
        )),
        'placement_modes' => $placementModes,
        'sort_modes' => $sortModes,
        'enabled' =>
            !array_key_exists('enabled', $gallery)
                || !empty($gallery['enabled']),
        'presentation_controls' => smart_gallery_presentation_controls_view_model(
            $presentationPreferences,
            $presentationOverrides !== [],
            $presentationMasters,
            isset($presentationOverrides['breadcrumb_style'])
                ? (string) $presentationOverrides['breadcrumb_style']
                : null,
            is_array($previewImages[0] ?? null)
                ? $previewImages[0]
                : null,
        ),
        'rules_json' => $rulesJson,
        'preview_count' => $previewCount,
        'preview_cards' =>
            $previewCount !== null && $previewImages !== []
                ? smart_gallery_image_cards_view_model(
                    $previewImages,
                    smart_gallery_source_galleries($previewImages),
                    $effectivePresentation,
                    [],
                    [],
                    0,
                    false,
                )
                : null,
        'placements' => $placements,
        'public_url' => $galleryId > 0
        && ($gallery['visibility'] ?? '') === 'public'
        && !empty($gallery['enabled'])
            ? url_for('smart_gallery', [
                'slug' => (string) ($gallery['slug'] ?? ''),
            ])
            : '',
    ];
}

/**
 * Render the non-programmer rule-builder editor and standard POST fallback.
 *
 * Retained as a compatibility renderer for existing callers.
 *
 * @param array<string,mixed> $gallery Smart Gallery row prepared for the editor.
 * @param ?int $previewCount Number of matching preview images, or null when no preview is loaded.
 * @param list<array<string,mixed>> $previewImages Preview image rows for the editor.
 * @return void Renders the Smart Gallery editor and its prepared preview.
 */
function smart_gallery_render_editor(
    array $gallery,
    ?int $previewCount,
    array $previewImages = [],
): void {
    \Gallery\Views\view_render_smart_gallery_editor(
        smart_gallery_admin_editor_view_model(
            $gallery,
            $previewCount,
            $previewImages,
        ),
    );
}

/**
 * Build canonical Smart Gallery presentation-control state.
 *
 * @param array<string,mixed> $presentation Stored/inherited Smart Gallery presentation preferences.
 * @param bool $hasOverride Whether the Smart Gallery owns explicit presentation overrides.
 * @param ?array<string,bool> $masterStatus Site-wide capability masters that may suppress runtime behavior.
 * @param ?string $breadcrumbStyleOverride Explicit registered breadcrumb style, or null to inherit Theme.
 * @param ?array<string,mixed> $previewImage First already-authorized preview result, if present.
 * @return array<string,mixed> Controller-prepared control state.
 */
function smart_gallery_presentation_controls_view_model(
    array $presentation,
    bool $hasOverride,
    ?array $masterStatus = null,
    ?string $breadcrumbStyleOverride = null,
    ?array $previewImage = null,
): array {
    $thumbnailModes = [];
    foreach (public_thumbnail_rendering_modes() as $mode) {
        $thumbnailModes[] = [
            'value' => $mode,
            'selected' =>
                (string) ($presentation['thumbnail_rendering_mode'] ?? '')
                    === $mode,
            'label' => $mode === 'progressive'
                ? t('admin.settings.thumbnail.progressive', 'Progressive')
                : t('admin.settings.thumbnail.responsive', 'Responsive'),
        ];
    }

    $cardLayouts = [];
    foreach (gallery_description_layout_options() as $layout) {
        $cardLayouts[] = [
            'value' => $layout,
            'selected' =>
                (string) ($presentation['card_layout'] ?? '') === $layout,
            'label' => gallery_description_layout_label($layout),
        ];
    }

    $lightboxModes = [];
    foreach (gallery_lightbox_browsing_mode_options() as $mode) {
        $lightboxModes[] = [
            'value' => $mode,
            'selected' =>
                (string) ($presentation['lightbox_browsing_mode'] ?? '')
                    === $mode,
            'label' => t(
                'gallery.lightbox_mode.' . $mode,
                ucfirst(str_replace('_', ' ', $mode)),
            ),
        ];
    }

    $breadcrumbStylePicker = [
        'field_name' => 'presentation_breadcrumb_style',
        'label' => t(
            'admin.gallery_editor.breadcrumb_style_label',
            'Breadcrumb style',
        ),
        'current' => $breadcrumbStyleOverride ?? 'inherit',
        'options' => breadcrumb_style_picker_options(
            true,
            theme_breadcrumb_style(),
        ),
    ];

    $thumbnailBoundState = admin_thumbnail_bound_slider_state(
        isset($presentation['thumbnail_min_size'])
            ? (int) $presentation['thumbnail_min_size']
            : null,
        isset($presentation['thumbnail_max_size'])
            ? (int) $presentation['thumbnail_max_size']
            : null,
    );
    $masterStatus ??= smart_gallery_presentation_master_status();
    $overlayDocument = $presentation['description_overlay'] ?? null;
    $overlayResolved = \Gallery\Services\description_overlay_resolve(
        ['description_overlay' => $overlayDocument],
        null,
    );

    return [
        'presentation' => $presentation,
        'description_overlay' => [
            'ready' => true,
            'config' => \Gallery\Services\description_overlay_normalize(
                $overlayDocument,
            ),
            'baseline' => \Gallery\Services\description_overlay_defaults(),
            'effective' => $overlayResolved['config'],
            'overrides' => [],
            'sources' => $overlayResolved['sources'],
            'preview_image_url' => $previewImage !== null
                ? thumbnail_url($previewImage, 800)
                : '',
            'preview_description' => (string) (
                $previewImage['description'] ?? ''
            ),
        ],
        'has_override' => $hasOverride,
        'source_label' => $hasOverride
            ? t(
                'smart_gallery.presentation_source_override',
                'Smart Gallery override',
            )
            : t(
                'smart_gallery.presentation_source_theme',
                'Theme/site defaults',
            ),
        'max_columns' => CMS_PAGINATION_MAX_COLUMNS,
        'max_rows' => CMS_PAGINATION_MAX_ROWS,
        'items_per_page' =>
            (int) ($presentation['grid_columns'] ?? 1)
                * (int) ($presentation['grid_rows'] ?? 1),
        'pagination_safety_limit' => SMART_GALLERY_QUERY_MAX_PAGE_SIZE,
        'thumbnail_modes' => $thumbnailModes,
        'card_layouts' => $cardLayouts,
        'breadcrumb_style_picker' => $breadcrumbStylePicker,
        'thumbnail_bounds' => $thumbnailBoundState,
        'lightbox_modes' => $lightboxModes,
        'capability_masters' => [
            'lightbox' => !empty($masterStatus['lightbox']),
            'maps' => !empty($masterStatus['maps']),
            'downloads' => !empty($masterStatus['downloads']),
            'voting' => !empty($masterStatus['voting']),
        ],
    ];
}

/**
 * Render canonical Smart Gallery presentation controls with explicit Theme inheritance.
 *
 * Retained as a compatibility renderer for existing callers.
 *
 * @param array<string,mixed> $presentation Stored or inherited presentation settings.
 * @param bool $hasOverride Whether this gallery has explicit presentation overrides.
 * @return void Renders the presentation controls.
 */
function smart_gallery_render_presentation_controls(
    array $presentation,
    bool $hasOverride,
): void {
    \Gallery\Views\view_render_smart_gallery_presentation_controls(
        smart_gallery_presentation_controls_view_model(
            $presentation,
            $hasOverride,
        ),
    );
}

/**
 * Capture one legacy presentation renderer into a trusted HTML fragment.
 *
 * @param callable():void $renderer Presentation callback.
 * @return string Captured renderer output as an HTML fragment.
 */
function smart_gallery_capture_html(callable $renderer): string
{
    ob_start();
    $renderer();
    return (string) ob_get_clean();
}

/**
 * Build real Smart Gallery image cards with one shared presentation contract.
 *
 * Child profiling spans measure only reached policy/render calls; the existing
 * interactive, capability and per-image conditions retain their evaluation order.
 *
 * @param array<int,array<string,scalar|null>> $images Persisted/localized image rows with identity, revision, dimensions, captions and optional GPS fields.
 * @param array<int,array<string,scalar|null|array{id:int,title:string,breadcrumb:string,breadcrumb_compact:string,url:string}>> $sourceGalleries Source rows keyed by id, including optional prepared physical-source context.
 * @param array<string,int|bool|string|null> $presentation Effective card columns, bounds, rendering mode and visibility/interaction preferences.
 * @param array<int,int> $votes Current vote state keyed by image id.
 * @param array<int,list<array<string,scalar|null>>> $tags Direct tag IDs, names, slugs and scalar preview metadata keyed by image id.
 * @param int $offset Zero-based offset of the first displayed image.
 * @param bool $interactive Whether visitor actions are available for these cards.
 * @param array<int,list<array{id:int,name:string,slug:string}>> $quickTags Direct photo tags keyed by image ID.
 * @param bool $quickTagEnabled Whether authorized administrators may quick-tag these photos.
 * @param ?array<string,bool|int|string> $overlayDefaults Caption defaults already present in the enclosing gallery config, or null for a standalone grid.
 * @return array{
 *     grid_class:string,
 *     cards:list<array{
 *         url:string,
 *         image_id:int,
 *         source_gallery_id:int,
 *         quick_tag_enabled:bool,
 *         quick_photo_tags:list<array{id:int,name:string,slug:string}>,
 *         attributes_html:string,
 *         favourite_attribute_html:string,
 *         thumbnail_html:string,
 *         favourite_html:string,
 *         collection_html:string,
 *         vote_html:string,
 *         source_gallery:array{
 *             id:int,
 *             title:string,
 *             breadcrumb:string,
 *             breadcrumb_compact:string,
 *             url:string
 *         }|null,
 *         metadata_visible:bool,
 *         title:string,
 *         description:string,
 *         tags_html:string
 *     }>,
 *     quick_tag_enabled:bool
 * } Prepared grid class and ordered image-card view models for the renderer.
 */
function smart_gallery_image_cards_view_model(
    array $images,
    array $sourceGalleries,
    array $presentation,
    array $votes,
    array $tags,
    int $offset,
    bool $interactive,
    array $quickTags = [],
    bool $quickTagEnabled = false,
    ?array $overlayDefaults = null,
): array {
    $viewerPrincipal = $interactive && !admin_anonymous_preview_active()
        ? current_viewer() : null;
    $viewerFavouriteControlsEnabled =
        $viewerPrincipal !== null && viewer_favourites_storage_available();
    // Smart Gallery source discovery historically honors an administrator principal. Favourites do not.
    $viewerFavouriteRequiresSourceRecheck =
        $viewerFavouriteControlsEnabled && current_user() !== null;
    $viewerFavouriteStates = $viewerFavouriteControlsEnabled
        ? viewer_favourites_for_image_ids((int) $viewerPrincipal['id'], array_map(
            static fn(array $image): int => (int) $image['id'],
            $images,
        ))
        : [];
    $viewerCollectionControlsEnabled =
        $viewerPrincipal !== null && viewer_collections_storage_available();
    // Smart Gallery source discovery may honor Admin. Viewer collection controls never inherit that bypass.
    $viewerCollectionRequiresSourceRecheck =
        $viewerCollectionControlsEnabled && current_user() !== null;
    $viewerCollections = $viewerCollectionControlsEnabled
        ? viewer_collections_for_owner((int) $viewerPrincipal['id'])
        : [];

    $columns = (int) ($presentation['grid_columns'] ?? 3);
    $captionDefaults = $overlayDefaults
        ?? \Gallery\Services\description_overlay_public_defaults($presentation);
    $sizesAttribute = pagination_photo_thumbnail_sizes_attribute([
        'enabled' => true,
        'columns' => $columns,
    ]);
    $cards = [];
    foreach ($images as $index => $image) {
        $source = $sourceGalleries[(int) ($image['gallery_id'] ?? 0)] ?? null;
        if (!$source) {
            continue;
        }

        $imageId = (int) $image['id'];
        $url = public_render_profile_span(
            'smart_gallery_card_detail_url',
            static fn(): string => image_public_url($image, $source),
        );
        $bundle = public_render_profile_span(
            'smart_gallery_card_bundle_lookup',
            static fn(): array => thumbnail_bundle($image),
        );
        $title = public_render_profile_span(
            'smart_gallery_card_title',
            static fn(): string => public_image_display_title($image, $source),
        );
        $candidateSizes = public_render_profile_span(
            'smart_gallery_card_sizes',
            static fn(): array => smart_gallery_thumbnail_sizes(
                $presentation,
                $image,
                $source,
                thumbnail_sizes(),
            ),
        );
        $fallbackSize = (int) ($candidateSizes[0] ?? 300);
        $voting =
            $interactive
            && !empty($presentation['voting_enabled'])
            && public_render_profile_span(
                'smart_gallery_card_voting_policy',
                static fn(): bool => gallery_voting_allowed($source),
            );
        $lightbox = $interactive && !empty($presentation['lightbox_enabled']);
        $sourceGalleryVisible = !empty($presentation['source_gallery_visible']);
        $preparedSourceContext = is_array(
            $source['_smart_gallery_source_context'] ?? null,
        )
            ? $source['_smart_gallery_source_context']
            : [
                'id' => (int) $source['id'],
                'title' => trim((string) ($source['title'] ?? '')),
                'breadcrumb' => trim((string) ($source['title'] ?? '')),
                'breadcrumb_compact' => trim((string) ($source['title'] ?? '')),
                'url' => gallery_public_url($source),
            ];
        $sourceGalleryContext = $sourceGalleryVisible
            ? $preparedSourceContext
            : null;
        $attributesHtml = '';
        if ($lightbox) {
            $mediaUrl = public_render_profile_span(
                'smart_gallery_card_media_url',
                static fn(): string => image_public_media_url($image, $source),
            );
            $previewUrl = thumbnail_bundle_url($bundle, 1600);
            $imageHasPublicGps =
                public_render_profile_span(
                    'smart_gallery_card_gps_policy',
                    static fn(): bool => gallery_allows_gps_maps($source),
                ) && image_has_gps($image);
            $imageMapPoint = $imageHasPublicGps
                ? public_render_profile_with_thumbnail_purpose(
                    'smart gallery image card map preview 300',
                    static fn(): array => image_map_point(
                        $image,
                        $source,
                        true,
                        $bundle,
                    ),
                )
                : null;
            $attributesHtml = ' '
            . public_render_profile_span(
                'smart_gallery_card_lightbox_attributes',
                static fn(): string => lightbox_image_data_attributes(
                    $image,
                    $source,
                    $mediaUrl,
                    $previewUrl,
                    $url,
                    $title,
                    (int) ($image['score'] ?? 0),
                    (int) ($votes[$imageId] ?? 0),
                    $imageMapPoint,
                    'data-lightbox-image',
                    $voting,
                    $offset + $index,
                    $bundle,
                    $sourceGalleryContext,
                    $quickTagEnabled,
                    $quickTags[$imageId] ?? [],
                    overlayDefaults: $captionDefaults,
                    sharedOverlayDefaults: $overlayDefaults !== null,
                ),
            );
        }

        $sourceReferenceAllowed = true;
        if (
            (
                $viewerFavouriteRequiresSourceRecheck
                || $viewerCollectionRequiresSourceRecheck
            )
            && (
                $viewerFavouriteControlsEnabled
                || $viewerCollectionControlsEnabled
            )
        ) {
            $sourceReferenceAllowed =
                viewer_source_image_can_reference($imageId);
        }
        $viewerFavouriteAvailableForImage =
            $viewerFavouriteControlsEnabled
            && (
                !$viewerFavouriteRequiresSourceRecheck
                || $sourceReferenceAllowed
            );
        $viewerCollectionAvailableForImage =
            $viewerCollectionControlsEnabled
            && (
                !$viewerCollectionRequiresSourceRecheck
                || $sourceReferenceAllowed
            );
        $description = trim((string) ($image['description'] ?? ''));
        $imageTags = $tags[$imageId] ?? [];
        $metadataVisible =
            !empty($presentation['metadata_visible'])
            && ($title !== '' || $description !== '' || $imageTags !== []);

        $voteHtml = '';
        if ($interactive && !empty($presentation['voting_enabled'])) {
            $voteHtml = public_render_profile_span(
                'smart_gallery_card_vote_markup',
                static fn(): string => smart_gallery_capture_html(static function () use (
                    $imageId,
                    $image,
                    $votes,
                    $voting,
                ): void {
                    render_vote_form(
                        $imageId,
                        (int) ($image['score'] ?? 0),
                        (int) ($votes[$imageId] ?? 0),
                        $voting,
                    );
                }),
            );
        }

        $tagsHtml = '';
        if ($metadataVisible && $imageTags !== []) {
            $tagsHtml = public_render_profile_span(
                'smart_gallery_card_tag_markup',
                static fn(): string => smart_gallery_capture_html(static function () use (
                    $imageTags,
                ): void {
                    render_photo_card_tag_preview($imageTags);
                }),
            );
        }

        $cards[] = [
            'url' => $url,
            'image_id' => $imageId,
            'source_gallery_id' => (int) ($source['id'] ?? 0),
            'quick_tag_enabled' => $quickTagEnabled,
            'quick_photo_tags' => $quickTags[$imageId] ?? [],
            'attributes_html' => $attributesHtml,
            'favourite_attribute_html' => $viewerFavouriteAvailableForImage
                ? ' data-viewer-favourite="'
                . (!empty($viewerFavouriteStates[$imageId]) ? '1' : '0')
                . '"'
                : '',
            'thumbnail_html' => public_render_profile_span(
                'smart_gallery_card_thumbnail',
                static fn(): string => public_thumbnail_render_picture_html(
                    $image,
                    $fallbackSize,
                    $candidateSizes,
                    $sizesAttribute,
                    image_alt_text($image, $source, $offset + $index + 1),
                    $index,
                    $bundle,
                    (string) $presentation['thumbnail_rendering_mode'],
                ),
            ),
            'favourite_html' => $viewerFavouriteAvailableForImage
                ? render_viewer_favourite_form_html(
                    $imageId,
                    !empty($viewerFavouriteStates[$imageId]),
                    'viewer-favourite-card-overlay',
                )
                : '',
            'collection_html' => $viewerCollectionAvailableForImage
                ? render_viewer_collection_add_control_html(
                    $imageId,
                    $viewerCollections,
                    'viewer-collection-card-overlay',
                )
                : '',
            'vote_html' => $voteHtml,
            'source_gallery' => $sourceGalleryContext,
            'metadata_visible' => $metadataVisible,
            'title' => $title,
            'description' => $description,
            'tags_html' => $tagsHtml,
        ];
    }

    return [
        'grid_class' => pagination_grid_columns_class([
            'columns' => $columns,
            'grid_columns_enabled' => true,
        ]),
        'cards' => $cards,
        'quick_tag_enabled' => $quickTagEnabled,
    ];
}

/**
 * Render real Smart Gallery image cards with one shared presentation contract.
 *
 * Retained as a compatibility renderer for existing callers.
 *
 * @param array<int,array<string,mixed>> $images Image rows to render.
 * @param array<int,array<string,mixed>> $sourceGalleries Source gallery rows keyed by gallery ID.
 * @param array<string,mixed> $presentation Effective card presentation settings.
 * @param array<int,int> $votes Current vote state keyed by image ID.
 * @param array<int,array<int,array<string,mixed>>> $tags Tags keyed by image ID.
 * @param int $offset Zero-based offset of the first displayed image.
 * @param bool $interactive Whether visitor actions are available for these cards.
 * @return void Renders the prepared image-card grid.
 */
function smart_gallery_render_image_cards(
    array $images,
    array $sourceGalleries,
    array $presentation,
    array $votes,
    array $tags,
    int $offset,
    bool $interactive,
): void {
    \Gallery\Views\view_render_smart_gallery_image_cards(
        smart_gallery_image_cards_view_model(
            $images,
            $sourceGalleries,
            $presentation,
            $votes,
            $tags,
            $offset,
            $interactive,
        ),
    );
}

/**
 * Release the session for an ordinary anonymous Smart Gallery revisit.
 *
 * Request bootstrap has persisted localization and completed identity restoration.
 * A previously persisted CSRF token can be read from the in-memory session by
 * presentation sharing. New sessions, other request modes and unrecognized
 * session state keep the writable lock for late updates and cleanups.
 *
 * @return void Leaves the session writable unless the revisit can only read it.
 */
function smart_gallery_release_anonymous_session(): void
{
    if (
        request_method() !== 'GET'
        || session_status() !== PHP_SESSION_ACTIVE
        || !isset($_COOKIE[session_name()])
        || !is_string($_SESSION['csrf_token'] ?? null)
        || empty($_SESSION['csrf_token'])
        || array_diff_key($_GET, [
            'page' => true,
            'slug' => true,
            'photo_page' => true,
            'source_gallery_id' => true,
        ]) !== []
        || array_diff_key($_SESSION, [
            'csrf_token' => true,
            'cms_translation_context' => true,
            'cms_language' => true,
            'cms_public_language_override' => true,
        ]) !== []
        || admin_auth_remember_cookie_value() !== ''
        || isset($_COOKIE[viewer_remember_cookie_name()])
        || current_user() !== null
    ) {
        return;
    }

    if (session_write_close()) {
        cms_request_trace_mark('smart_gallery_anonymous_session_released');
    }
}

/**
 * Render a published Smart Gallery using authorized media and prepared presentation state.
 * Prime request-local thumbnail ownership and metadata for the authorized page
 * before building individual image cards.
 * Active Admin Test runs retain the existing admin/dev render profiler snapshot;
 * its selected counters are separate from the central SQL observer totals.
 * Validated existence-query identities describe only the controller window.
 *
 * @return void Emits the public page response or not-found response.
 */
function cms_smart_gallery(): void
{
    $testRunActive = admin_test_run_active();
    if ($testRunActive) {
        $GLOBALS['cms_schema_query_provenance'] = [
            'scope' => 'smart_controller_find_through_footer',
            'entries' => [], 'dropped_attempts' => 0,
        ];
    }
    if ($testRunActive)
        \Gallery\Services\public_render_profile_start('smart_gallery');
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_find_begin');
    $gallery = smart_gallery_find_public((string) ($_GET['slug'] ?? ''));
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_find_end', [
            'found' => $gallery !== null,
        ]);
    if (!$gallery) {
        cms_not_found();
        return;
    }

    if ($testRunActive)
        \Gallery\Services\public_render_profile_set_gallery((int) $gallery['id']);

    if (!public_presentation_restore('smart', $gallery)) return;
    smart_gallery_release_anonymous_session();
    $sourceGalleryId = max(0, (int) ($_GET['source_gallery_id'] ?? 0));
    $audienceParams = admin_anonymous_preview_active()
        ? ['view_as' => 'anonymous'] : [];
    try {
        if ($testRunActive)
            admin_test_run_mark('smart_gallery_source_summary_begin', [
                'smart_gallery_id' => (int) $gallery['id'],
            ]);
        $sourceSummary = smart_gallery_source_summary(
            $gallery,
            true,
            $sourceGalleryId,
        );
        if ($testRunActive)
            admin_test_run_mark('smart_gallery_source_summary_end', [
                'source_galleries' => (int) (
                    $sourceSummary['gallery_count'] ?? 0
                ),
            ]);
        if ($sourceGalleryId > 0 && empty($sourceSummary['selected_valid'])) {
            cms_not_found();
            return;
        }
        if ($testRunActive)
            admin_test_run_mark('smart_gallery_count_begin', [
                'smart_gallery_id' => (int) $gallery['id'],
                'source_gallery_id' => $sourceGalleryId,
            ]);
        $total = smart_gallery_count_images(
            $gallery, true, $sourceGalleryId, $sourceSummary['count_proof'],
        );
        unset($sourceSummary['count_proof']);
        if ($testRunActive)
            admin_test_run_mark('smart_gallery_count_end', ['total' => $total]);
        if ($testRunActive)
            admin_test_run_mark('smart_gallery_presentation_begin');
        $presentation = smart_gallery_effective_presentation($gallery);
        if ($testRunActive)
            admin_test_run_mark('smart_gallery_presentation_end');
    } catch (InvalidArgumentException) {
        cms_not_found();
        return;
    }

    if (public_presentation_create(
        'smart',
        $gallery,
        $total > 0 && !empty($presentation['lightbox_enabled'])
            && !empty($presentation['slideshow_enabled']),
        $sourceGalleryId,
    )) return;

    $columns = (int) $presentation['grid_columns'];
    $rows = (int) $presentation['grid_rows'];
    $paginationRequiredForSafety = $total > SMART_GALLERY_QUERY_MAX_PAGE_SIZE;
    $usePagination =
        !empty($presentation['pagination_enabled'])
        || $paginationRequiredForSafety;
    $paginationBaseQuery = [
        'page' => 'smart_gallery',
        'slug' => $gallery['slug'],
    ] + $audienceParams;
    if ($sourceGalleryId > 0)
        $paginationBaseQuery['source_gallery_id'] = $sourceGalleryId;
    if ($usePagination) {
        $pagination = pagination_model(
            $total,
            pagination_current_page('photo_page'),
            $columns,
            $rows,
            'photo_page',
            $paginationBaseQuery,
        );
        $limit = (int) $pagination['limit'];
        $offset = (int) $pagination['offset'];
    } else {
        $limit = max(1, min(SMART_GALLERY_QUERY_MAX_PAGE_SIZE, $total));
        $offset = 0;
        $pagination = null;
    }

    if ($testRunActive)
        admin_test_run_mark('smart_gallery_image_query_begin', [
            'limit' => $limit,
            'offset' => $offset,
        ]);
    $images = $total > 0
        ? smart_gallery_query_images(
            $gallery,
            true,
            $limit,
            $offset,
            $sourceGalleryId,
        )
        : [];
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_image_query_end', [
            'images' => count($images),
        ]);
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_source_gallery_lookup_begin');
    $sourceGalleries = smart_gallery_source_galleries($images);
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_source_gallery_lookup_end', [
            'source_galleries' => count($sourceGalleries),
        ]);
    $contentLanguage = translation_active_language();
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_localization_begin', [
            'language' => $contentLanguage,
        ]);
    $images = content_localize_entities('image', $images, $contentLanguage);
    $localizedSourceGalleries = [];
    foreach (content_localize_entities(
        'gallery',
        array_values($sourceGalleries),
        $contentLanguage,
    ) as $sourceGallery) {
        $sourceId = (int) ($sourceGallery['id'] ?? 0);
        if ($sourceId > 0)
            $localizedSourceGalleries[$sourceId] = $sourceGallery;
    }
    $sourceGalleries = $localizedSourceGalleries;
    $sourceContexts = smart_gallery_source_contexts(
        $sourceGalleries,
        $contentLanguage,
    );
    foreach ($sourceGalleries as $sourceId => $sourceGallery) {
        if (isset($sourceContexts[$sourceId]))
            $sourceGalleries[$sourceId]['_smart_gallery_source_context'] =
                $sourceContexts[$sourceId];
    }
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_localization_end');
    $imageIds = array_map(
        static fn(array $image): int => (int) $image['id'],
        $images,
    );
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_votes_begin', [
            'enabled' => !empty($presentation['voting_enabled']),
        ]);
    $votes = !empty($presentation['voting_enabled'])
        ? current_votes_for_images($imageIds)
        : [];
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_votes_end', [
            'rows' => count($votes),
        ]);
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_tags_begin', [
            'enabled' => !empty($presentation['metadata_visible']),
        ]);
    $tags = !empty($presentation['metadata_visible'])
        ? tags_for_entities('image', $imageIds)
        : [];
    $quickTagUser = current_user();
    $quickTagEnabled =
        is_array($quickTagUser)
        && ($quickTagUser['role'] ?? '') === 'admin'
        && !admin_anonymous_preview_active()
        && feature_capability_effective_enabled('inline_administration')
        && tag_media_type_schema_state() !== 'unknown';
    $quickTags = [];
    if ($quickTagEnabled) {
        $quickTagRows = !empty($presentation['metadata_visible'])
            ? $tags
            : tags_for_entities('image', $imageIds);
        foreach ($quickTagRows as $imageId => $rows) {
            $quickTags[(int) $imageId] = array_map(
                static fn(array $tag): array => [
                    'id' => (int) ($tag['id'] ?? 0),
                    'name' => (string) ($tag['name'] ?? ''),
                    'slug' => (string) ($tag['slug'] ?? ''),
                ],
                $rows,
            );
        }
    }
    $quickTagCatalog = !$quickTagEnabled
        ? []
        : ($sourceGalleryId > 0
            ? weighted_tag_suggestions_for_gallery($sourceGalleryId)
            : image_tag_catalog());
    $quickTagUrl = $quickTagEnabled
        ? url_for('admin_public_update_image')
        : '';
    $quickTagCsrf = $quickTagEnabled ? csrf_token() : '';
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_tags_end', [
            'entities' => count($tags),
        ]);

    if ($testRunActive)
        admin_test_run_mark('smart_gallery_render_begin');

    $paginationHtml = $pagination !== null
        ? smart_gallery_capture_html(static function () use (
            $pagination,
        ): void {
            view_render_pagination_controls($pagination, t(
                'pagination.photo_pages',
                'Photo pages',
            ));
        })
        : '';
    $mapDiagnostics = [
        'available' => false,
        'gps_images' => 0,
        'map_source_gallery_count' => 0,
        'point_limit' => SMART_GALLERY_MAP_MAX_POINTS,
        'truncated' => false,
    ];
    $mapAvailable = false;
    if (!empty($presentation['map_enabled']) && $total > 0) {
        if ($testRunActive) {
            admin_test_run_mark('smart_gallery_map_diagnostics_begin', [
                'source_gallery_id' => $sourceGalleryId,
            ]);
            $mapDiagnostics = smart_gallery_map_diagnostics(
                $gallery,
                true,
                $sourceGalleryId,
            );
            $mapAvailable = $mapDiagnostics['available'];
            admin_test_run_mark('smart_gallery_map_diagnostics_end', [
                'gps_images' => (int) ($mapDiagnostics['gps_images'] ?? 0),
                'map_source_galleries' => (int) (
                    $mapDiagnostics['map_source_gallery_count'] ?? 0
                ),
            ]);
        } else {
            $mapAvailable = smart_gallery_has_map_payload(
                $gallery,
                true,
                $sourceGalleryId,
            );
        }
    }
    $mapParams = ['id' => (int) $gallery['id']] + $audienceParams;
    if ($sourceGalleryId > 0)
        $mapParams['source_gallery_id'] = $sourceGalleryId;
    $mapUrl = $mapAvailable
        ? url_for('smart_gallery_map_data', $mapParams)
        : '';
    $lightboxEnabled = !empty($presentation['lightbox_enabled']) && $total > 0;
    $overlayDefaults = $lightboxEnabled
        ? \Gallery\Services\description_overlay_public_defaults($presentation)
        : [];
    $lightboxHtml = $lightboxEnabled
        ? smart_gallery_capture_html(static function () use (
            $presentation,
            $gallery,
            $mapAvailable,
            $mapUrl,
            $quickTagEnabled,
            $quickTagUrl,
            $quickTagCsrf,
        ): void {
            render_lightbox(
                !empty($presentation['voting_enabled']),
                $mapAvailable,
                $mapUrl,
                (string) $gallery['title'],
                (string) $presentation['lightbox_browsing_mode'],
                !empty($presentation['slideshow_enabled']),
                [],
                (bool) $quickTagEnabled,
                $quickTagUrl,
                $quickTagCsrf,
            );
        })
        : '';
    $download = null;
    if (!empty($presentation['download_enabled']) && $total > 0) {
        register_public_browser_i18n_features('downloads');
        $download = [
            'id' => (int) $gallery['id'],
            'label' => t('smart_gallery.download', 'Download Smart Gallery'),
            'capability' => download_capability_issue(
                DOWNLOAD_CAPABILITY_RESOURCE_SMART_GALLERY,
                (int) $gallery['id'],
                DOWNLOAD_CAPABILITY_SCOPE_LEGACY,
            ),
            'action_url' => url_for('download_smart_gallery'),
            'start_url' => url_for('download_smart_gallery_start', [
                'id' => (int) $gallery['id'],
            ]),
        ];
    }

    $sourceSummaryView = $sourceSummary;
    $sourceSummaryView['clear_url'] = url_for('smart_gallery', [
        'slug' => (string) $gallery['slug'],
    ] + $audienceParams);
    foreach ((array) ($sourceSummaryView['items'] ?? []) as $index => $item) {
        $filterGalleryId = (int) ($item['gallery_id'] ?? 0);
        $sourceSummaryView['items'][$index]['filter_url'] = $filterGalleryId > 0
            ? url_for('smart_gallery', [
                'slug' => (string) $gallery['slug'],
                'source_gallery_id' => $filterGalleryId,
            ] + $audienceParams)
            : '';
    }
    $lightboxEndpointParams = ['id' => (int) $gallery['id']] + $audienceParams;
    if ($sourceGalleryId > 0)
        $lightboxEndpointParams['source_gallery_id'] = $sourceGalleryId;

    $mediaHtml = '';
    $hasMusic = false;
    // Membership belongs to the complete canonical result. Page/source filters
    // change photographs while the existing source-attachment union stays stable.
    $sourceIds = array_map(
        static fn(array $item): int => (int) $item['gallery_id'],
        $sourceSummary['items'],
    );
    $smartMediaCounts = \Gallery\Services\smart_gallery_attachment_usage_counts([
        (int) $gallery['id'] => $sourceIds,
    ]);
    $pdfSources = \Gallery\Services\feature_capability_effective_enabled(
        'gallery_pdf_documents',
    )
        ? array_values(array_filter(
            \Gallery\Services\smart_gallery_attachment_sources($sourceIds),
            static fn(array $source): bool => \Gallery\Services\gallery_pdf_documents_present(
                $source,
            ),
        ))
        : [];
    if ($pdfSources !== []) {
        \Gallery\Core\cms_runtime_kernel()->load('gallery-pdf-documents');
        $documents = gallery_pdf_documents_smart_view_model(
            (int) $gallery['id'],
            $pdfSources,
        );
        $mediaHtml .= smart_gallery_capture_html(
            static function () use ($documents): void {
                \Gallery\Views\view_render_gallery_pdf_documents($documents);
            },
        );
    }
    $musicSources = \Gallery\Services\feature_capability_effective_enabled(
        'gallery_music',
    )
        ? \Gallery\Services\smart_gallery_music_sources($sourceIds)
        : [];
    if ($musicSources !== []) {
        \Gallery\Core\cms_runtime_kernel()->load('gallery-pdf-documents');
        $musicModel = gallery_music_smart_view_model(
            (int) $gallery['id'],
            $musicSources,
            !empty($presentation['music_enabled']),
        );
        $hasMusic = $musicModel['tracks'] !== [] && $musicModel['error'] === '';
        if ($hasMusic) {
            register_public_browser_i18n_features('music');
        }
        $mediaHtml .= smart_gallery_capture_html(
            static function () use ($musicModel): void {
                \Gallery\Views\view_render_gallery_music($musicModel);
            },
        );
    }

    // Explicit presentation is a playback snapshot, independent of the Smart
    // editor's ordinary S-key soundtrack preference. Reuse physical defaults.
    $launch = \Gallery\Services\gallery_presentation_normalize(null);
    $presentationUrl = '';
    if ($lightboxEnabled && !empty($presentation['slideshow_enabled'])) {
        $launchParams = [
            'slug' => (string) $gallery['slug'],
            'lang' => $contentLanguage,
        ] + $audienceParams;
        if ($sourceGalleryId > 0) {
            $launchParams['source_gallery_id'] = $sourceGalleryId;
        }
        $presentationUrl = url_for(
            'smart_gallery',
            $launchParams
                + \Gallery\Services\gallery_presentation_query($launch),
        );
    }
    // Reuse the existing bounded thumbnail loader for this authorized page so
    // ownership and metadata queries are batched before per-image card work.
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_thumbnail_preload_begin');
    thumbnail_bundles_preload($images);
    if ($testRunActive)
        admin_test_run_mark('smart_gallery_thumbnail_preload_end');
    $cardsViewModel = \Gallery\Services\public_render_profile_span(
        'smart_gallery_card_models',
        static fn(): array => smart_gallery_image_cards_view_model(
            $images,
            $sourceGalleries,
            $presentation,
            $votes,
            $tags,
            $offset,
            true,
            $quickTags,
            (bool) $quickTagEnabled,
            $overlayDefaults,
        ),
    );
    $sourceContextCardCount = 0;
    foreach ((array) ($cardsViewModel['cards'] ?? []) as $card) {
        if (is_array($card['source_gallery'] ?? null))
            $sourceContextCardCount++;
    }

    $description = (string) $gallery['description'];
    append_cms_head_extras(view_public_seo_description_html(
        gallery_description_metadata_text($description),
    ));
    public_gallery_visit_progress('s:' . (int) $gallery['id']);
    \Gallery\Views\view_render_public_smart_gallery([
        'smart_gallery_id' => (int) $gallery['id'],
        'title' => (string) $gallery['title'],
        'breadcrumbs' => \Gallery\Services\breadcrumb_view_model(
            [
                [
                    'label' => t('public.galleries', 'Galleries'),
                    'url' => url_for('home'),
                ],
                ['label' => (string) $gallery['title'], 'current' => true],
            ],
            (string) $presentation['breadcrumb_style'],
            t('public.breadcrumbs', 'Breadcrumbs'),
        ),
        'description' => $description,
        'total' => $total,
        'media_counts' => (array) ($smartMediaCounts[(int) $gallery['id']] ?? []),
        'download' => $download,
        'map_available' => $mapAvailable,
        'map_url' => $mapUrl,
        'source_summary' => $sourceSummaryView,
        'source_filter_gallery_id' => $sourceGalleryId,
        'pagination_html' => $paginationHtml,
        'quick_tag_enabled' => (bool) $quickTagEnabled,
        'quick_tag_url' => $quickTagUrl,
        'quick_tag_csrf' => $quickTagCsrf,
        'quick_tag_catalog' => $quickTagCatalog,
        'lightbox_enabled' => $lightboxEnabled,
        'description_overlay_defaults' => $overlayDefaults,
        'lightbox_endpoint' => url_for(
            'smart_gallery_lightbox_data',
            $lightboxEndpointParams,
        ),
        'lightbox_browsing_mode' =>
            (string) $presentation['lightbox_browsing_mode'],
        'cards' => $cardsViewModel,
        'lightbox_html' => $lightboxHtml,
        'media_html' => $mediaHtml,
        'presentation_url' => $presentationUrl,
        'presentation_music' => $hasMusic,
        'presentation_csrf' => $presentationUrl !== ''
            ? \Gallery\Core\csrf_token() : '',
    ]);

    if ($testRunActive) {
        admin_test_run_mark('smart_gallery_render_before_footer');
        admin_test_run_record_component('smart_gallery', [
            'smart_gallery_id' => (int) $gallery['id'],
            'total_matching_images' => $total,
            'page_images' => count($images),
            'limit' => $limit,
            'offset' => $offset,
            'pagination_enabled' => $usePagination,
            'pagination_forced_for_safety' => $paginationRequiredForSafety,
            'source_gallery_count' => count($sourceGalleries),
            'source_summary_gallery_count' => (int) (
                $sourceSummary['gallery_count'] ?? 0
            ),
            'source_filter_gallery_id' => $sourceGalleryId,
            'lightbox_enabled' => $lightboxEnabled,
            'map_available' => $mapAvailable,
            'source_context' => [
                'enabled' => !empty($presentation['source_gallery_visible']),
                'page_source_gallery_count' => count($sourceGalleries),
                'page_source_context_cards' => $sourceContextCardCount,
                'summary_gallery_count' => (int) (
                    $sourceSummary['gallery_count'] ?? 0
                ),
                'summary_total_images' => (int) (
                    $sourceSummary['total_images'] ?? 0
                ),
                'selected_gallery_id' => $sourceGalleryId,
                'selected_valid' => !empty($sourceSummary['selected_valid']),
            ],
            'map' => [
                'enabled' => !empty($presentation['map_enabled']),
                'available' => $mapAvailable,
                'gps_images' => (int) ($mapDiagnostics['gps_images'] ?? 0),
                'map_source_gallery_count' => (int) (
                    $mapDiagnostics['map_source_gallery_count'] ?? 0
                ),
                'point_limit' => (int) (
                    $mapDiagnostics['point_limit']
                    ?? SMART_GALLERY_MAP_MAX_POINTS
                ),
                'truncated' => !empty($mapDiagnostics['truncated']),
            ],
            'presentation' => [
                'grid_columns' => (int) $presentation['grid_columns'],
                'grid_rows' => (int) $presentation['grid_rows'],
                'thumbnail_rendering_mode' => (string) (
                    $presentation['thumbnail_rendering_mode'] ?? ''
                ),
                'metadata_visible' => !empty($presentation['metadata_visible']),
                'source_gallery_visible' =>
                    !empty($presentation['source_gallery_visible']),
                'map_enabled' => !empty($presentation['map_enabled']),
                'voting_enabled' => !empty($presentation['voting_enabled']),
                'slideshow_enabled' =>
                    !empty($presentation['slideshow_enabled']),
            ],
            'query_page_size_cap' => SMART_GALLERY_QUERY_MAX_PAGE_SIZE,
            'lightbox_window_cap' => SMART_GALLERY_LIGHTBOX_MAX_WINDOW,
            'map_point_cap' => SMART_GALLERY_MAP_MAX_POINTS,
        ]);
    }
    render_footer();
    if ($testRunActive) {
        admin_test_run_mark('smart_gallery_render_end');
        admin_test_run_record_component(
            'public_render_profile',
            \Gallery\Services\public_render_profile_snapshot(),
        );
        admin_test_run_record_component(
            'schema_query_provenance',
            $GLOBALS['cms_schema_query_provenance'],
        );
        unset($GLOBALS['cms_schema_query_provenance']);
    }
}

/**
 * Return the bounded aggregate GPS map for the entire authorized Smart Gallery result set.
 *
 * @return void Emits authorized map data as JSON or a not-found response.
 */
function cms_smart_gallery_map_data(): void
{
    $gallery = smart_gallery_find_public_by_id(max(
        0,
        (int) ($_GET['id'] ?? 0),
    ));
    if (!$gallery) {
        gallery_lightbox_json_response([
            'ok' => false,
            'error' => 'not_found',
        ], 404);
        return;
    }

    try {
        $presentation = smart_gallery_effective_presentation($gallery);
        if (empty($presentation['map_enabled'])) {
            gallery_lightbox_json_response([
                'ok' => false,
                'error' => 'not_found',
            ], 404);
            return;
        }
        $sourceGalleryId = max(0, (int) ($_GET['source_gallery_id'] ?? 0));
        $payload = smart_gallery_map_payload($gallery, true, $sourceGalleryId);
    } catch (InvalidArgumentException) {
        gallery_lightbox_json_response([
            'ok' => false,
            'error' => 'not_found',
        ], 404);
        return;
    }

    gallery_lightbox_json_response($payload);
}

/**
 * Return one authorized bounded metadata window for complete Smart Gallery lightbox navigation.
 *
 * @return void Emits authorized lightbox metadata as JSON or a not-found response.
 */
function cms_smart_gallery_lightbox_data(): void
{
    $gallery = smart_gallery_find_public_by_id(max(
        0,
        (int) ($_GET['id'] ?? 0),
    ));
    if (!$gallery) {
        gallery_lightbox_json_response([
            'ok' => false,
            'error' => 'not_found',
        ], 404);
        return;
    }

    try {
        $presentation = smart_gallery_effective_presentation($gallery);
        if (empty($presentation['lightbox_enabled'])) {
            gallery_lightbox_json_response([
                'ok' => false,
                'error' => 'not_found',
            ], 404);
            return;
        }
        $sourceGalleryId = max(0, (int) ($_GET['source_gallery_id'] ?? 0));
        $total = smart_gallery_count_images($gallery, true, $sourceGalleryId);
        $limit = max(1, min(
            SMART_GALLERY_LIGHTBOX_MAX_WINDOW,
            (int) ($_GET['limit'] ?? 60),
        ));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $targetImageId = max(0, (int) ($_GET['target_image_id'] ?? 0));
        $targetIndex = null;
        if ($targetImageId > 0) {
            $candidateIndex = smart_gallery_image_position(
                $gallery,
                true,
                $targetImageId,
                $sourceGalleryId,
            );
            if ($candidateIndex >= 0) {
                $targetIndex = $candidateIndex;
                $offset = max(0, min(
                    max(0, $total - $limit),
                    $candidateIndex - intdiv($limit, 2),
                ));
            }
        }
        if ($total > 0 && $offset >= $total)
            $offset = max(0, $total - $limit);
        $images = $total > 0
            ? smart_gallery_lightbox_fetch_images(
                $gallery,
                true,
                $offset,
                $limit,
                $sourceGalleryId,
            )
            : [];
    } catch (InvalidArgumentException) {
        gallery_lightbox_json_response([
            'ok' => false,
            'error' => 'not_found',
        ], 404);
        return;
    }

    $contentLanguage = translation_active_language();
    $sourceGalleries = smart_gallery_source_galleries($images);
    $imageIds = array_map(
        static fn(array $image): int => (int) $image['id'],
        $images,
    );
    $quickTagUser = current_user();
    $quickTagEnabled =
        is_array($quickTagUser)
        && ($quickTagUser['role'] ?? '') === 'admin'
        && !admin_anonymous_preview_active()
        && feature_capability_effective_enabled('inline_administration')
        && tag_media_type_schema_state() !== 'unknown';
    $quickTagsById = [];
    if ($quickTagEnabled) {
        foreach (tags_for_entities('image', $imageIds) as $taggedImageId => $rows) {
            $quickTagsById[(int) $taggedImageId] = array_map(
                static fn(array $tag): array => [
                    'id' => (int) ($tag['id'] ?? 0),
                    'name' => (string) ($tag['name'] ?? ''),
                    'slug' => (string) ($tag['slug'] ?? ''),
                ],
                $rows,
            );
        }
    }
    $votes = !empty($presentation['voting_enabled'])
        ? current_votes_for_images($imageIds)
        : [];
    $viewerPrincipal = admin_anonymous_preview_active() ? null : current_viewer();
    $viewerFavouriteStates = $viewerPrincipal !== null
    && viewer_favourites_storage_available()
        ? viewer_favourites_for_image_ids(
            (int) $viewerPrincipal['id'],
            $imageIds,
        )
        : null;
    $viewerFavouriteRequiresSourceRecheck =
        is_array($viewerFavouriteStates) && current_user() !== null;
    if (!empty($presentation['voting_enabled'])) {
        csrf_token();
    }

    cms_release_gallery_lightbox_session_lock();

    $images = content_localize_entities('image', $images, $contentLanguage);
    $localizedSourceGalleries = [];
    foreach (content_localize_entities(
        'gallery',
        array_values($sourceGalleries),
        $contentLanguage,
    ) as $sourceGallery) {
        $sourceId = (int) ($sourceGallery['id'] ?? 0);
        if ($sourceId > 0)
            $localizedSourceGalleries[$sourceId] = $sourceGallery;
    }
    $sourceGalleries = $localizedSourceGalleries;
    $sourceContexts = smart_gallery_source_contexts(
        $sourceGalleries,
        $contentLanguage,
    );
    foreach ($sourceGalleries as $sourceId => $sourceGallery) {
        if (isset($sourceContexts[$sourceId]))
            $sourceGalleries[$sourceId]['_smart_gallery_source_context'] =
                $sourceContexts[$sourceId];
    }
    thumbnail_bundles_preload($images);
    $overlayDefaults = \Gallery\Services\description_overlay_public_defaults($presentation);
    $items = [];
    foreach ($images as $rowIndex => $image) {
        $source = $sourceGalleries[(int) ($image['gallery_id'] ?? 0)] ?? null;
        if (!$source)
            continue;
        $votingAllowed =
            !empty($presentation['voting_enabled'])
            && gallery_voting_allowed($source);
        $item = gallery_lightbox_json_item(
            $image,
            $source,
            $offset + $rowIndex,
            gallery_allows_gps_maps($source),
            $votingAllowed,
            $votes,
            !empty($presentation['source_gallery_visible']),
            $quickTagEnabled,
            $quickTagsById[(int) $image['id']] ?? [],
            $overlayDefaults,
        );
        if (
            is_array($viewerFavouriteStates)
            && (
                !$viewerFavouriteRequiresSourceRecheck
                || viewer_source_image_can_reference((int) $image['id'])
            )
        ) {
            $item['viewer_favourite'] =
                !empty($viewerFavouriteStates[(int) $image['id']]);
        }
        $items[] = $item;
    }

    gallery_lightbox_json_response([
        'ok' => true,
        'smart_gallery_id' => (int) $gallery['id'],
        ...($overlayDefaults !== [] ? ['description_overlay_defaults' => $overlayDefaults] : []),
        'total' => $total,
        'offset' => $offset,
        'limit' => $limit,
        'count' => count($items),
        'target_index' => $targetIndex,
        'items' => $items,
    ]);
}
